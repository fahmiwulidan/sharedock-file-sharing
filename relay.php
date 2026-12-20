<?php
/**
 * ShareDock Mode A Server Relay Fallback (GET / POST)
 *
 * Activated automatically by the sender if WebRTC ICE fails after 8 seconds.
 * - POST action=init:     Create relay session & validate 100MB cap + safe filenames
 * - POST action=chunk:    Upload a file chunk to relay/{session}/
 * - POST action=finalize: Assemble chunks, mark ready, notify receiver via signals.json
 * - POST action=ack:      Delete relay session immediately after receiver downloads
 * - POST action=cancel:   Delete relay session on cancel/error
 * - GET  ?session=...&action=manifest: Fetch file list
 * - GET  ?session=...&file=N: Stream file attachment & auto-delete once all downloaded
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

$relayFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'relay.json';
$signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    sd_init_session(true);

    $session = trim((string) ($_GET['session'] ?? ''));
    if (!sd_validate_token_id($session, 8, 48)) {
        http_response_code(400);
        exit('Invalid relay session.');
    }

    $data = sd_json_read($relayFile, ['sessions' => []]);
    $sess = $data['sessions'][$session] ?? null;
    if (!is_array($sess) || time() >= (int) ($sess['expiresAt'] ?? 0)) {
        http_response_code(404);
        exit('Relay session expired or not found.');
    }

    $action = trim((string) ($_GET['action'] ?? 'download'));
    if ($action === 'manifest') {
        sd_json_response([
            'ok' => true,
            'session' => $session,
            'transferId' => $sess['transferId'] ?? '',
            'ready' => (bool) ($sess['ready'] ?? false),
            'files' => $sess['files'] ?? [],
            'expiresAt' => (int) ($sess['expiresAt'] ?? 0),
        ]);
    }

    if (!($sess['ready'] ?? false)) {
        http_response_code(409);
        exit('Relay transfer is still uploading.');
    }

    $fileIndex = isset($_GET['file']) ? (int) $_GET['file'] : 0;
    $files = is_array($sess['files'] ?? null) ? $sess['files'] : [];
    if (!isset($files[$fileIndex])) {
        http_response_code(404);
        exit('File not found in relay session.');
    }

    $fileMeta = $files[$fileIndex];
    $sessionDir = SHAREDOCK_RELAY_DIR . DIRECTORY_SEPARATOR . $session;
    $filePath = $sessionDir . DIRECTORY_SEPARATOR . (string) $fileMeta['storedName'];

    if (!is_file($filePath) || !sd_is_path_within($filePath, SHAREDOCK_RELAY_DIR)) {
        http_response_code(404);
        exit('Relayed file missing.');
    }

    $safeName = sd_sanitize_filename((string) ($fileMeta['name'] ?? 'file.bin'));
    $size = filesize($filePath);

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

    if (!connection_aborted()) {
        $shouldCleanup = (bool) sd_json_update($relayFile, static function (array &$data) use ($session, $fileIndex): bool {
            if (!isset($data['sessions'][$session]['files'][$fileIndex])) {
                return false;
            }
            $data['sessions'][$session]['files'][$fileIndex]['downloaded'] = true;
            foreach ($data['sessions'][$session]['files'] as $f) {
                if (empty($f['downloaded'])) {
                    return false;
                }
            }
            unset($data['sessions'][$session]);
            return true;
        }, ['sessions' => []]);

        if ($shouldCleanup) {
            sd_rrmdir($sessionDir);
        }
    }
    exit;
}

if ($method !== 'POST') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$jsonBody = str_contains($contentType, 'application/json') ? sd_read_json_body() : [];
if (!sd_verify_csrf($jsonBody)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
}

$input = array_merge($jsonBody, $_POST);
$action = trim((string) ($input['action'] ?? ''));
$session = trim((string) ($input['session'] ?? ''));

if (!sd_validate_token_id($session, 8, 48)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid relay session ID'], 400);
}

$sessionDir = SHAREDOCK_RELAY_DIR . DIRECTORY_SEPARATOR . $session;

if ($action === 'init') {
    $from = trim((string) ($input['from'] ?? ''));
    $to = trim((string) ($input['to'] ?? ''));
    $transferId = trim((string) ($input['transferId'] ?? ''));
    $files = is_array($input['files'] ?? null) ? $input['files'] : [];

    if (!sd_validate_peer_id($from) || !sd_validate_peer_id($to) || !sd_validate_token_id($transferId, 6, 48) || $files === []) {
        sd_json_response(['ok' => false, 'error' => 'Invalid relay init parameters'], 400);
    }

    $totalSize = 0;
    $normalizedFiles = [];
    foreach ($files as $idx => $f) {
        $rawName = (string) ($f['name'] ?? 'file');
        if (sd_is_blocked_filename($rawName)) {
            sd_json_response(['ok' => false, 'error' => 'Blocked executable file type: ' . sd_sanitize_filename($rawName)], 400);
        }
        $size = max(0, (int) ($f['size'] ?? 0));
        $totalChunks = max(1, (int) ($f['totalChunks'] ?? 1));
        $totalSize += $size;
        if ($totalSize > SHAREDOCK_MAX_RELAY_SESSION_SIZE) {
            sd_json_response(['ok' => false, 'error' => 'Relay session exceeds 100 MB limit'], 413);
        }
        $normalizedFiles[] = [
            'index' => (int) $idx,
            'name' => sd_sanitize_filename($rawName),
            'storedName' => 'file_' . (int) $idx . '.bin',
            'size' => $size,
            'type' => (string) ($f['type'] ?? 'application/octet-stream'),
            'totalChunks' => $totalChunks,
            'downloaded' => false,
        ];
    }

    sd_ensure_directories();
    if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0755, true)) {
        sd_json_response(['ok' => false, 'error' => 'Unable to create relay directory'], 500);
    }

    $now = time();
    sd_json_update($relayFile, static function (array &$data) use ($session, $transferId, $from, $to, $normalizedFiles, $totalSize, $now): void {
        if (!isset($data['sessions']) || !is_array($data['sessions'])) {
            $data['sessions'] = [];
        }
        $data['sessions'][$session] = [
            'session' => $session,
            'transferId' => $transferId,
            'from' => $from,
            'to' => $to,
            'files' => $normalizedFiles,
            'totalSize' => $totalSize,
            'uploadedBytes' => 0,
            'ready' => false,
            'createdAt' => $now,
            'expiresAt' => $now + SHAREDOCK_RELAY_EXPIRY_SECONDS,
        ];
    }, ['sessions' => []]);

    sd_json_response(['ok' => true, 'session' => $session, 'expiresAt' => $now + SHAREDOCK_RELAY_EXPIRY_SECONDS]);
}

if ($action === 'chunk') {
    $fileIndex = (int) ($input['fileIndex'] ?? -1);
    $chunkIndex = (int) ($input['chunkIndex'] ?? -1);

    if ($fileIndex < 0 || $chunkIndex < 0) {
        sd_json_response(['ok' => false, 'error' => 'Invalid chunk coordinates'], 400);
    }

    if (empty($_FILES['chunk']) || !isset($_FILES['chunk']['tmp_name'])) {
        sd_json_response(['ok' => false, 'error' => 'Missing chunk payload'], 400);
    }

    $err = (int) ($_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        sd_json_response(['ok' => false, 'error' => 'Chunk upload error code: ' . $err], 400);
    }

    $chunkSize = (int) ($_FILES['chunk']['size'] ?? 0);
    if ($chunkSize > SHAREDOCK_MAX_RELAY_CHUNK_SIZE) {
        sd_json_response(['ok' => false, 'error' => 'Chunk exceeds max chunk limit'], 413);
    }

    $check = sd_json_update($relayFile, static function (array &$data) use ($session, $fileIndex, $chunkSize): array {
        if (!isset($data['sessions'][$session])) {
            return ['ok' => false, 'code' => 404, 'error' => 'Relay session not found'];
        }
        $sess = &$data['sessions'][$session];
        if (time() >= (int) ($sess['expiresAt'] ?? 0)) {
            return ['ok' => false, 'code' => 410, 'error' => 'Relay session expired'];
        }
        if (!isset($sess['files'][$fileIndex])) {
            return ['ok' => false, 'code' => 400, 'error' => 'Invalid file index'];
        }
        $newTotal = (int) ($sess['uploadedBytes'] ?? 0) + $chunkSize;
        if ($newTotal > SHAREDOCK_MAX_RELAY_SESSION_SIZE) {
            return ['ok' => false, 'code' => 413, 'error' => 'Relay session exceeds 100 MB limit'];
        }
        $sess['uploadedBytes'] = $newTotal;
        return ['ok' => true];
    }, ['sessions' => []]);

    if (!$check['ok']) {
        sd_json_response(['ok' => false, 'error' => $check['error']], (int) $check['code']);
    }

    if (!is_dir($sessionDir)) {
        sd_json_response(['ok' => false, 'error' => 'Relay directory missing'], 404);
    }

    $partPath = $sessionDir . DIRECTORY_SEPARATOR . sprintf('f%d.part.%06d', $fileIndex, $chunkIndex);
    if (!@move_uploaded_file($_FILES['chunk']['tmp_name'], $partPath)) {
        sd_json_response(['ok' => false, 'error' => 'Failed to store relay chunk'], 500);
    }

    sd_json_response(['ok' => true, 'fileIndex' => $fileIndex, 'chunkIndex' => $chunkIndex]);
}

if ($action === 'finalize') {
    $data = sd_json_read($relayFile, ['sessions' => []]);
    $sess = $data['sessions'][$session] ?? null;
    if (!is_array($sess)) {
        sd_json_response(['ok' => false, 'error' => 'Relay session not found'], 404);
    }

    if (!is_dir($sessionDir)) {
        sd_json_response(['ok' => false, 'error' => 'Relay directory missing'], 404);
    }

    // Assemble each file's parts sequentially into file_{index}.bin and delete parts
    foreach ($sess['files'] as $idx => $fileMeta) {
        $totalChunks = max(1, (int) ($fileMeta['totalChunks'] ?? 1));
        $finalPath = $sessionDir . DIRECTORY_SEPARATOR . (string) $fileMeta['storedName'];
        $out = @fopen($finalPath, 'wb');
        if ($out === false) {
            sd_json_response(['ok' => false, 'error' => 'Failed to assemble relay file'], 500);
        }

        for ($c = 0; $c < $totalChunks; $c++) {
            $partPath = $sessionDir . DIRECTORY_SEPARATOR . sprintf('f%d.part.%06d', (int) $idx, $c);
            if (!is_file($partPath)) {
                fclose($out);
                sd_json_response(['ok' => false, 'error' => 'Missing chunk ' . $c . ' for file ' . $idx], 400);
            }
            $in = fopen($partPath, 'rb');
            if ($in !== false) {
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
            @unlink($partPath);
        }
        fclose($out);
    }

    sd_json_update($relayFile, static function (array &$d) use ($session): void {
        if (isset($d['sessions'][$session])) {
            $d['sessions'][$session]['ready'] = true;
        }
    }, ['sessions' => []]);

    // Notify the receiver via signaling queue that relay download is ready
    $from = (string) ($sess['from'] ?? '');
    $to = (string) ($sess['to'] ?? '');
    $transferId = (string) ($sess['transferId'] ?? '');
    $peersData = sd_json_read(SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json', ['peers' => []]);
    $fromPeer = $peersData['peers'][$from] ?? [];

    sd_json_update($signalsFile, static function (array &$d) use ($session, $sess, $from, $to, $transferId, $fromPeer): void {
        if (!isset($d['queues'][$to]) || !is_array($d['queues'][$to])) {
            $d['queues'][$to] = [];
        }
        $d['queues'][$to][] = [
            'id' => bin2hex(random_bytes(8)),
            'from' => $from,
            'fromName' => (string) ($fromPeer['name'] ?? 'Device'),
            'fromType' => (string) ($fromPeer['deviceType'] ?? 'desktop'),
            'to' => $to,
            'type' => 'relay-ready',
            'transferId' => $transferId,
            'payload' => [
                'session' => $session,
                'files' => array_map(static fn(array $f): array => [
                    'index' => $f['index'],
                    'name' => $f['name'],
                    'size' => $f['size'],
                    'type' => $f['type'],
                ], $sess['files']),
            ],
            'ts' => time(),
        ];
    }, ['queues' => [], 'activeTransfers' => []]);

    sd_json_response(['ok' => true, 'ready' => true, 'session' => $session]);
}

if ($action === 'ack' || $action === 'cancel') {
    $transferId = '';
    sd_json_update($relayFile, static function (array &$d) use ($session, &$transferId): void {
        if (isset($d['sessions'][$session])) {
            $transferId = (string) ($d['sessions'][$session]['transferId'] ?? '');
            unset($d['sessions'][$session]);
        }
    }, ['sessions' => []]);

    if ($transferId !== '') {
        sd_json_update($signalsFile, static function (array &$d) use ($transferId): void {
            unset($d['activeTransfers'][$transferId]);
        }, ['queues' => [], 'activeTransfers' => []]);
    }

    if (is_dir($sessionDir)) {
        sd_rrmdir($sessionDir);
    }

    sd_json_response(['ok' => true, 'deleted' => true]);
}

sd_json_response(['ok' => false, 'error' => 'Unknown relay action'], 400);
