<?php
/**
 * ShareDock Long-Polling Endpoint (GET)
 *
 * Waits up to SHAREDOCK_POLL_TIMEOUT_SECONDS (25s) for peer presence changes
 * or queued WebRTC/transfer/relay events addressed to the polling peer.
 * Default real-time transport for maximum shared-hosting compatibility.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

// Ensure session lock is released immediately so register/signal POSTs never block
sd_init_session(true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sd_json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$peerId = trim((string) ($_GET['peerId'] ?? ''));
if (!sd_validate_peer_id($peerId)) {
    sd_json_response(['ok' => false, 'error' => 'Invalid peerId'], 400);
}

$clientHash = trim((string) ($_GET['hash'] ?? ''));
$isInit = ((string) ($_GET['init'] ?? '0')) === '1';

@set_time_limit(SHAREDOCK_POLL_TIMEOUT_SECONDS + 15);
@ignore_user_abort(false);

$peersFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json';
$signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';
$deadline = microtime(true) + SHAREDOCK_POLL_TIMEOUT_SECONDS;
$lastTouch = 0;

/**
 * Helper to fetch active peer list (excluding self) and refresh self's lastSeen periodically.
 */
$snapshotPeers = static function (bool $refreshSelf) use ($peersFile, $peerId): array {
    $now = time();
    if ($refreshSelf) {
        return sd_json_update($peersFile, static function (array &$data) use ($peerId, $now): array {
            $peers = $data['peers'] ?? [];
            if (!is_array($peers)) {
                $peers = [];
            }
            $selfIpHash = $peers[$peerId]['ipHash'] ?? '';
            if (isset($peers[$peerId])) {
                $peers[$peerId]['lastSeen'] = $now;
            }
            foreach ($peers as $id => $peer) {
                if (($now - (int) ($peer['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
                    unset($peers[$id]);
                }
            }
            $data['peers'] = $peers;

            return sd_build_other_peers_list($peers, $peerId, (string) $selfIpHash, $now);
        }, ['peers' => []]);
    }

    $data = sd_json_read($peersFile, ['peers' => []]);
    $peers = is_array($data['peers'] ?? null) ? $data['peers'] : [];
    $selfIpHash = (string) ($peers[$peerId]['ipHash'] ?? '');
    return sd_build_other_peers_list($peers, $peerId, $selfIpHash, $now);
};

function sd_build_other_peers_list(array $peers, string $selfId, string $selfIpHash, int $now): array
{
    $others = [];
    foreach ($peers as $id => $peer) {
        if ($id === $selfId) {
            continue;
        }
        if (($now - (int) ($peer['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
            continue;
        }
        $others[] = [
            'id' => (string) ($peer['id'] ?? $id),
            'name' => (string) ($peer['name'] ?? 'Device'),
            'deviceType' => (string) ($peer['deviceType'] ?? 'desktop'),
            'sameNetwork' => $selfIpHash !== '' && (($peer['ipHash'] ?? '') === $selfIpHash),
            'joinedAt' => (int) ($peer['joinedAt'] ?? $now),
        ];
    }
    usort($others, static fn(array $a, array $b): int => $a['joinedAt'] <=> $b['joinedAt'] ?: strcmp($a['id'], $b['id']));
    $hash = md5((string) json_encode($others));
    return ['peers' => $others, 'hash' => $hash];
}

/**
 * Atomically pop all queued events for $peerId.
 */
$popEvents = static function () use ($signalsFile, $peerId): array {
    $peek = sd_json_read($signalsFile, ['queues' => []]);
    if (empty($peek['queues'][$peerId])) {
        return [];
    }

    return (array) sd_json_update($signalsFile, static function (array &$data) use ($peerId): array {
        $now = time();
        $events = $data['queues'][$peerId] ?? [];
        unset($data['queues'][$peerId]);
        if (!is_array($events)) {
            return [];
        }
        // Filter out expired signals older than 120s
        return array_values(array_filter(
            $events,
            static fn($ev): bool => is_array($ev) && ($now - (int) ($ev['ts'] ?? 0)) <= 120
        ));
    }, ['queues' => [], 'activeTransfers' => []]);
};

$currentSnapshot = $snapshotPeers(true);
$lastTouch = time();
$events = $popEvents();

if ($isInit || $events !== [] || ($clientHash !== '' && $clientHash !== $currentSnapshot['hash'])) {
    sd_json_response([
        'ok' => true,
        'peers' => $currentSnapshot['peers'],
        'peersHash' => $currentSnapshot['hash'],
        'events' => $events,
        'timeout' => false,
        'serverTime' => time(),
    ]);
}

while (microtime(true) < $deadline) {
    if (connection_aborted()) {
        exit;
    }

    usleep(350000); // 350ms polling interval inside PHP process

    $now = time();
    $shouldRefresh = ($now - $lastTouch) >= 8;
    if ($shouldRefresh) {
        $lastTouch = $now;
    }

    $currentSnapshot = $snapshotPeers($shouldRefresh);
    $events = $popEvents();

    if ($events !== [] || ($clientHash !== '' && $clientHash !== $currentSnapshot['hash'])) {
        sd_json_response([
            'ok' => true,
            'peers' => $currentSnapshot['peers'],
            'peersHash' => $currentSnapshot['hash'],
            'events' => $events,
            'timeout' => false,
            'serverTime' => $now,
        ]);
    }
}

sd_json_response([
    'ok' => true,
    'peers' => $currentSnapshot['peers'],
    'peersHash' => $currentSnapshot['hash'],
    'events' => [],
    'timeout' => true,
    'serverTime' => time(),
]);
