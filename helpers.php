<?php
/**
 * ShareDock Core Helpers
 *
 * Shared utilities for flock()-safe JSON storage, CSRF validation,
 * filename sanitization, rate limiting, language loading, and cleanup.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Determine whether the current request uses HTTPS (including reverse proxies).
 */
function sd_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443;
}

/**
 * Build the base URL of the application (scheme + host + base path).
 */
function sd_base_url(): string
{
    $scheme = sd_is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    $segments = array_filter(explode('/', trim($scriptDir, '/')), static fn(string $part): bool => $part !== '');
    $encodedPath = implode('/', array_map(
        static fn(string $part): string => rawurlencode(rawurldecode($part)),
        $segments
    ));
    $basePath = $encodedPath !== '' ? '/' . $encodedPath : '';
    return $scheme . '://' . $host . $basePath;
}

/**
 * Ensure required runtime directories exist.
 */
function sd_ensure_directories(): void
{
    foreach ([SHAREDOCK_DATA_DIR, SHAREDOCK_UPLOADS_DIR, SHAREDOCK_RELAY_DIR] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }
}

/**
 * Initialize PHP session, generate CSRF token if missing, and optionally
 * release the session file lock immediately to prevent blocking long-polls.
 */
function sd_init_session(bool $releaseLock = true): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('SHAREDOCK_SESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => sd_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
    }

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    $token = $_SESSION['csrf_token'];

    // Critical for long-polling / SSE: release PHP's exclusive session lock
    // so concurrent register/signal/upload requests from the same browser do not stall.
    if ($releaseLock && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    return $token;
}

/**
 * Verify CSRF token from POST body, JSON payload, or X-CSRF-Token header.
 */
function sd_verify_csrf(?array $jsonBody = null): bool
{
    $expected = sd_init_session(true);
    $provided = '';

    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $provided = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
    } elseif (isset($_POST['csrf_token'])) {
        $provided = (string) $_POST['csrf_token'];
    } elseif ($jsonBody !== null && isset($jsonBody['csrf_token'])) {
        $provided = (string) $jsonBody['csrf_token'];
    }

    return $provided !== '' && hash_equals($expected, $provided);
}

/**
 * Send a JSON response and terminate execution.
 */
function sd_json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Read JSON body from php://input safely.
 */
function sd_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Read a JSON file under a shared flock().
 */
function sd_json_read(string $filePath, array $default = []): array
{
    sd_ensure_directories();
    if (!file_exists($filePath)) {
        return $default;
    }

    $fp = @fopen($filePath, 'rb');
    if ($fp === false) {
        return $default;
    }

    $data = $default;
    if (flock($fp, LOCK_SH)) {
        $raw = stream_get_contents($fp);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);

    return $data;
}

/**
 * Atomically read, mutate, and write a JSON file under an exclusive flock().
 *
 * The callback receives &$data (array) and may return any value to forward to caller.
 */
function sd_json_update(string $filePath, callable $mutator, array $default = []): mixed
{
    sd_ensure_directories();
    $fp = @fopen($filePath, 'c+b');
    if ($fp === false) {
        throw new RuntimeException('Unable to open data store: ' . basename($filePath));
    }

    $result = null;
    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Unable to acquire lock on: ' . basename($filePath));
        }

        $raw = stream_get_contents($fp);
        $data = $default;
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        $result = $mutator($data);

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($encoded === false) {
            throw new RuntimeException('Failed to encode JSON for: ' . basename($filePath));
        }

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $encoded);
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }

    return $result;
}

/**
 * Validate a peer ID (8-24 safe characters).
 */
function sd_validate_peer_id(string $peerId): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{8,24}$/', $peerId);
}

/**
 * Validate a share code or relay session ID.
 */
function sd_validate_token_id(string $id, int $min = 6, int $max = 40): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{' . $min . ',' . $max . '}$/', $id);
}

/**
 * Generate a URL-safe random share code avoiding ambiguous characters.
 */
function sd_generate_code(int $length = 8): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/**
 * Sanitize a device name for display.
 */
