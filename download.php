<?php
/**
 * ShareDock Mode B File Download Streamer (GET)
 *
 * Streams an individual file from /uploads/{code}/ as an attachment
 * with strict path traversal and expiry checks.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

sd_init_session(true);

$code = trim((string) ($_GET['c'] ?? ''));
$fileId = trim((string) ($_GET['f'] ?? ''));

if (!sd_validate_token_id($code, 4, 32) || !preg_match('/^f\d+$/', $fileId)) {
    http_response_code(400);
    exit('Invalid download parameters.');
}

$sharesFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'shares.json';
$data = sd_json_read($sharesFile, ['shares' => []]);
$share = $data['shares'][$code] ?? null;

if (!is_array($share)) {
    http_response_code(404);
    exit('Share not found.');
}

if (time() >= (int) ($share['expiresAt'] ?? 0)) {
    http_response_code(410);
    exit('This share has expired.');
}

$targetFile = null;
foreach (($share['files'] ?? []) as $file) {
    if (($file['id'] ?? '') === $fileId) {
        $targetFile = $file;
        break;
    }
}

if ($targetFile === null) {
    http_response_code(404);
    exit('File not found in this share.');
}

$shareDir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $code;
$filePath = $shareDir . DIRECTORY_SEPARATOR . (string) ($targetFile['storedName'] ?? '');

if (!is_file($filePath) || !sd_is_path_within($filePath, $shareDir)) {
    http_response_code(404);
    exit('File missing on server.');
}

$safeName = sd_sanitize_filename((string) ($targetFile['name'] ?? 'download'));
$size = filesize($filePath);

@set_time_limit(0);
while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: application/octet-stream');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Content-Disposition: attachment; filename="' . str_replace('"', '_', $safeName) . '"; filename*=UTF-8\'\'' . rawurlencode($safeName));
if ($size !== false) {
    header('Content-Length: ' . $size);
}

$fp = fopen($filePath, 'rb');
if ($fp !== false) {
    while (!feof($fp)) {
        if (connection_aborted()) {
            break;
        }
        echo fread($fp, 1048576);
        @flush();
    }
    fclose($fp);
}
exit;
