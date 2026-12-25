# MineGate

Invite-only gateway for a Minecraft: Java Edition server.

1. An admin creates an invite and shares the link or QR code.
2. The guest opens it and accepts the Terms of Service. The site gives them a one-time code.
3. The guest joins the server. Because they aren't validated yet, the mod holds them in place (frozen, spectator, no chat). They type `/redeem <code>` in chat.
4. The mod sends the code plus the player's UUID to the portal. The server's `online-mode` login has already proven that UUID, so no Microsoft/Mojang API approval is needed. The portal validates the player and the mod releases them.
5. Anyone who isn't validated and doesn't redeem in time is kicked ("You need an invite to join this server.").
6. Validated players can invite others by typing `/invite` in game (see [Member invites](#member-invites)).

```
portal/php/   PHP web portal (invites, ToS, redeem codes, admin, mod API)
fabric-mod/   Fabric server mod (Minecraft 26.4, Java 25)
```

## Portal

Requires PHP 8.1+ on any shared host or web server (Apache with `mod_rewrite` is assumed by the bundled `.htaccess`). No database or Composer packages needed.

```
cd portal/php
cp config.example.php config.php     # then edit
php -S localhost:8000 index.php      # local testing only
```

For a real deployment, upload `portal/php/` to your web host and edit `config.php` there.

Admin UI: `<public_url>/admin` (password = `admin_password`). Create an invite there; its page shows the link and a printable QR code.

### Configuration (`portal/php/config.php`)

| Key | Purpose |
|---|---|
| `public_url` | Public base URL, no trailing slash; used in invite links. Empty auto-detects from the request (set it explicitly behind a proxy) |
| `admin_password` | Admin login. Plain text, or a hash from `password_hash()` |
| `server_api_key` | Shared secret with the mod |
| `server_name`, `server_address` | Shown on the Play page |
| `play_url_template` | Play button link; `{address}` and `{name}` are substituted. Empty hides the button |
| `tos_version` | Recorded with each acceptance |
| `member_invites` | Let validated players create invites with `/invite` (default `true`) |
| `member_invite_quota` | Unused invites a player may have open at once (default 2) |
| `member_invite_days` | Days until a member-created invite expires (default 7) |
| `revoke_cascade_users` | Also revoke users invited by a revoked user (default `false`; see Member invites) |
| `max_pending_codes` | Max unredeemed codes per invite at once (default 10) |
| `data_dir` | Where the database and sessions are kept (default `portal/php/data`) |

Before going live, copy `portal/php/tos.example.txt` to `portal/php/tos.txt` and edit it. `tos.txt` is gitignored; if it doesn't exist the portal shows the placeholder `tos.example.txt`.

### Member invites

A validated player types `/invite` in game and gets a clickable, single-use invite link. Each player may have `member_invite_quota` unused invites open at once; an invite stops counting once it is used, expires or is revoked. Set `member_invites` to `false` to turn the feature off.

Each invite records who created it and each user records who invited them (`invitedBy`, shown in the admin players list). Revoking a user always revokes their open invites, so no further guests can join through them; people who already validated keep access. Set `revoke_cascade_users` to `true` to also revoke everyone they invited, and those people's invitees in turn. Restoring a user never cascades; restore each person individually. Players with no inviter on record (admin invites, or joined before this feature) are never affected by a cascade.

### Production

Serve over HTTPS and set real values for `admin_password` and `server_api_key`; the portal rejects admin login and mod API calls while they are still `change-me`. Set `data_dir` to a folder outside the web root if you can.

Data is stored in `data_dir/db.php` (a PHP-guarded JSON file); back it up.

### Data directory permissions

`data_dir` (default `portal/php/data`) must be writable by the user the web server or PHP runs as. The portal creates `db.php` and `sessions/` there on first use. If it can't write, requests fail with an HTTP 500. The mod then reports the portal as unavailable or the API key as rejected, which looks like an API key problem but isn't. The real cause ("Cannot open .../db.php (check permissions)") is in the PHP or web server error log.

- **Shared hosting (PHP runs as your own account):** `chmod 755 data` is normally enough.
- **Your own server (PHP runs as `www-data`, `apache` or `nginx`):** give that user ownership.

  ```
  sudo chown -R www-data:www-data /path/to/data
  sudo chmod 750 /path/to/data
  ```

  Use `770` instead of `750` if you also need your own account to write there. An existing `db.php` should be `640` or `660`.
- Don't use `777`. The data holds player UUIDs and admin session files.
- If you set `data_dir` outside the web root, create the folder first and apply the same ownership and permissions.

### Play now link

Java Edition has no official URL scheme to launch the game and connect. A link such as `minecraft://{address}` only works for players with a handler such as the third-party McURL installed. The Play page also shows the server address to paste into Multiplayer → Add Server. Set `play_url_template` in `config.php` to enable the button (it is hidden by default).

### Mod API

All require `Authorization: Bearer <server_api_key>`.

- `GET /api/verify/<uuid>` returns `{"allowed":true|false}`.
- `POST /api/invite` with JSON `{uuid}` returns `{"ok":true,"url":"...","days":7}` or `{"ok":false,"error":"..."}`. Fails if the player isn't validated, has hit the quota, or `member_invites` is off.
- `POST /api/redeem` with JSON `{uuid, name, code}` returns `{"ok":true}` or `{"ok":false,"error":"..."}`. Codes last 30 minutes and are single-use; the invite use is consumed on redeem. Wrong codes are rate-limited globally.

## Fabric mod

Requires Java 25.

```
cd fabric-mod
./gradlew build          # jar in build/libs/minegate-1.0.0.jar
```

Install on the server: put `minegate-1.0.0.jar` and [Fabric API](https://modrinth.com/mod/fabric-api) in `mods/`. Start once to generate `config/minegate.json`, then edit:

| Key | Purpose |
|---|---|
| `gatewayUrl` | Portal base URL |
| `apiKey` | Must equal the portal's `server_api_key` |
| `timeoutMs` | HTTP timeout |
| `allowedCacheSeconds` / `deniedCacheSeconds` | How long answers are cached |
| `failOpen` | If the portal is unreachable: `true` admits players, `false` (default) kicks them |
| `alwaysAllow` | UUIDs that always get in (e.g. the owner) |
| `quarantineSeconds` | How long an unvalidated player is held to run `/redeem` (default 300) |
| `maxQuarantined` | Max players held at once; extras are kicked immediately (default 8) |
| `allowChatWhileHeld` | `true` lets unvalidated players send and see chat, /me and /teammsg while held (default `false`). /msg is always blocked |
| `maxRedeemAttempts` | Wrong codes before a kick (default 5) |
| `kickMessage`, `unavailableMessage` | Kick texts |

Commands: `/redeem <code>` (unvalidated players) and `/invite` (validated players; held players are refused).

Notes:
- Unvalidated players are put in spectator mode, and frozen in place until they redeem or time out. They can't send or see chat, /me, /teammsg or system messages (joins, deaths, advancements etc.) unless `allowChatWhileHeld` is on. /msg (/tell, /w) is blocked in both directions regardless. Their previous game mode is restored on redeem or disconnect.
- Other players still see the "joined the game" message and tab-list entry for held players.
- Anyone who knows the address can occupy the `maxQuarantined` slots for up to `quarantineSeconds`, which can briefly block legitimate guests from redeeming.
- Run the server with `online-mode=true`; otherwise UUIDs can be spoofed.
- To target another Minecraft version, update `gradle.properties` and `fabric.mod.json` (see https://fabricmc.net/develop).