function sd_sanitize_device_name(string $name): string
{
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '');
    if ($name === '') {
        return 'Device';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($name, 0, 40, 'UTF-8');
    }
    return substr($name, 0, 40);
}

/**
 * Sanitize an uploaded/relayed filename and block path traversal.
 */
function sd_sanitize_filename(string $filename): string
{
    // Normalize Windows/Unix slashes before basename
    $filename = str_replace('\\', '/', $filename);
    $base = basename($filename);
    // Remove control characters, null bytes, and reserved filesystem symbols
    $base = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]+/u', '_', $base) ?? '';
    $base = trim($base, ". \t\n\r\0\x0B");

    if ($base === '' || $base === '.' || $base === '..') {
        return 'file_' . bin2hex(random_bytes(4));
    }

    if (function_exists('mb_strlen') && mb_strlen($base, 'UTF-8') > 180) {
        $ext = pathinfo($base, PATHINFO_EXTENSION);
        $stem = pathinfo($base, PATHINFO_FILENAME);
        $stem = mb_substr($stem, 0, 160, 'UTF-8');
        $base = $ext !== '' ? ($stem . '.' . $ext) : $stem;
    }

    return $base;
}

/**
 * Check whether a filename carries a blocked executable or server-config extension.
 * Inspects both the final extension and multi-extension tricks (e.g., payload.php.jpg).
 */
function sd_is_blocked_filename(string $filename): bool
{
    $base = strtolower(basename(str_replace('\\', '/', $filename)));
    if ($base === '.htaccess' || $base === '.htpasswd') {
        return true;
    }

    $ext = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));
    if ($ext !== '' && in_array($ext, SHAREDOCK_BLOCKED_EXTENSIONS, true)) {
        return true;
    }

    // Guard against Apache mod_mime multi-extension execution (e.g., shell.php.txt)
    $parts = explode('.', ltrim($base, '.'));
    if (count($parts) > 2) {
        array_shift($parts);
        foreach ($parts as $segment) {
            if (in_array($segment, ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'cgi', 'pl', 'py', 'sh'], true)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Verify a target path resides strictly inside an allowed base directory.
 */
function sd_is_path_within(string $targetPath, string $baseDir): bool
{
    $realBase = realpath($baseDir);
    $realTarget = realpath($targetPath);
    if ($realBase === false || $realTarget === false) {
        return false;
    }
    $realBase = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    return str_starts_with($realTarget, $realBase);
}

/**
 * Recursively remove a directory and all files inside it.
 */
function sd_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            sd_rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Format byte count into human-readable string.
 */
function sd_format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    $idx = 0;
    while ($value >= 1024 && $idx < count($units) - 1) {
        $value /= 1024;
        $idx++;
    }
    return number_format($value, $value >= 10 ? 1 : 2) . ' ' . $units[$idx];
}

/**
 * Parse PHP shorthand size strings like "8M", "128M", "1G" into bytes.
 */
function sd_parse_ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return 0;
    }
    $unit = strtolower(substr($value, -1));
    $num = (float) $value;
    return match ($unit) {
        'g' => (int) ($num * 1024 * 1024 * 1024),
        'm' => (int) ($num * 1024 * 1024),
        'k' => (int) ($num * 1024),
        default => (int) $num,
    };
}

/**
 * Determine client IP address safely for rate limiting.
 */
function sd_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/**
 * Enforce hourly rate limit for Mode B share creation (max 20 shares/hour/IP).
 */
function sd_check_and_increment_share_rate_limit(string $ip): bool
{
    $rateFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'ratelimits.json';
    $now = time();
    $window = 3600;
    $ipKey = hash('sha256', $ip);

    return (bool) sd_json_update($rateFile, static function (array &$data) use ($ipKey, $now, $window): bool {
        if (!isset($data['shares']) || !is_array($data['shares'])) {
            $data['shares'] = [];
        }

        // Prune expired timestamps across all buckets
        foreach ($data['shares'] as $key => $timestamps) {
            if (!is_array($timestamps)) {
                unset($data['shares'][$key]);
                continue;
            }
            $filtered = array_values(array_filter(
                $timestamps,
                static fn($ts): bool => is_int($ts) && ($now - $ts) < $window
            ));
            if ($filtered === []) {
                unset($data['shares'][$key]);
            } else {
                $data['shares'][$key] = $filtered;
            }
        }

        $current = $data['shares'][$ipKey] ?? [];
        if (count($current) >= SHAREDOCK_MAX_SHARES_PER_HOUR) {
            return false;
        }

        $current[] = $now;
        $data['shares'][$ipKey] = $current;
        return true;
    }, ['shares' => []]);
}

