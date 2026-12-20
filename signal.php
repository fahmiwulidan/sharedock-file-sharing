<?php
/**
 * ShareDock Signaling Endpoint (POST)
 *
 * Routes Mode A transfer negotiation and WebRTC signaling messages
 * (transfer-request, transfer-accept, transfer-decline, transfer-cancel,
 * webrtc-offer, webrtc-answer, webrtc-ice, relay-ready, transfer-complete)
 * through flock()-protected data/signals.json.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$body = sd_read_json_body();
if (!sd_verify_csrf($body)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
}

$from = trim((string) ($body['from'] ?? ''));
$to = trim((string) ($body['to'] ?? ''));
$type = trim((string) ($body['type'] ?? ''));
$transferId = trim((string) ($body['transferId'] ?? ''));
$payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];

$allowedTypes = [
    'transfer-request',
    'transfer-accept',
    'transfer-decline',
    'transfer-cancel',
    'transfer-complete',
    'webrtc-offer',
    'webrtc-answer',
    'webrtc-ice',
    'relay-ready',
];

if (!sd_validate_peer_id($from) || !sd_validate_peer_id($to) || !in_array($type, $allowedTypes, true)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid signaling parameters'], 400);
}

if ($transferId === '' || !sd_validate_token_id($transferId, 6, 48)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid transferId'], 400);
}

// Verify target peer is currently active
$peersData = sd_json_read(SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json', ['peers' => []]);
$peers = is_array($peersData['peers'] ?? null) ? $peersData['peers'] : [];
$now = time();

if (!isset($peers[$to]) || ($now - (int) ($peers[$to]['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
    sd_json_response(['ok' => false, 'error' => 'Target peer is offline'], 404);
}

$fromName = isset($peers[$from]['name']) ? (string) $peers[$from]['name'] : 'Device';
$fromType = isset($peers[$from]['deviceType']) ? (string) $peers[$from]['deviceType'] : 'desktop';

// Enforce blocked extensions on transfer-request file manifest
if ($type === 'transfer-request' && isset($payload['files']) && is_array($payload['files'])) {
    foreach ($payload['files'] as $fileMeta) {
        $fname = (string) ($fileMeta['name'] ?? '');
        if ($fname !== '' && sd_is_blocked_filename($fname)) {
            sd_json_response(['ok' => false, 'error' => 'Blocked executable file type: ' . sd_sanitize_filename($fname)], 400);
        }
    }
}

$signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';

$outcome = sd_json_update($signalsFile, static function (array &$data) use (
    $from,
    $fromName,
    $fromType,
    $to,
    $type,
    $transferId,
    $payload,
    $now
): array {
    if (!isset($data['queues']) || !is_array($data['queues'])) {
        $data['queues'] = [];
    }
    if (!isset($data['activeTransfers']) || !is_array($data['activeTransfers'])) {
        $data['activeTransfers'] = [];
    }

    // Prune stale active transfer locks (> 10 minutes)
    foreach ($data['activeTransfers'] as $tid => $tx) {
        if (($now - (int) ($tx['ts'] ?? 0)) > SHAREDOCK_RELAY_EXPIRY_SECONDS) {
            unset($data['activeTransfers'][$tid]);
        }
    }

    // Enforce max concurrent transfers per sender peer
    if ($type === 'transfer-request') {
        $senderCount = 0;
        foreach ($data['activeTransfers'] as $tx) {
            if (($tx['from'] ?? '') === $from) {
                $senderCount++;
            }
        }
        if ($senderCount >= SHAREDOCK_MAX_CONCURRENT_TRANSFERS) {
            return ['ok' => false, 'status' => 429, 'error' => 'Too many concurrent transfers'];
        }
        $data['activeTransfers'][$transferId] = [
            'from' => $from,
            'to' => $to,
            'ts' => $now,
        ];
    } elseif (in_array($type, ['transfer-decline', 'transfer-cancel', 'transfer-complete'], true)) {
        unset($data['activeTransfers'][$transferId]);
    }

    if (!isset($data['queues'][$to]) || !is_array($data['queues'][$to])) {
        $data['queues'][$to] = [];
    }

    // Cap per-peer queue to prevent unbounded memory growth
    if (count($data['queues'][$to]) > 200) {
        $data['queues'][$to] = array_slice($data['queues'][$to], -150);
    }

    $data['queues'][$to][] = [
        'id' => bin2hex(random_bytes(8)),
        'from' => $from,
        'fromName' => $fromName,
        'fromType' => $fromType,
        'to' => $to,
        'type' => $type,
        'transferId' => $transferId,
        'payload' => $payload,
        'ts' => $now,
    ];

    return ['ok' => true, 'status' => 200];
}, ['queues' => [], 'activeTransfers' => []]);

if (!$outcome['ok']) {
    sd_json_response(['ok' => false, 'error' => $outcome['error']], (int) $outcome['status']);
}

sd_json_response(['ok' => true]);
