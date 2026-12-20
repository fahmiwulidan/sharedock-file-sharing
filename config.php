<?php
/**
 * ShareDock Configuration
 *
 * Central settings for file limits, expiry, WebRTC STUN servers,
 * security secrets, and localization.
 */

declare(strict_types=1);

// Application identity
define('SHAREDOCK_APP_NAME', 'ShareDock');
define('SHAREDOCK_VERSION', '1.0.0');

// Directory paths (absolute)
define('SHAREDOCK_ROOT', __DIR__);
define('SHAREDOCK_DATA_DIR', SHAREDOCK_ROOT . DIRECTORY_SEPARATOR . 'data');
define('SHAREDOCK_UPLOADS_DIR', SHAREDOCK_ROOT . DIRECTORY_SEPARATOR . 'uploads');
define('SHAREDOCK_RELAY_DIR', SHAREDOCK_ROOT . DIRECTORY_SEPARATOR . 'relay');
define('SHAREDOCK_LANG_DIR', SHAREDOCK_ROOT . DIRECTORY_SEPARATOR . 'lang');

// Mode B (Link & QR) settings
define('SHAREDOCK_MAX_FILE_SIZE', 200 * 1024 * 1024); // 200 MB per file
define('SHAREDOCK_SHARE_EXPIRY_HOURS', 24);           // Default 24 hours

// Mode A (P2P + Relay) settings
define('SHAREDOCK_MAX_RELAY_SESSION_SIZE', 100 * 1024 * 1024); // 100 MB per relay session
define('SHAREDOCK_MAX_RELAY_CHUNK_SIZE', 2 * 1024 * 1024);     // 2 MB max per HTTP chunk upload
define('SHAREDOCK_RELAY_EXPIRY_SECONDS', 600);                 // 10 minutes
define('SHAREDOCK_PEER_TIMEOUT_SECONDS', 30);                  // Prune unseen peers after 30s
define('SHAREDOCK_POLL_TIMEOUT_SECONDS', 25);                  // Long-poll wait timeout
define('SHAREDOCK_SSE_TIMEOUT_SECONDS', 25);                   // SSE stream cycle duration
define('SHAREDOCK_ICE_TIMEOUT_MS', 8000);                      // Switch to relay after 8s ICE failure
define('SHAREDOCK_LARGE_FILE_WARNING_BYTES', 500 * 1024 * 1024); // 500 MB warning threshold

// Rate limiting & transfer concurrency
define('SHAREDOCK_MAX_CONCURRENT_TRANSFERS', 3); // Per peer
define('SHAREDOCK_MAX_SHARES_PER_HOUR', 20);     // Per IP

// WebRTC ICE servers (STUN only, relay handled by relay.php)
define('SHAREDOCK_ICE_SERVERS', [
    ['urls' => 'stun:stun.l.google.com:19302'],
    ['urls' => 'stun:stun1.l.google.com:19302'],
]);

// Cron cleanup secret (?key=CRON_SECRET). Change this in production!
define(
    'SHAREDOCK_CRON_SECRET',
    getenv('SHAREDOCK_CRON_SECRET') ?: 'sharedock-change-this-cron-secret-2026'
);

// Supported languages (default: id)
define('SHAREDOCK_SUPPORTED_LANGS', ['id', 'en', 'zh']);
define('SHAREDOCK_DEFAULT_LANG', 'id');

// Transport mode: 'poll' (default, shared-hosting friendly) or 'sse' (optional)
define('SHAREDOCK_DEFAULT_TRANSPORT', 'poll');

// Disallowed executable extensions for uploads and relay
define('SHAREDOCK_BLOCKED_EXTENSIONS', [
    'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phtml', 'phar',
    'htaccess', 'htpasswd', 'cgi', 'fcgi', 'pl', 'py', 'pyc', 'sh', 'bash',
    'zsh', 'ksh', 'csh', 'exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'vbs', 'vbe',
    'asp', 'aspx', 'jsp', 'jspx', 'shtml',
]);