/**
 * Resolve active language ('id', 'en', 'zh') from ?lang= or cookie, defaulting to 'id'.
 */
function sd_resolve_lang(): string
{
    $lang = SHAREDOCK_DEFAULT_LANG;

    if (isset($_GET['lang']) && is_string($_GET['lang'])) {
        $candidate = strtolower(trim($_GET['lang']));
        if (in_array($candidate, SHAREDOCK_SUPPORTED_LANGS, true)) {
            $lang = $candidate;
            if (!headers_sent()) {
                setcookie('sharedock_lang', $lang, [
                    'expires' => time() + (365 * 86400),
                    'path' => '/',
                    'secure' => sd_is_https(),
                    'httponly' => false,
                    'samesite' => 'Lax',
                ]);
            }
            return $lang;
        }
    }

    if (isset($_COOKIE['sharedock_lang']) && is_string($_COOKIE['sharedock_lang'])) {
        $candidate = strtolower(trim($_COOKIE['sharedock_lang']));
        if (in_array($candidate, SHAREDOCK_SUPPORTED_LANGS, true)) {
            return $candidate;
        }
    }

    return $lang;
}

/**
 * Load translation dictionary for the given language code.
 */
function sd_load_translations(string $lang): array
{
    if (!in_array($lang, SHAREDOCK_SUPPORTED_LANGS, true)) {
        $lang = SHAREDOCK_DEFAULT_LANG;
    }
    $path = SHAREDOCK_LANG_DIR . DIRECTORY_SEPARATOR . $lang . '.php';
    if (!file_exists($path)) {
        $path = SHAREDOCK_LANG_DIR . DIRECTORY_SEPARATOR . SHAREDOCK_DEFAULT_LANG . '.php';
    }
    $dict = require $path;
    return is_array($dict) ? $dict : [];
}

/**
 * Escape HTML special characters safely.
 */
function sd_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Prune stale peers, expired signals, expired shares, and expired relay sessions.
 * Returns a summary of removed items for cleanup.php reporting.
 */
