<?php
/**
 * Share revocation endpoint (POST JSON).
 *
 * A per-share delete token is required; CSRF is verified when supplied.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$data = sd_read_json_body();
$code = trim((string) ($data['code'] ?? ''));
$deleteToken = trim((string) ($data['deleteToken'] ?? ''));

if (!sd_validate_token_id($code, 4, 32) || $deleteToken === '') {
    sd_json_response(['ok' => false, 'error' => 'Invalid share delete request'], 400);
}

$hasCsrf = isset($_SERVER['HTTP_X_CSRF_TOKEN']) || isset($data['csrf_token']);
if ($hasCsrf && !sd_verify_csrf($data)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
}

$sharesFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'shares.json';
$deleted = (bool) sd_json_update(
    $sharesFile,
    static function (array &$store) use ($code, $deleteToken): bool {
        $shares = is_array($store['shares'] ?? null) ? $store['shares'] : [];
        $share = $shares[$code] ?? null;
        if (!is_array($share)) {
            return false;
        }

        $expectedHash = (string) ($share['deleteTokenHash'] ?? '');
        if ($expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $deleteToken))) {
            return false;
        }

        unset($shares[$code]);
        $store['shares'] = $shares;
        return true;
    },
    ['shares' => []]
);

if (!$deleted) {
    sd_json_response(['ok' => false, 'error' => 'Share not found or unauthorized'], 404);
}

$uploadDir = SHAREDOCK_UPLOADS_DIR . DIRECTORY_SEPARATOR . $code;
if (is_dir($uploadDir)) {
    sd_rrmdir($uploadDir);
}

sd_json_response(['ok' => true]);
