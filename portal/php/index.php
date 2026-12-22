<?php
declare(strict_types=1);
define('MINEGATE', 1);

require __DIR__ . '/lib/views.php';
require __DIR__ . '/lib/store.php';
require __DIR__ . '/lib/qr.php';

$CFG = $GLOBALS['MG_CFG'] = (require __DIR__ . '/config.php') + ['public_url' => '', 'tos_version' => '1', 'play_url_template' => '', 'max_pending_codes' => 10, 'require_email' => false];

// ---------- request basics
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || ($_SERVER['SERVER_PORT'] ?? '') == 443
    || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$BASE = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');   // '' or '/minegate'
$PUBLIC_URL = rtrim($CFG['public_url'] ?: (($isHttps ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $BASE), '/');
$METHOD = $_SERVER['REQUEST_METHOD'];
$PATH = '/' . trim((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if ($BASE !== '' && strncmp($PATH, $BASE, strlen($BASE)) === 0) $PATH = substr($PATH, strlen($BASE)) ?: '/';
if (preg_match('#^/index\.php(/.*)?$#', $PATH, $mm)) $PATH = $mm[1] ?? '/';
$PATH = '/' . trim($PATH, '/');

function u(string $path): string { return $GLOBALS['BASE'] . $path; }
function cfg(string $k) { return $GLOBALS['CFG'][$k] ?? ''; }
function unset_default(string $v): bool { return $v === '' || $v === 'change-me' || str_starts_with($v, 'generate-'); }

function send(string $html, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}

function redirect(string $path): never { header('Location: ' . u($path)); http_response_code(303); exit; }

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header_remove('X-Powered-By');

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = rtrim(cfg('data_dir'), '/\\') . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.gc_maxlifetime', '7200');
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '50');
    ini_set('session.use_strict_mode', '1');
    session_name('mg');
    session_set_cookie_params(['lifetime' => 7200, 'path' => ($GLOBALS['BASE'] ?: '') . '/', 'secure' => $GLOBALS['isHttps'],
                               'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function csrf_token(): string { start_session(); return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void
{
    start_session();
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t))
        send(message('Session expired', 'Please go back, reload the page and try again.'), 403);
}

function play_url(): string
{
    if (cfg('play_url_template') === '') return '';
    return str_replace(['{address}', '{name}'], [cfg('server_address'), rawurlencode(cfg('server_name'))], cfg('play_url_template'));
}
function dashed(string $u): string { return substr($u, 0, 8) . '-' . substr($u, 8, 4) . '-' . substr($u, 12, 4) . '-' . substr($u, 16, 4) . '-' . substr($u, 20); }
function fmt($t): string { return $t ? gmdate('Y-m-d H:i', intdiv((int)$t, 1000)) : '-'; }
function norm_uuid($u): string { return strtolower(str_replace('-', '', (string)$u)); }
function is_uuid(string $u): bool { return (bool)preg_match('/^[0-9a-f]{32}$/', $u); }
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '?'; }

function bearer(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) if (strtolower($k) === 'authorization') $h = $v;
    }
    return preg_match('/^Bearer (.+)$/', $h, $m) ? $m[1] : '';
}

function mod_auth(): void
{
    $key = (string)cfg('server_api_key');
    if (unset_default($key)) json_out(['ok' => false, 'error' => 'server_api_key is not configured in config.php'], 503);
    if (!hash_equals(hash('sha256', $key, true), hash('sha256', bearer(), true))) { http_response_code(401); exit; }
}

function admin_only(): void
{
    start_session();
    if (empty($_SESSION['admin'])) redirect('/admin/login');
}

function password_ok(string $given): bool
{
    $want = (string)cfg('admin_password');
    if (unset_default($want)) return false;
    if (preg_match('/^\$(2y|argon2id?)\$/', $want)) return password_verify($given, $want);
    return hash_equals(hash('sha256', $want, true), hash('sha256', $given, true));
}

try {
    route($METHOD, $PATH);
} catch (Throwable $ex) {
    error_log('MineGate: ' . $ex);
    send(message('Server error', 'Something went wrong. Check the PHP error log and the data_dir permissions.'), 500);
}