function sd_run_cleanup(): array
{
    sd_ensure_directories();
    $now = time();
    $stats = [
        'peers_pruned' => 0,
        'signals_pruned' => 0,
        'transfers_pruned' => 0,
        'shares_pruned' => 0,
        'relays_pruned' => 0,
        'orphan_dirs_pruned' => 0,
    ];

    // 1. Prune stale peers
    $peersFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json';
    $stats['peers_pruned'] = (int) sd_json_update($peersFile, static function (array &$data) use ($now): int {
        $removed = 0;
        $peers = $data['peers'] ?? [];
        if (!is_array($peers)) {
            $peers = [];
        }
        foreach ($peers as $id => $peer) {
            $lastSeen = (int) ($peer['lastSeen'] ?? 0);
            if (($now - $lastSeen) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
                unset($peers[$id]);
                $removed++;
            }
        }
        $data['peers'] = $peers;
        return $removed;
    }, ['peers' => []]);

    // 2. Prune old signaling events & stale active transfer slots
    $signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';
    $sigCounts = sd_json_update($signalsFile, static function (array &$data) use ($now): array {
        $sigRemoved = 0;
        $txRemoved = 0;
        $queues = $data['queues'] ?? [];
        if (is_array($queues)) {
            foreach ($queues as $peerId => $events) {
                if (!is_array($events)) {
                    unset($queues[$peerId]);
                    continue;
                }
                $kept = [];
                foreach ($events as $ev) {
                    $ts = (int) ($ev['ts'] ?? 0);
                    if (($now - $ts) <= 120) {
                        $kept[] = $ev;
                    } else {
                        $sigRemoved++;
                    }
                }
                if ($kept === []) {
                    unset($queues[$peerId]);
                } else {
                    $queues[$peerId] = $kept;
                }
            }
        }
        $data['queues'] = $queues;

        $active = $data['activeTransfers'] ?? [];
        if (is_array($active)) {
            foreach ($active as $txId => $tx) {
                $ts = (int) ($tx['ts'] ?? 0);
                if (($now - $ts) > SHAREDOCK_RELAY_EXPIRY_SECONDS) {
                    unset($active[$txId]);
                    $txRemoved++;
                }
            }
        }
        $data['activeTransfers'] = $active;

        return [$sigRemoved, $txRemoved];
    }, ['queues' => [], 'activeTransfers' => []]);
    $stats['signals_pruned'] = (int) ($sigCounts[0] ?? 0);
    $stats['transfers_pruned'] = (int) ($sigCounts[1] ?? 0);

    // 3. Prune expired Mode B shares & delete upload folders
    $sharesFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'shares.json';
    $expiredShareDirs = sd_json_update($sharesFile, static function (array &$data) use ($now): array {
        $toDelete = [];
        $shares = $data['shares'] ?? [];
        if (!is_array($shares)) {
            $shares = [];
        }
        foreach ($shares as $code => $share) {
            $expiresAt = (int) ($share['expiresAt'] ?? 0);
            if ($expiresAt > 0 && $now >= $expiresAt) {
                $toDelete[] = (string) $code;
                unset($shares[$code]);
            }
        }
        $data['shares'] = $shares;
        return $toDelete;
    }, ['shares' => []]);

    foreach ($expiredShareDirs as $code) {
        if (sd_validate_token_id($code, 4, 32)) {
            $dir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $code;
            if (is_dir($dir)) {
                sd_rrmdir($dir);
                $stats['shares_pruned']++;
            }
        }
    }

    // 4. Prune expired Mode A relay sessions
    $relayFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'relay.json';
    $expiredRelayDirs = sd_json_update($relayFile, static function (array &$data) use ($now): array {
        $toDelete = [];
        $sessions = $data['sessions'] ?? [];
        if (!is_array($sessions)) {
            $sessions = [];
        }
        foreach ($sessions as $sid => $session) {
            $expiresAt = (int) ($session['expiresAt'] ?? 0);
            if ($expiresAt > 0 && $now >= $expiresAt) {
                $toDelete[] = (string) $sid;
                unset($sessions[$sid]);
            }
        }
        $data['sessions'] = $sessions;
        return $toDelete;
    }, ['sessions' => []]);

    foreach ($expiredRelayDirs as $sid) {
        if (sd_validate_token_id($sid, 6, 48)) {
            $dir = SHAREDOCK_RELAY_DIR . DIRECTORY_SEPARATOR . $sid;
            if (is_dir($dir)) {
                sd_rrmdir($dir);
                $stats['relays_pruned']++;
            }
        }
    }

    // 5. Remove orphaned relay subdirectories older than RELAY_EXPIRY_SECONDS
    $relayEntries = @scandir(SHAREDOCK_RELAY_DIR);
    if (is_array($relayEntries)) {
        $activeRelays = sd_json_read($relayFile, ['sessions' => []])['sessions'] ?? [];
        foreach ($relayEntries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
                continue;
            }
            $path = SHAREDOCK_RELAY_DIR . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !isset($activeRelays[$entry])) {
                $mtime = @filemtime($path) ?: $now;
                if (($now - $mtime) > SHAREDOCK_RELAY_EXPIRY_SECONDS) {
                    sd_rrmdir($path);
                    $stats['orphan_dirs_pruned']++;
                }
            }
        }
    }

    return $stats;
}

/**
 * Lightweight passive cleanup triggered occasionally during requests so shared
 * hosting without a configured cron still sweeps expired relay/share files.
 */
function sd_maybe_passive_cleanup(): void
{
    $marker = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . '.last_cleanup';
    $now = time();
    $last = @filemtime($marker) ?: 0;
    if (($now - $last) < 120) {
        return;
    }
    @touch($marker);
    sd_run_cleanup();
}
