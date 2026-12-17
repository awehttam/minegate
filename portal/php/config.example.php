<?php
// MineGate portal settings. Copy this file to config.php and edit the values below.
return [
    // Public URL of this portal, no trailing slash, e.g. https://example.com/minegate
    // Leave '' to auto-detect from the request (set it explicitly if you're behind a proxy).
    'public_url'        => '',

    // Admin login password. Plain text, or a hash from: php -r "echo password_hash('secret', PASSWORD_DEFAULT);"
    'admin_password'    => 'change-me',

    // Shared secret with the Fabric mod (config/minegate.json "apiKey")
    'server_api_key'    => 'change-me',

    'server_name'       => 'My Server',
    'server_address'    => 'play.example.com',

    // Optional "Play now" link; leave empty to hide the button. {address} and {name} are substituted.
    // Java Edition has no official protocol handler (minecraft:// opens Bedrock on Windows), so this
    // only works if players have a third-party handler such as McURL installed.
    'play_url_template' => '',

    'tos_version'       => '1',

    // Require guests to enter an email address on the ToS page (default false = optional).
    'require_email'     => false,

    // Max unredeemed codes outstanding per invite at once (default 10). Raise it if many guests scan a
    // shared QR code at the same time; codes expire after 30 minutes.
    'max_pending_codes' => 10,

    // Let validated players create invites in-game with /invite (single use). Each player may have
    // member_invite_quota unused invites open at once; each expires after member_invite_days days.
    'member_invites'      => true,
    'member_invite_quota' => 2,
    'member_invite_days'  => 7,

    // When a user is revoked their open invites are always revoked. Set true to also revoke every user they
    // invited (and those users' invitees, and so on). Default false: already-validated invitees keep access.
    'revoke_cascade_users' => false,

    // Where db.php and sessions are kept. Best placed OUTSIDE public_html, e.g. '/home/you/minegate-data'.
    // The default is protected by .htaccess and a PHP guard, but outside the web root is safer.
    'data_dir'          => __DIR__ . '/data',
];
