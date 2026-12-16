# MineGate

Invite-only gateway for a Minecraft: Java Edition server.

1. An admin creates an invite and shares the link or QR code.
2. The guest opens it and accepts the Terms of Service. The site gives them a one-time code.
3. The guest joins the server. Because they aren't validated yet, the mod holds them in place (frozen, spectator, muted). They type `/redeem <code>` in chat.
4. The mod sends the code plus the player's UUID to the portal. The server's `online-mode` login has already proven that UUID, so no Microsoft/Mojang API approval is needed. The portal validates the player and the mod releases them.
5. Anyone who isn't validated and doesn't redeem in time is kicked ("You need an invite to join this server.").

```
portal/       Node.js web portal (invites, ToS, redeem codes, admin, mod API)
fabric-mod/   Fabric server mod (Minecraft 26.4, Java 25)
```

## Portal

Requires Node 22+.

```
cd portal
npm install
cp .env.example .env     # then edit
npm start
```

Admin UI: `<PUBLIC_URL>/admin` (password = `ADMIN_PASSWORD`). Create an invite there; its page shows the link and a printable QR code.

### Configuration (`portal/.env`)

| Variable | Purpose |
|---|---|
| `PUBLIC_URL` | Public base URL; used in invite links |
| `PORT` | Listen port (default 3000) |
| `SESSION_SECRET` | Long random string for signing cookies |
| `ADMIN_PASSWORD` | Admin login |
| `SERVER_API_KEY` | Shared secret with the mod |
| `MC_SERVER_NAME`, `MC_SERVER_ADDRESS` | Shown on the Play page |
| `PLAY_URL_TEMPLATE` | Play button link; `{address}` and `{name}` are substituted |
| `TOS_VERSION` | Recorded with each acceptance |

Edit `portal/tos.txt` (placeholder text) before going live.

### Production

Set `NODE_ENV=production`, serve over HTTPS (e.g. behind a reverse proxy), and set real values for `SESSION_SECRET`, `ADMIN_PASSWORD` and `SERVER_API_KEY`. In production the portal refuses to start with default secrets.

Data is stored in `portal/data/db.json`; back it up.

### Play now link

Java Edition has no official URL scheme to launch the game and connect. The default `minecraft://{address}` only works for players with a handler such as the third-party McURL installed. The Play page also shows the server address to paste into Multiplayer → Add Server. Change `PLAY_URL_TEMPLATE` if you use a different handler.

### Mod API

Both require `Authorization: Bearer <SERVER_API_KEY>`.

- `GET /api/verify/<uuid>` returns `{"allowed":true|false}`.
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
| `apiKey` | Must equal the portal's `SERVER_API_KEY` |
| `timeoutMs` | HTTP timeout |
| `allowedCacheSeconds` / `deniedCacheSeconds` | How long answers are cached |
| `failOpen` | If the portal is unreachable: `true` admits players, `false` (default) kicks them |
| `alwaysAllow` | UUIDs that always get in (e.g. the owner) |
| `quarantineSeconds` | How long an unvalidated player is held to run `/redeem` (default 300) |
| `maxQuarantined` | Max players held at once; extras are kicked immediately (default 8) |
| `maxRedeemAttempts` | Wrong codes before a kick (default 5) |
| `kickMessage`, `unavailableMessage` | Kick texts |

Notes:
- Unvalidated players are put in spectator mode, frozen in place and muted (chat, /msg, /me) until they redeem or time out. Their previous game mode is restored on redeem or disconnect.
- Other players still see the "joined the game" message and tab-list entry for held players.
- Anyone who knows the address can occupy the `maxQuarantined` slots for up to `quarantineSeconds`, which can briefly block legitimate guests from redeeming.
- Run the server with `online-mode=true`; otherwise UUIDs can be spoofed.
- To target another Minecraft version, update `gradle.properties` and `fabric.mod.json` (see https://fabricmc.net/develop).
