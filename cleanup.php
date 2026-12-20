<?php
/**
 * ShareDock Cleanup Script (CLI Cron + ?key=CRON_SECRET HTTP endpoint)
 *
 * Prunes stale peers (>30s), old signaling events, expired Mode B shares
 * (and their upload directories), and expired Mode A relay directories.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    sd_init_session(true);
    $key = (string) ($_GET['key'] ?? '');
    if ($key === '' || !hash_equals(SHAREDOCK_CRON_SECRET, $key)) {
        sd_json_response(['ok' => false, 'error' => 'Forbidden'], 403);
    }
}

$stats = sd_run_cleanup();

if ($isCli) {
    echo json_encode(['ok' => true, 'timestamp' => date('c'), 'stats' => $stats], JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

sd_json_response([
    'ok' => true,
    'timestamp' => date('c'),
    'stats' => $stats,
]);