function route(string $method, string $path): void
{
    $m = [];
    $get = $method === 'GET' || $method === 'HEAD';
    $post = $method === 'POST';

    // ---------- guest flow: invite -> ToS -> redeem code -> /redeem in game
    if ($get && $path === '/') {
        start_session();
        if (!isset($_GET['home']) && !empty($_SESSION['claimId']) && db_read(fn($db) => find_claim($db, $_SESSION['claimId']))) redirect('/claim');
        $nonce = base64_encode(random_bytes(16));
        header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-$nonce'; style-src 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Permissions-Policy: camera=(self)');
        $pub = parse_url($GLOBALS['PUBLIC_URL']);
        $origins = array_values(array_unique(array_filter([
            isset($pub['scheme'], $pub['host']) ? $pub['scheme'] . '://' . $pub['host'] . (isset($pub['port']) ? ':' . $pub['port'] : '') : null,
        ])));
        $scanCfg = json_encode(['origins' => $origins, 'base' => $GLOBALS['BASE'], 'lib' => u('/assets/jsQR.js')], JSON_HEX_TAG | JSON_HEX_AMP);
        send(page(cfg('server_name'), '<div class="card"><h1>' . e(cfg('server_name')) . '</h1>
    <p class="mut">This server is invite-only. Ask the owner for an invite link or QR code.</p>
    <p><button class="btn" id="scan-btn" type="button" hidden>Scan QR code</button></p>
    <div id="scan-box" hidden>
      <video id="scan-video" playsinline muted style="width:100%;border-radius:8px;background:#000"></video>
      <p class="mut" id="scan-msg" style="font-size:.9rem">Point your camera at the invite QR code.</p>
      <p><button class="btn ghost sm" id="scan-stop" type="button">Cancel</button></p>
    </div>
    <p class="mut" id="scan-err" style="color:var(--bad)" hidden></p></div>
    <script nonce="' . $nonce . '">window.MG_SCAN=' . $scanCfg . ';' . file_get_contents(__DIR__ . '/lib/scan.js') . '</script>'));
    }

    if ($get && preg_match('#^/i/([\w-]+)$#', $path, $m)) {
        $inv = db_read(fn($db) => find_invite_by_token($db, $m[1]));
        if ($problem = invite_problem($inv)) send(message('Invite unavailable', $problem), 410);
        $reqEmail = !empty(cfg('require_email'));
        $tos = e(@file_get_contents(__DIR__ . (is_file(__DIR__ . '/tos.txt') ? '/tos.txt' : '/tos.example.txt')) ?: '');
        send(page('Terms of Service', '<div class="card"><h1>You\'re invited to ' . e(cfg('server_name')) . '</h1>
    <p class="mut">Please read and accept the terms. You\'ll then get a short code to enter in Minecraft, which links the invite to your account.</p>
    <div class="tos">' . $tos . '</div>
    <form method="post" action="' . e(u('/i/' . $inv['token'] . '/accept')) . '">' . csrf_field() . '
      <p><label>Email address' . ($reqEmail ? '' : ' (optional)') . '</label><input type="email" name="email" maxlength="254" autocomplete="email"' . ($reqEmail ? ' required' : '') . ' placeholder="you@example.com">
      <span class="mut" style="font-size:.85rem">Used only to contact you about this server and your account.</span></p>
      <p><label style="display:flex;gap:10px;align-items:center;color:var(--fg)"><input type="checkbox" name="agree" value="1" required style="width:auto"> I have read and accept the Terms of Service</label></p>
      <button class="btn big" type="submit">Accept &amp; get my code</button></form></div>'));
    }

    if ($post && preg_match('#^/i/([\w-]+)/accept$#', $path, $m)) {
        check_csrf();
        if (($_POST['agree'] ?? '') !== '1') redirect('/i/' . rawurlencode($m[1]));
        $email = trim((string)($_POST['email'] ?? ''));
        if (($email === '' && !empty(cfg('require_email'))) || $email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)))
            send(message('Invalid email', 'Please enter a valid email address.', [u('/i/' . rawurlencode($m[1])), 'Go back']), 400);
        $r = db_tx(fn(&$db) => create_claim($db, $m[1], (string)cfg('tos_version'), $email));
        if (!$r['ok']) send(message('Invite unavailable', $r['error']), 410);
        $_SESSION['claimId'] = $r['claim']['id'];
        redirect('/claim');
    }

    if ($get && $path === '/claim') {
        start_session();
        $id = $_SESSION['claimId'] ?? '';
        [$claim, $user] = db_read(function ($db) use ($id) {
            $c = $id ? find_claim($db, $id) : null;
            return [$c, $c && $c['redeemedBy'] ? ($db['users'][$c['redeemedBy']] ?? null) : null];
        });
        if (!$claim) redirect('/');
        if ($claim['redeemedBy']) {
            send(page('Play now', '<div class="card"><h1>You\'re in' . ($user ? ', ' . e($user['name']) : '') . '!</h1>
      <p class="mut">Your account is validated. Join the server at any time.</p>
      ' . (play_url() !== ''
            ? '<p><a class="btn big" href="' . e(play_url()) . '">Play now</a></p><p class="mut" style="font-size:.9rem">Button not opening Minecraft? Use Multiplayer → Add Server with address:</p>'
            : '<p class="mut">Open Minecraft: Java Edition, go to Multiplayer → Add Server, and enter the address:</p>') . '
      <p><code>' . e(cfg('server_address')) . '</code></p>
      <p><a class="btn ghost" href="' . e(u('/?home=1')) . '">Back to main page</a></p></div>'));
        }
        if ($claim['expiresAt'] < now_ms()) send(message('Code expired', 'Your code expired. Open your invite link again to get a new one.', [u('/?home=1'), 'Back to main page']));
        $code = format_code($claim['code']);
        $nonce = base64_encode(random_bytes(16));
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; connect-src 'self'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        send(page('Your code', '<div class="card"><h1>Almost there</h1>
    <ol class="mut" style="padding-left:20px"><li>Open Minecraft: Java Edition and join <code>' . e(cfg('server_address')) . '</code> (' . (play_url() !== '' ? '<a href="' . e(play_url()) . '">Play now</a>, or ' : '') . 'Multiplayer → Add Server).</li>
    <li>You\'ll be held in place. In chat, type:</li></ol>
    <p><code style="font-size:1.4rem;padding:10px 14px;display:block;text-align:center">/redeem ' . e($code) . '</code></p>
    <p class="mut" style="font-size:.9rem">Do this within a few minutes of joining or the server will remove you; you can rejoin and try again. Code valid for ' . (MG_CLAIM_TTL_MS / 60000) . ' minutes. This page checks every few seconds and will switch to the next step once your code is redeemed.</p></div>',
            false, '<noscript><meta http-equiv="refresh" content="5"></noscript>')
            . '<script nonce="' . $nonce . '">(function(){var url=' . json_encode(u('/claim/status')) . ';'
            . 'setInterval(function(){fetch(url,{credentials:"same-origin",cache:"no-store"})'
            . '.then(function(r){return r.ok?r.json():null})'
            . '.then(function(d){if(d&&d.state!=="waiting")location.reload()})'
            . '.catch(function(){})},5000)})();</script>');
    }

    if ($get && $path === '/claim/status') {
        start_session();
        $id = $_SESSION['claimId'] ?? '';
        $claim = $id ? db_read(fn($db) => find_claim($db, $id)) : null;
        $state = !$claim ? 'gone' : ($claim['redeemedBy'] ? 'redeemed' : ($claim['expiresAt'] < now_ms() ? 'expired' : 'waiting'));
        json_out(['state' => $state]);
    }

    // ---------- API for the Fabric mod
    if ($get && preg_match('#^/api/verify/([^/]+)$#', $path, $m)) {
        mod_auth();
        $uuid = norm_uuid(rawurldecode($m[1]));
        if (!is_uuid($uuid)) { http_response_code(400); exit; }
        json_out(['allowed' => db_read(fn($db) => is_allowed($db, $uuid))]);
    }

    if ($post && $path === '/api/redeem') {
        mod_auth();
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $uuid = norm_uuid($body['uuid'] ?? '');
        $name = mb_substr((string)($body['name'] ?? ''), 0, 16);
        if (!is_uuid($uuid) || $name === '' || !is_string($body['code'] ?? null)) json_out(['ok' => false, 'error' => 'Bad request.'], 400);
        // Global brake on wrong codes, so a flood of guesses can't brute-force the code space.
        [$status, $res] = db_tx(function (&$db) use ($body, $uuid, $name) {
            $t = now_ms();
            $fails = array_values(array_filter($db['fails'] ?? [], fn($f) => $f > $t - 60000));
            if (count($fails) >= 30) { $db['fails'] = $fails; return [429, ['ok' => false, 'error' => 'Too many wrong codes right now. Try again in a minute.']]; }
            $r = redeem_claim($db, $body['code'], $uuid, $name);
            if (!$r['ok']) $fails[] = $t;
            $db['fails'] = $fails;
            return [200, $r];
        });
        json_out($res, $status);
    }

    if ($post && $path === '/api/invite') {
        mod_auth();
        if (!($GLOBALS['CFG']['member_invites'] ?? true)) json_out(['ok' => false, 'error' => 'Member invites are disabled.'], 403);
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $uuid = norm_uuid($body['uuid'] ?? '');
        if (!is_uuid($uuid)) json_out(['ok' => false, 'error' => 'Bad request.'], 400);
        $quota = max(1, (int)(cfg('member_invite_quota') ?: 2));
        $days = max(1, (int)(cfg('member_invite_days') ?: 7));
        $r = db_tx(fn(&$db) => create_member_invite($db, $uuid, $quota, $days));
        if (!$r['ok']) json_out($r);
        json_out(['ok' => true, 'url' => $GLOBALS['PUBLIC_URL'] . '/i/' . $r['invite']['token'], 'days' => $days]);
    }

    // ---------- admin
    if ($get && $path === '/admin/login') {
        send(page('Admin', '<div class="card"><h1>Admin</h1>
  <form method="post" action="' . e(u('/admin/login')) . '">' . csrf_field() . '<label>Password</label><input type="password" name="password" required autofocus>
  <p><button class="btn" type="submit">Sign in</button></p></form></div>'));
    }

    if ($post && $path === '/admin/login') {
        check_csrf();
        if (unset_default((string)cfg('admin_password')))
            send(message('Admin disabled', 'Set admin_password in config.php first.'), 503);
        $key = sha1(client_ip());
        $result = db_tx(function (&$db) use ($key) {
            $t = now_ms();
            $db['logins'] = array_filter($db['logins'] ?? [], fn($a) => $t - $a['t'] <= 900000);
            $a = $db['logins'][$key] ?? ['n' => 0, 't' => $t];
            if ($a['n'] >= 5) return 'locked';
            if (password_ok((string)($_POST['password'] ?? ''))) { unset($db['logins'][$key]); return 'ok'; }
            $a['n']++;
            $db['logins'][$key] = $a;
            return 'bad';
        });
        if ($result === 'locked') send(message('Too many attempts', 'Try again in 15 minutes.'), 429);
        if ($result === 'ok') { session_regenerate_id(true); $_SESSION['admin'] = true; redirect('/admin'); }
        send(message('Wrong password', 'Incorrect password.', [u('/admin/login'), 'Try again']), 401);
    }

    if ($get && $path === '/admin') {
        admin_only();
        [$invites, $users, $names] = db_read(fn($db) => [array_reverse($db['invites']), list_users($db), array_column($db['users'], 'name', 'uuid')]);
        $csrf = csrf_field();
        $invRows = '';
        foreach ($invites as $i) {
            $bad = invite_problem($i);
            $revoke = !empty($i['revoked']) ? '' : '<form method="post" action="' . e(u('/admin/invite/' . $i['id'] . '/revoke')) . '" style="display:inline">' . $csrf . '<button class="btn sm danger">Revoke</button></form>';
            $invRows .= '<tr><td>' . ($i['label'] !== '' ? e($i['label']) : '<span class="mut">(no label)</span>') . '</td><td>' . (int)$i['uses'] . '/' . (int)$i['maxUses'] . '</td><td>' . fmt($i['expiresAt']) . '</td>
      <td>' . ($bad ? '<span class="mut">' . e($bad) . '</span>' : 'active') . '</td>
      <td><a class="btn sm ghost" href="' . e(u('/admin/invite/' . $i['id'])) . '">QR / link</a> ' . $revoke . '</td></tr>';
        }
        $userRows = '';
        foreach ($users as $x) {
            $act = !empty($x['revoked']) ? 'restore' : 'revoke';
            $userRows .= '<tr><td>' . e($x['name']) . '</td><td>' . (($x['email'] ?? '') !== '' ? e($x['email']) : '<span class="mut">-</span>') . '</td><td>' . (!empty($x['invitedBy']) ? e($names[$x['invitedBy']] ?? dashed($x['invitedBy'])) : '<span class="mut">-</span>') . '</td><td><code>' . e(dashed($x['uuid'])) . '</code></td><td>' . (!empty($x['manual']) ? '<span class="mut">added by admin</span> ' : '') . fmt($x['acceptedAt']) . '</td>
    <td>' . (!empty($x['revoked']) ? 'revoked' : 'validated') . '</td><td><form method="post" action="' . e(u('/admin/user/' . $x['uuid'] . '/' . $act)) . '">' . $csrf . '
    <button class="btn sm ' . ($act === 'restore' ? 'ghost' : 'danger') . '">' . ($act === 'restore' ? 'Restore' : 'Revoke access') . '</button></form></td></tr>';
        }
        send(page('Admin', '<div class="card"><h1>Create invite</h1>
    <form method="post" action="' . e(u('/admin/invite')) . '">' . $csrf . '<div class="row">
      <div><label>Label (who is it for?)</label><input name="label" maxlength="80"></div>
      <div><label>Max uses</label><input name="maxUses" type="number" min="1" max="1000" value="1"></div>
      <div><label>Expires in (days, blank = never)</label><input name="days" type="number" min="1" max="365" value="7"></div>
      <div><button class="btn" type="submit">Create</button></div></div></form></div>
    <div class="card"><h2>Add player</h2><p class="mut">Validates a player directly, without an invite or ToS acceptance.</p>
    <form method="post" action="' . e(u('/admin/user')) . '">' . $csrf . '<div class="row">
      <div><label>Minecraft name</label><input name="name" maxlength="16" required></div>
      <div><label>UUID (with or without dashes)</label><input name="uuid" maxlength="36" required></div>
      <div><label>Email (optional)</label><input name="email" type="email" maxlength="254"></div>
      <div><button class="btn" type="submit">Add</button></div></div></form></div>
    <div class="card"><h2>Invites</h2><table><tr><th>Label</th><th>Used</th><th>Expires</th><th>Status</th><th></th></tr>' . ($invRows ?: '<tr><td colspan=5 class="mut">None yet</td></tr>') . '</table></div>
    <div class="card"><h2>Validated players</h2><table><tr><th>Name</th><th>Email</th><th>Invited by</th><th>UUID</th><th>Accepted ToS</th><th>Status</th><th></th></tr>' . ($userRows ?: '<tr><td colspan=7 class="mut">None yet</td></tr>') . '</table></div>
    <p class="mut"><a href="' . e(u('/admin/logout')) . '">Sign out</a></p>', true));
    }

    if ($post && $path === '/admin/invite') {
        admin_only(); check_csrf();
        $maxUses = min(1000, max(1, (int)($_POST['maxUses'] ?? 1)));
        $days = (int)($_POST['days'] ?? 0);
        $inv = db_tx(fn(&$db) => create_invite($db, mb_substr((string)($_POST['label'] ?? ''), 0, 80), $maxUses, $days > 0 ? min($days, 365) : null));
        redirect('/admin/invite/' . $inv['id']);
    }

    if ($get && preg_match('#^/admin/invite/([\w-]+)$#', $path, $m)) {
        admin_only();
        $inv = db_read(fn($db) => find_invite($db, $m[1]));
        if (!$inv) send(message('Not found', 'No such invite.'), 404);
        $url = $GLOBALS['PUBLIC_URL'] . '/i/' . $inv['token'];
        send(page('Invite', '<div class="card"><h1>' . ($inv['label'] !== '' ? e($inv['label']) : 'Invite') . '</h1>
    <div class="qr">' . qr_svg($url) . '</div><p><code>' . e($url) . '</code></p>
    <p class="mut">' . (int)$inv['uses'] . '/' . (int)$inv['maxUses'] . ' used · expires ' . fmt($inv['expiresAt']) . '</p>
    <p class="noprint"><button class="btn" onclick="window.print()">Print / display</button> <a class="btn ghost" href="' . e(u('/admin')) . '">Back</a></p></div>'));
    }

    if ($post && preg_match('#^/admin/invite/([\w-]+)/revoke$#', $path, $m)) {
        admin_only(); check_csrf();
        db_tx(function (&$db) use ($m) { revoke_invite($db, $m[1]); });
        redirect('/admin');
    }

    if ($post && $path === '/admin/user') {
        admin_only(); check_csrf();
        $uuid = norm_uuid(trim((string)($_POST['uuid'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $back = [u('/admin'), 'Back'];
        if (!is_uuid($uuid)) send(message('Invalid UUID', 'A UUID is 32 hexadecimal characters, with or without dashes.', $back), 400);
        // The leading dot allows Bedrock players joining through Geyser/Floodgate.
        if (!preg_match('/^\.?\w{1,16}$/D', $name) || strlen($name) > 16) send(message('Invalid name', 'Use up to 16 letters, digits or underscores.', $back), 400);
        if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) send(message('Invalid email', 'Please enter a valid email address.', $back), 400);
        $r = db_tx(fn(&$db) => add_user($db, $uuid, $name, $email));
        if (!$r['ok']) send(message('Player not added', $r['error'], $back), 409);
        redirect('/admin');
    }

    if ($post && preg_match('#^/admin/user/([0-9a-f]{32})/(revoke|restore)$#', $path, $m)) {
        admin_only(); check_csrf();
        db_tx(function (&$db) use ($m) { set_user_revoked($db, $m[1], $m[2] === 'revoke'); });
        redirect('/admin');
    }

    if ($get && $path === '/admin/logout') {
        start_session();
        $_SESSION = [];
        session_destroy();
        redirect('/');
    }

    send(message('Not found', 'That page does not exist.'), 404);
}
