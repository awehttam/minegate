<?php
defined('MINEGATE') or exit;

/*
 * Flat-file store, one JSON document guarded by flock().
 * File is db.php: a PHP guard line (so a direct request returns nothing) followed by JSON.
 * Timestamps are milliseconds, matching the old Node db.json (which is imported on first run).
 */

const MG_GUARD = "<?php http_response_code(404); exit; ?>\n";
const MG_CLAIM_TTL_MS = 30 * 60000;
const MG_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

function now_ms(): int { return (int)floor(microtime(true) * 1000); }

function new_token(int $n = 16): string { return rtrim(strtr(base64_encode(random_bytes($n)), '+/', '-_'), '='); }

function db_path(): string { return rtrim($GLOBALS['MG_CFG']['data_dir'], '/\\') . '/db.php'; }

function db_decode(string $raw): array
{
    if (strncmp($raw, '<?php', 5) === 0) $raw = substr($raw, strpos($raw, "\n") + 1);
    $d = json_decode($raw, true);
    $d = is_array($d) ? $d : [];
    $d['invites'] = $d['invites'] ?? [];
    $d['users']   = $d['users'] ?? [];
    $d['claims']  = $d['claims'] ?? [];
    return $d;
}

function db_encode(array $d): string
{
    if (!$d['users']) $d['users'] = new stdClass(); // keep {} not []
    foreach (['logins'] as $k) if (isset($d[$k]) && !$d[$k]) $d[$k] = new stdClass();
    return MG_GUARD . json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Open the db file under a lock, run $fn(array &$db), save if $write. */
function db_run(bool $write, callable $fn)
{
    $path = db_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) throw new RuntimeException("Cannot create data dir $dir");
    $legacy = $dir . '/db.json';
    $fh = fopen($path, 'c+');
    if (!$fh) throw new RuntimeException("Cannot open $path (check permissions)");
    flock($fh, $write ? LOCK_EX : LOCK_SH);
    try {
        $raw = stream_get_contents($fh);
        if (trim((string)$raw) === '' && is_file($legacy)) $raw = file_get_contents($legacy); // import Node db.json
        $db = db_decode((string)$raw);
        $res = $fn($db);
        if ($write) {
            rewind($fh);
            ftruncate($fh, 0);
            fwrite($fh, db_encode($db));
            fflush($fh);
        }
        return $res;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function db_read(callable $fn) { return db_run(false, $fn); }
function db_tx(callable $fn) { return db_run(true, $fn); }

// ---------- invites
function find_invite(array $db, string $id): ?array
{
    foreach ($db['invites'] as $i) if ($i['id'] === $id) return $i;
    return null;
}

function find_invite_by_token(array $db, string $token): ?array
{
    foreach ($db['invites'] as $i) if (hash_equals($i['token'], $token)) return $i;
    return null;
}

function invite_problem(?array $inv): ?string
{
    if (!$inv) return 'This invite link is not valid.';
    if (!empty($inv['revoked'])) return 'This invite has been revoked.';
    if (!empty($inv['expiresAt']) && $inv['expiresAt'] < now_ms()) return 'This invite has expired.';
    if ($inv['uses'] >= $inv['maxUses']) return 'This invite has already been used.';
    return null;
}

function create_invite(array &$db, string $label, int $maxUses, ?int $days, ?string $createdBy = null): array
{
    $inv = [
        'id' => new_token(6), 'token' => new_token(16), 'label' => $label,
        'maxUses' => max(1, $maxUses), 'uses' => 0, 'createdAt' => now_ms(),
        'expiresAt' => $days ? now_ms() + $days * 86400000 : null, 'revoked' => false,
        'createdBy' => $createdBy,
    ];
    $db['invites'][] = $inv;
    return $inv;
}

/** A validated player asks for an invite: single use, limited lifetime, and a cap on how many may be open at once. */
function create_member_invite(array &$db, string $uuid, int $quota, int $days): array
{
    if (!is_allowed($db, $uuid)) return ['ok' => false, 'error' => 'You are not validated.'];
    $active = array_filter($db['invites'], fn($i) => ($i['createdBy'] ?? null) === $uuid && invite_problem($i) === null);
    if (count($active) >= $quota)
        return ['ok' => false, 'error' => "You already have $quota unused invite" . ($quota === 1 ? '' : 's') . '. Wait for one to be used or to expire.'];
    $inv = create_invite($db, 'Invited by ' . $db['users'][$uuid]['name'], 1, $days, $uuid);
    return ['ok' => true, 'invite' => $inv];
}

function revoke_invite(array &$db, string $id): void
{
    foreach ($db['invites'] as &$i) if ($i['id'] === $id) $i['revoked'] = true;
}

// ---------- users
/** Admin adds a player by hand, bypassing the invite/ToS flow. Never overwrites an existing record. */
function add_user(array &$db, string $uuid, string $name, string $email = ''): array
{
    if (isset($db['users'][$uuid])) {
        $u = $db['users'][$uuid];
        return ['ok' => false, 'error' => 'That UUID already belongs to ' . $u['name'] . (empty($u['revoked']) ? '.' : ', who is revoked. Use Restore instead.')];
    }
    $db['users'][$uuid] = ['uuid' => $uuid, 'name' => $name, 'acceptedAt' => now_ms(), 'tosVersion' => '', 'email' => $email,
                           'inviteId' => null, 'invitedBy' => null, 'revoked' => false, 'manual' => true];
    return ['ok' => true];
}

function set_user_revoked(array &$db, string $uuid, bool $revoked): void
{
    if (!isset($db['users'][$uuid])) return;
    $db['users'][$uuid]['revoked'] = $revoked;
    if (!$revoked) return; // restoring is deliberately not cascaded; restore each person by hand
    // Revoking always revokes the user's open invites. Optionally (revoke_cascade_users) it also revokes everyone
    // they invited, and those people's invitees, etc.
    foreach ($db['invites'] as &$i) if (($i['createdBy'] ?? null) === $uuid) $i['revoked'] = true;
    unset($i);
    if (empty($GLOBALS['MG_CFG']['revoke_cascade_users'])) return;
    foreach ($db['users'] as $u)
        if (($u['invitedBy'] ?? null) === $uuid && empty($u['revoked'])) set_user_revoked($db, $u['uuid'], true);
}

function is_allowed(array $db, string $uuid): bool
{
    return isset($db['users'][$uuid]) && empty($db['users'][$uuid]['revoked']);
}

function list_users(array $db): array
{
    $u = array_values($db['users']);
    usort($u, fn($a, $b) => $b['acceptedAt'] <=> $a['acceptedAt']);
    return $u;
}

// ---------- claims
function norm_code($c): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$c)); }
function format_code(string $c): string { return substr($c, 0, 4) . '-' . substr($c, 4); }

