<?php
/**
 * ShareDock Optional SSE Endpoint (GET)
 *
 * Server-Sent Events stream for peer updates and signaling.
 * Clients fall back automatically to poll.php if the host buffers or drops SSE.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

sd_init_session(true);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    exit;
}

$peerId = trim((string) ($_GET['peerId'] ?? ''));
if (!sd_validate_peer_id($peerId)) {
    http_response_code(400);
    exit;
}

@set_time_limit(SHAREDOCK_SSE_TIMEOUT_SECONDS + 15);
@ignore_user_abort(false);

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // Disable Nginx buffering when supported

while (ob_get_level() > 0) {
    @ob_end_flush();
}
@ob_implicit_flush(true);

function sd_sse_emit(string $event, array $data): void
{
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    @flush();
}

$peersFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'peers.json';
$signalsFile = SHAREDOCK_DATA_DIR . DIRECTORY_SEPARATOR . 'signals.json';
$lastHash = '';
$lastPing = time();
$lastTouch = 0;
$deadline = microtime(true) + SHAREDOCK_SSE_TIMEOUT_SECONDS;

while (microtime(true) < $deadline) {
    if (connection_aborted()) {
        exit;
    }

    $now = time();
    $shouldTouch = ($now - $lastTouch) >= 8;
    if ($shouldTouch) {
        $lastTouch = $now;
        $peersData = sd_json_update($peersFile, static function (array &$data) use ($peerId, $now): array {
            $peers = is_array($data['peers'] ?? null) ? $data['peers'] : [];
            if (isset($peers[$peerId])) {
                $peers[$peerId]['lastSeen'] = $now;
            }
            foreach ($peers as $id => $peer) {
                if (($now - (int) ($peer['lastSeen'] ?? 0)) > SHAREDOCK_PEER_TIMEOUT_SECONDS) {
                    unset($peers[$id]);
                }
            }
            $data['peers'] = $peers;
            return $peers;
        }, ['peers' => []]);
    } else {
        $peersData = sd_json_read($peersFile, ['peers' => []])['peers'] ?? [];
    }

    $selfIpHash = (string) ($peersData[$peerId]['ipHash'] ?? '');
    $others = [];
    foreach ($peersData as $id => $peer) {
        if ($id === $peerId) {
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

    $events = [];
    $peek = sd_json_read($signalsFile, ['queues' => []]);
    if (!empty($peek['queues'][$peerId])) {
        $events = (array) sd_json_update($signalsFile, static function (array &$data) use ($peerId, $now): array {
            $list = $data['queues'][$peerId] ?? [];
            unset($data['queues'][$peerId]);
            if (!is_array($list)) {
                return [];
            }
            return array_values(array_filter(
                $list,
                static fn($ev): bool => is_array($ev) && ($now - (int) ($ev['ts'] ?? 0)) <= 120
            ));
        }, ['queues' => [], 'activeTransfers' => []]);
    }

    if ($hash !== $lastHash || $events !== []) {
        $lastHash = $hash;
        sd_sse_emit('update', [
            'ok' => true,
            'peers' => $others,
            'peersHash' => $hash,
            'events' => $events,
            'serverTime' => $now,
        ]);
    } elseif (($now - $lastPing) >= 10) {
        $lastPing = $now;
        sd_sse_emit('ping', ['ts' => $now]);
    }

    usleep(350000);
}

sd_sse_emit('reconnect', ['ts' => time()]);
