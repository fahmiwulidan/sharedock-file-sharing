<?php
/**
 * ShareDock Mode B Upload & Share Management Endpoint (POST)
 *
 * - Default POST (multipart/form-data): stores uploaded files in /uploads/{code}/,
 *   writes metadata to /data/shares.json (flock-protected), and returns share URL.
 * - POST action=delete: revokes an existing share using CSRF + deleteToken.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$lang = sd_resolve_lang();
$t = sd_load_translations($lang);

// Handle empty $_FILES caused by exceeding PHP post_max_size (common on iOS Safari / large batches)
$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
$postMaxBytes = sd_parse_ini_bytes((string) ini_get('post_max_size'));
if ($contentLength > 0 && empty($_POST) && empty($_FILES)) {
    $limitLabel = $postMaxBytes > 0 ? sd_format_bytes($postMaxBytes) : (string) ini_get('post_max_size');
    sd_json_response([
        'ok' => false,
        'error' => str_replace('{limit}', $limitLabel, $t['err_post_max_size']),
    ], 413);
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$jsonBody = str_contains($contentType, 'application/json') ? sd_read_json_body() : [];

if (!sd_verify_csrf($jsonBody)) {
    sd_json_response(['ok' => false, 'error' => $t['err_csrf']], 403);
}

$input = array_merge($jsonBody, $_POST);
$action = trim((string) ($input['action'] ?? 'upload'));
$sharesFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'shares.json';

// Optional revocation action (POST + CSRF + deleteToken)
if ($action === 'delete') {
    $code = trim((string) ($input['code'] ?? ''));
    $deleteToken = trim((string) ($input['deleteToken'] ?? ''));

    if (!sd_validate_token_id($code, 4, 32) || $deleteToken === '') {
        sd_json_response(['ok' => false, 'error' => 'Invalid share delete request'], 400);
    }

    $deleted = (bool) sd_json_update($sharesFile, static function (array &$data) use ($code, $deleteToken): bool {
        if (!isset($data['shares'][$code])) {
            return false;
        }
        $expectedHash = (string) ($data['shares'][$code]['deleteTokenHash'] ?? '');
        if ($expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $deleteToken))) {
            return false;
        }
        unset($data['shares'][$code]);
        return true;
    }, ['shares' => []]);

    if (!$deleted) {
        sd_json_response(['ok' => false, 'error' => 'Share not found or unauthorized'], 404);
    }

    $dir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $code;
    if (is_dir($dir)) {
        sd_rrmdir($dir);
    }

    sd_json_response(['ok' => true, 'deleted' => true]);
}

// Validate file upload presence
if (empty($_FILES['files']) || !isset($_FILES['files']['name'])) {
    sd_json_response(['ok' => false, 'error' => $t['err_no_files']], 400);
}

// Rate limit: max 20 shares per hour per IP
if (!sd_check_and_increment_share_rate_limit(sd_client_ip())) {
    sd_json_response(['ok' => false, 'error' => $t['err_rate_limit']], 429);
}

// Normalize single vs multiple file upload arrays
$rawFiles = $_FILES['files'];
$names = is_array($rawFiles['name']) ? $rawFiles['name'] : [$rawFiles['name']];
$tmpNames = is_array($rawFiles['tmp_name']) ? $rawFiles['tmp_name'] : [$rawFiles['tmp_name']];
$errors = is_array($rawFiles['error']) ? $rawFiles['error'] : [$rawFiles['error']];
$sizes = is_array($rawFiles['size']) ? $rawFiles['size'] : [$rawFiles['size']];
$types = is_array($rawFiles['type']) ? $rawFiles['type'] : [$rawFiles['type']];

$uploadMaxBytes = sd_parse_ini_bytes((string) ini_get('upload_max_filesize'));
$validatedFiles = [];

foreach ($names as $idx => $rawName) {
    $errCode = (int) ($errors[$idx] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode === UPLOAD_ERR_NO_FILE) {
        continue;
    }

    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
        $limitLabel = $uploadMaxBytes > 0 ? sd_format_bytes($uploadMaxBytes) : (string) ini_get('upload_max_filesize');
        sd_json_response([
            'ok' => false,
            'error' => str_replace('{limit}', $limitLabel, $t['err_file_too_large_server']),
        ], 413);
    }

    if ($errCode !== UPLOAD_ERR_OK) {
        sd_json_response(['ok' => false, 'error' => $t['err_upload_failed'] . ' (#' . $errCode . ')'], 400);
    }

    $tmpPath = (string) ($tmpNames[$idx] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        sd_json_response(['ok' => false, 'error' => $t['err_upload_failed']], 400);
    }

    $fileSize = (int) ($sizes[$idx] ?? 0);
    if ($fileSize > SHAREDOCK_MAX_FILE_SIZE) {
        sd_json_response([
            'ok' => false,
            'error' => str_replace('{limit}', sd_format_bytes(SHAREDOCK_MAX_FILE_SIZE), $t['err_file_too_large_app']),
        ], 413);
    }

    $originalName = (string) $rawName;
    if (sd_is_blocked_filename($originalName)) {
        sd_json_response([
            'ok' => false,
            'error' => str_replace('{file}', sd_sanitize_filename($originalName), $t['err_blocked_extension']),
        ], 400);
    }

    $safeName = sd_sanitize_filename($originalName);
    $validatedFiles[] = [
        'tmp' => $tmpPath,
        'name' => $safeName,
        'size' => $fileSize,
        'mime' => (string) ($types[$idx] ?? 'application/octet-stream'),
    ];
}

if ($validatedFiles === []) {
    sd_json_response(['ok' => false, 'error' => $t['err_no_files']], 400);
}

sd_ensure_directories();

// Generate unique share code
$existingShares = sd_json_read($sharesFile, ['shares' => []])['shares'] ?? [];
$shareCode = sd_generate_code(8);
$attempts = 0;
while (isset($existingShares[$shareCode]) && $attempts < 10) {
    $shareCode = sd_generate_code(8);
    $attempts++;
}

$targetDir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $shareCode;
if (!@mkdir($targetDir, 0755, true)) {
    sd_json_response(['ok' => false, 'error' => $t['err_upload_failed']], 500);
}

$storedFiles = [];
$totalSize = 0;

foreach ($validatedFiles as $idx => $file) {
    $storedName = sprintf('%d_%s_%s', $idx, bin2hex(random_bytes(4)), $file['name']);
    $destPath = $targetDir . DIRECTORY_SEPARATOR . $storedName;

    if (!@move_uploaded_file($file['tmp'], $destPath)) {
        sd_rrmdir($targetDir);
        sd_json_response(['ok' => false, 'error' => $t['err_upload_failed']], 500);
    }

    $actualSize = (int) (@filesize($destPath) ?: $file['size']);
    $totalSize += $actualSize;

    $storedFiles[] = [
        'id' => 'f' . $idx,
        'name' => $file['name'],
        'storedName' => $storedName,
        'size' => $actualSize,
        'mime' => $file['mime'] !== '' ? $file['mime'] : 'application/octet-stream',
    ];
}

$now = time();
$expiresAt = $now + (SHAREDOCK_SHARE_EXPIRY_HOURS * 3600);
$deleteToken = bin2hex(random_bytes(16));

$shareRecord = [
    'code' => $shareCode,
    'files' => $storedFiles,
    'totalSize' => $totalSize,
    'createdAt' => $now,
    'expiresAt' => $expiresAt,
    'deleteTokenHash' => hash('sha256', $deleteToken),
];

sd_json_update($sharesFile, static function (array &$data) use ($shareCode, $shareRecord): void {
    if (!isset($data['shares']) || !is_array($data['shares'])) {
        $data['shares'] = [];
    }
    $data['shares'][$shareCode] = $shareRecord;
}, ['shares' => []]);

sd_maybe_passive_cleanup();

$shareUrl = sd_base_url() . '/view.php?c=' . rawurlencode($shareCode);

sd_json_response([
    'ok' => true,
    'code' => $shareCode,
    'url' => $shareUrl,
    'shareUrl' => $shareUrl,
    'deleteToken' => $deleteToken,
    'createdAt' => $now,
    'expiresAt' => $expiresAt,
    'expiresInHours' => SHAREDOCK_SHARE_EXPIRY_HOURS,
    'totalSize' => $totalSize,
    'files' => array_map(static fn(array $f): array => [
        'id' => $f['id'],
        'name' => $f['name'],
        'size' => $f['size'],
        'mime' => $f['mime'],
    ], $storedFiles),
]);
