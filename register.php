<?php
/**
 * ShareDock Peer Registration & Heartbeat (POST)
 *
 * Registers/updates the current device in data/peers.json using flock(),
 * prunes peers unseen for >30s, and handles graceful leave beacons.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

// Support both application/json and multipart/form-urlencoded (e.g. sendBeacon)
$jsonBody = [];
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/json') || str_contains($contentType, 'text/plain')) {
    $jsonBody = sd_read_json_body();
}

if (!sd_verify_csrf($jsonBody)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
}

$input = array_merge($jsonBody, $_POST);
$peerId = trim((string) ($input['peerId'] ?? ''));
if (!sd_validate_peer_id($peerId)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid peerId'], 400);
}

$action = trim((string) ($input['action'] ?? 'heartbeat'));
$now = time();
$peersFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json';

if ($action === 'rename') {
    $newName = sd_sanitize_device_name((string) ($input['name'] ?? 'Device'));
    sd_json_update($peersFile, static function (array &$data) use ($peerId, $newName): void {
        if (isset($data['peers'][$peerId])) {
            $data['peers'][$peerId]['name'] = $newName;
        }
    }, ['peers' => []]);
    sd_json_response(['ok' => true, 'name' => $newName]);
}

if ($action === 'leave') {
    sd_json_update($peersFile, static function (array &$data) use ($peerId, $now): void {
        $peers = $data['peers'] ?? [];
        if (is_array($peers)) {
            unset($peers[$peerId]);
            foreach ($peers as $id => $p) {
                if (($now - (int) ($p['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
                    unset($peers[$id]);
                }
            }
            $data['peers'] = $peers;
        }
    }, ['peers' => []]);

    // Clear active transfer slots associated with the leaving peer
    $signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';
    sd_json_update($signalsFile, static function (array &$data) use ($peerId): void {
        unset($data['queues'][$peerId]);
        if (isset($data['activeTransfers']) && is_array($data['activeTransfers'])) {
            foreach ($data['activeTransfers'] as $txId => $tx) {
                if (($tx['from'] ?? '') === $peerId || ($tx['to'] ?? '') === $peerId) {
                    unset($data['activeTransfers'][$txId]);
                }
            }
        }
    }, ['queues' => [], 'activeTransfers' => []]);

    sd_json_response(['ok' => true, 'left' => true]);
}

$name = sd_sanitize_device_name((string) ($input['name'] ?? 'Device'));
$rawType = strtolower(trim((string) ($input['deviceType'] ?? 'desktop')));
$deviceType = in_array($rawType, ['phone', 'tablet', 'laptop', 'desktop'], true) ? $rawType : 'desktop';
$ipHash = substr(hash('sha256', sd_client_ip()), 0, 12);

$result = sd_json_update($peersFile, static function (array &$data) use ($peerId, $name, $deviceType, $ipHash, $now): array {
    $peers = $data['peers'] ?? [];
    if (!is_array($peers)) {
        $peers = [];
    }

    // Auto-prune stale peers unseen for >30s
    foreach ($peers as $id => $peer) {
        if (($now - (int) ($peer['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
            unset($peers[$id]);
        }
    }

    $joinedAt = isset($peers[$peerId]['joinedAt']) ? (int) $peers[$peerId]['joinedAt'] : $now;
    $peers[$peerId] = [
        'id' => $peerId,
        'name' => $name,
        'deviceType' => $deviceType,
        'ipHash' => $ipHash,
        'joinedAt' => $joinedAt,
        'lastSeen' => $now,
    ];

    $data['peers'] = $peers;

    $others = [];
    foreach ($peers as $id => $peer) {
        if ($id === $peerId) {
            continue;
        }
        $others[] = [
            'id' => (string) $peer['id'],
            'name' => (string) $peer['name'],
            'deviceType' => (string) $peer['deviceType'],
            'sameNetwork' => ($peer['ipHash'] ?? '') === $ipHash,
            'joinedAt' => (int) ($peer['joinedAt'] ?? $now),
        ];
    }

    usort($others, static fn(array $a, array $b): int => $a['joinedAt'] <=> $b['joinedAt'] ?: strcmp($a['id'], $b['id']));

    return [
        'self' => [
            'id' => $peerId,
            'name' => $name,
            'deviceType' => $deviceType,
        ],
        'peers' => $others,
    ];
}, ['peers' => []]);

sd_maybe_passive_cleanup();

sd_json_response([
    'ok' => true,
    'peer' => $result['self'],
    'peers' => $result['peers'],
    'serverTime' => $now,
]);
