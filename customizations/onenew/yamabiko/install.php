<?php

declare(strict_types=1);

function applyOnenewYamabikoWs(string $root): void
{
    $registry = $root . '/app/Services/NodeRegistry.php';
    replaceOnce(
        $registry,
        '    private static array $machineConnections = [];',
        "    private static array \$machineConnections = [];\n\n    /** @var array<int, TcpConnection> ymbk serverId => connection */\n    private static array \$yamabikoConnections = [];"
    );
    replaceOnce(
        $registry,
        "    public static function machineCount(): int\n    {\n        return count(self::\$machineConnections);\n    }\n}",
        <<<'PHP'
    public static function machineCount(): int
    {
        return count(self::$machineConnections);
    }

    public static function addYamabikoServer(int $serverId, TcpConnection $conn): void
    {
        if (isset(self::$yamabikoConnections[$serverId]) && self::$yamabikoConnections[$serverId] !== $conn) {
            self::$yamabikoConnections[$serverId]->close();
        }
        self::$yamabikoConnections[$serverId] = $conn;
    }

    public static function removeYamabikoServer(int $serverId, ?TcpConnection $conn = null): void
    {
        if ($conn !== null && isset(self::$yamabikoConnections[$serverId]) && self::$yamabikoConnections[$serverId] !== $conn) {
            return;
        }
        unset(self::$yamabikoConnections[$serverId]);
    }

    public static function getYamabikoServer(int $serverId): ?TcpConnection
    {
        return self::$yamabikoConnections[$serverId] ?? null;
    }

    public static function sendYamabikoServer(int $serverId, string $event, array $data): bool
    {
        $conn = self::getYamabikoServer($serverId);
        if (!$conn) {
            return false;
        }

        $payload = json_encode([
            'event' => $event,
            'data' => $data,
            'timestamp' => time(),
        ]);

        $conn->send($payload);
        return true;
    }

    /**
     * @return int[]
     */
    public static function getConnectedYamabikoServerIds(): array
    {
        return array_keys(self::$yamabikoConnections);
    }

    public static function yamabikoServerCount(): int
    {
        return count(self::$yamabikoConnections);
    }
}
PHP
    );

    $worker = $root . '/app/WebSocket/NodeWorker.php';
    replaceOnce(
        $worker,
        'use Illuminate\Support\Facades\Cache;',
        "use Illuminate\\Support\\Facades\\Cache;\nuse Illuminate\\Support\\Facades\\DB;"
    );
    replaceOnce(
        $worker,
        '        Timer::add(10, function () {',
        <<<'PHP'
        Timer::add(35, function () {
            foreach (NodeRegistry::getConnectedYamabikoServerIds() as $sid) {
                $conn = NodeRegistry::getYamabikoServer($sid);
                if ($conn) {
                    $conn->send(json_encode(['event' => 'ping']));
                }
            }
        });

        Timer::add(10, function () {
PHP
    );
    replaceOnce(
        $worker,
        'if (empty($conn->nodeId) && empty($conn->machineNodeIds)) {',
        'if (empty($conn->nodeId) && empty($conn->machineNodeIds) && empty($conn->ymbkServerId)) {'
    );
    replaceOnce(
        $worker,
        "        // 判断认证模式\n        if (!empty(\$params['machine_id'])) {",
        <<<'PHP'
        // 判断认证模式
        if (!empty($params['ymbk_server_id'])) {
            $bearerToken = '';
            if ($httpMessage instanceof \Workerman\Protocols\Http\Request) {
                $authHeader = (string) ($httpMessage->header('authorization') ?? '');
                if (preg_match('/^Bearer\s+(\S+)$/i', trim($authHeader), $m)) {
                    $bearerToken = $m[1];
                }
            } elseif (is_string($httpMessage)) {
                if (preg_match('/^Authorization:\s*Bearer\s+([^\r\n]+)/im', $httpMessage, $m)) {
                    $bearerToken = trim($m[1]);
                }
            }
            if ($bearerToken === '') {
                $bearerToken = (string) ($params['token'] ?? '');
            }
            $this->authenticateYamabikoServer($conn, (int) $params['ymbk_server_id'], $bearerToken);
            return;
        }
        if (!empty($params['machine_id'])) {
PHP
    );
    replaceOnce(
        $worker,
        "    /**\n     * 旧模式：单节点认证\n     */",
        <<<'PHP'
    /**
     * Yamabiko server push channel authentication
     */
    private function authenticateYamabikoServer(TcpConnection $conn, int $serverId, string $token): void
    {
        if ($serverId <= 0 || $token === '') {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid yamabiko credentials'],
            ]));
            return;
        }

        try {
            $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $serverId)->first();
        } catch (\Throwable $e) {
            Log::warning("[WS] Yamabiko auth DB error for server#{$serverId}: {$e->getMessage()}");
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'auth unavailable'],
            ]));
            return;
        }

        if (!$server || !((bool) $server->enabled) || !hash_equals((string) $server->sync_token, $token)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid yamabiko credentials'],
            ]));
            return;
        }

        $conn->ymbkServerId = $serverId;
        NodeRegistry::addYamabikoServer($serverId, $conn);
        Cache::put("ymbk_ws_alive:{$serverId}", time(), 180);

        $wantedRev = (int) Cache::get("onenew:ymbk:server_wanted_rev:{$serverId}", 0);

        Log::debug("[WS] Yamabiko server#{$serverId} connected", [
            'remote' => $conn->getRemoteIp(),
            'ymbk_servers' => NodeRegistry::yamabikoServerCount(),
        ]);

        $conn->send(json_encode([
            'event' => 'auth.success',
            'data' => [
                'ymbk_server_id' => $serverId,
                'wanted_rev' => $wantedRev,
            ],
        ]));
    }

    /**
     * 旧模式：单节点认证
     */