function new_code(): string
{
    $c = '';
    for ($i = 0; $i < 8; $i++) $c .= MG_CODE_ALPHABET[random_int(0, strlen(MG_CODE_ALPHABET) - 1)];
    return $c;
}

function find_claim(array $db, string $id): ?array
{
    foreach ($db['claims'] as $c) if ($c['id'] === $id) return $c;
    return null;
}

/** Guest accepted the ToS for an invite; hand out a code to redeem in-game. */
function create_claim(array &$db, string $inviteToken, string $tosVersion, string $email = ''): array
{
    $inv = find_invite_by_token($db, $inviteToken);
    if ($p = invite_problem($inv)) return ['ok' => false, 'error' => $p];
    $t = now_ms();
    $db['claims'] = array_values(array_filter($db['claims'], fn($c) => $c['expiresAt'] > $t - 86400000));
    $pending = array_filter($db['claims'], fn($c) => $c['inviteId'] === $inv['id'] && !$c['redeemedBy'] && $c['expiresAt'] > $t);
    if (count($pending) >= max(1, (int)($GLOBALS['MG_CFG']['max_pending_codes'] ?? 10))) return ['ok' => false, 'error' => 'Too many pending codes for this invite. Wait a few minutes and try again.'];
    $taken = array_column($db['claims'], 'code');
    do { $code = new_code(); } while (in_array($code, $taken, true));
    $claim = ['id' => new_token(8), 'code' => $code, 'inviteId' => $inv['id'], 'acceptedAt' => $t,
              'tosVersion' => $tosVersion, 'email' => $email, 'expiresAt' => $t + MG_CLAIM_TTL_MS, 'redeemedBy' => null];
    $db['claims'][] = $claim;
    return ['ok' => true, 'claim' => $claim];
}

/** Called by the game server with a player's authenticated UUID. Consumes one invite use. */
function redeem_claim(array &$db, string $code, string $uuid, string $name): array
{
    $code = norm_code($code);
    $ci = null;
    foreach ($db['claims'] as $k => $c) if ($c['code'] === $code) { $ci = $k; break; }
    if ($ci === null || $db['claims'][$ci]['redeemedBy'] || $db['claims'][$ci]['expiresAt'] < now_ms())
        return ['ok' => false, 'error' => 'That code is invalid or expired.'];
    $claim = $db['claims'][$ci];
    $ii = null;
    foreach ($db['invites'] as $k => $i) if ($i['id'] === $claim['inviteId']) { $ii = $k; break; }
    if ($p = invite_problem($ii === null ? null : $db['invites'][$ii])) return ['ok' => false, 'error' => $p];
    $db['invites'][$ii]['uses']++;
    $db['claims'][$ci]['redeemedBy'] = $uuid;
    $db['users'][$uuid] = ['uuid' => $uuid, 'name' => $name, 'acceptedAt' => $claim['acceptedAt'],
                           'tosVersion' => $claim['tosVersion'], 'email' => $claim['email'] ?? '', 'inviteId' => $claim['inviteId'], 'invitedBy' => $db['invites'][$ii]['createdBy'] ?? null, 'revoked' => false];
    return ['ok' => true, 'name' => $name];
}
