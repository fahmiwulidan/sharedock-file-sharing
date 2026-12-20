<?php
/**
 * ShareDock Mode B ZIP Archive Downloader (GET)
 *
 * Bundles all files in a share into a single ZIP stream when ZipArchive is available.
 * When ZipArchive is unavailable, view.php automatically falls back to sequential downloads.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

sd_init_session(true);

if (!class_exists('ZipArchive')) {
    sd_json_response(['ok' => false, 'error' => 'ZipArchive extension is not enabled on this server'], 501);
}

$code = trim((string) ($_GET['c'] ?? ''));
if (!sd_validate_token_id($code, 4, 32)) {
    http_response_code(400);
    exit('Invalid share code.');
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

$shareDir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $code;
$files = is_array($share['files'] ?? null) ? $share['files'] : [];
if ($files === []) {
    http_response_code(404);
    exit('No files in share.');
}

$tmpZip = tempnam(sys_get_temp_dir(), 'sdzip_');
if ($tmpZip === false) {
    http_response_code(500);
    exit('Unable to allocate temporary ZIP file.');
}

$zip = new ZipArchive();
if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    @unlink($tmpZip);
    http_response_code(500);
    exit('Unable to create ZIP archive.');
}

$usedNames = [];
foreach ($files as $file) {
    $filePath = $shareDir . DIRECTORY_SEPARATOR . (string) ($file['storedName'] ?? '');
    if (!is_file($filePath) || !sd_is_path_within($filePath, $shareDir)) {
        continue;
    }

    $entryName = sd_sanitize_filename((string) ($file['name'] ?? 'file'));
    if (isset($usedNames[$entryName])) {
        $usedNames[$entryName]++;
        $ext = pathinfo($entryName, PATHINFO_EXTENSION);
        $stem = pathinfo($entryName, PATHINFO_FILENAME);
        $entryName = $stem . '_' . $usedNames[$entryName] . ($ext !== '' ? '.' . $ext : '');
    } else {
        $usedNames[$entryName] = 1;
    }

    $zip->addFile($filePath, $entryName);
}
$zip->close();

$zipSize = filesize($tmpZip);
$zipFilename = 'ShareDock-' . $code . '.zip';

@set_time_limit(0);
while (ob_get_level() > 0) {
    @ob_end_clean();
}

header('Content-Type: application/zip');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Content-Disposition: attachment; filename="' . $zipFilename . '"');
if ($zipSize !== false) {
    header('Content-Length: ' . $zipSize);
}

$fp = fopen($tmpZip, 'rb');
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
@unlink($tmpZip);
exit;