PHP
    );
    replaceOnce(
        $worker,
        "        \$event = \$msg['event'] ?? '';\n\n        // 机器连接：从消息中读取 node_id 来分派到具体节点",
        <<<'PHP'
        $event = $msg['event'] ?? '';

        // Yamabiko server push channel
        if (!empty($conn->ymbkServerId)) {
            $sid = (int) $conn->ymbkServerId;
            if ($event === 'pong') {
                Cache::put("ymbk_ws_alive:{$sid}", time(), 180);
                return;
            }
            if ($event === 'ymbk.synced') {
                $now = time();
                Cache::put("ymbk_ws_alive:{$sid}", $now, 180);
                $d = is_array($msg['data'] ?? null) ? $msg['data'] : [];
                $rev = max(0, (int) ($d['rev'] ?? 0));
                $ok = array_key_exists('ok', $d) ? (bool) $d['ok'] : true;
                $ms = max(0, min(600000, (int) ($d['ms'] ?? 0)));
                $scope = isset($d['scope']) ? substr((string) $d['scope'], 0, 32) : 'full';
                try {
                    DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->update(['last_sync_at' => $now]);
                } catch (\Throwable $e) {
                    Log::warning("[WS] Yamabiko last_sync_at update failed for server#{$sid}: {$e->getMessage()}");
                }
                $statusKey = "onenew:ymbk:server_sync_status:{$sid}";
                $prev = Cache::get($statusKey);
                $prevRev = is_array($prev) ? (int) ($prev['applied_rev'] ?? 0) : 0;
                Cache::put($statusKey, [
                    'applied_rev' => max($prevRev, $rev),
                    'ok' => $ok,
                    'ms' => $ms,
                    'at' => $now,
                    'scope' => $scope,
                ], 86400);
                Log::debug("[WS] Yamabiko server#{$sid} synced", [
                    'rev' => $rev,
                    'ok' => $ok,
                    'ms' => $ms,
                    'scope' => $scope,
                ]);
                return;
            }
            return;
        }

        // 机器连接：从消息中读取 node_id 来分派到具体节点
PHP
    );
    replaceOnce(
        $worker,
        "    public function onClose(TcpConnection \$conn): void\n    {\n        \$service = app(DeviceStateService::class);",
        <<<'PHP'
    public function onClose(TcpConnection $conn): void
    {
        // Yamabiko server push channel
        if (!empty($conn->ymbkServerId)) {
            $sid = (int) $conn->ymbkServerId;
            NodeRegistry::removeYamabikoServer($sid, $conn);
            if (NodeRegistry::getYamabikoServer($sid) === null) {
                Cache::forget("ymbk_ws_alive:{$sid}");
            }
            Log::debug("[WS] Yamabiko server#{$sid} disconnected", [
                'ymbk_servers' => NodeRegistry::yamabikoServerCount(),
            ]);
            return;
        }

        $service = app(DeviceStateService::class);
PHP
    );
    replaceOnce(
        $worker,
        "            \$event = \$payload['event'] ?? '';\n            \$data = \$payload['data'] ?? [];\n\n            // Machine-level events (e.g., sync.nodes)",
        <<<'PHP'
            $event = $payload['event'] ?? '';
            $data = $payload['data'] ?? [];

            // Yamabiko server push events (e.g., ymbk.sync, ymbk.peers)
            $ymbkServerId = $payload['ymbk_server_id'] ?? null;
            if ($ymbkServerId && $event) {
                $sent = NodeRegistry::sendYamabikoServer((int) $ymbkServerId, $event, $data);
                if ($sent) {
                    Log::debug("[WS] Pushed {$event} to ymbk server#{$ymbkServerId}");
                }
                return;
            }

            // Machine-level events (e.g., sync.nodes)
PHP
    );

    $routeObserver = $root . '/app/Observers/ServerRouteObserver.php';
    replaceOnce(
        $routeObserver,
        "        foreach (\$servers as \$server) {\n            NodeSyncService::notifyConfigUpdated(\$server->id);\n        }",
        "        foreach (\$servers as \$server) {\n            NodeSyncService::notifyConfigUpdated(\$server->id);\n        }\n        \\App\\Onenew\\Yamabiko\\YamabikoService::notifyRouteUpdated(\$routeId);"
    );
}
