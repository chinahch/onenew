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

    // Per-user node whitelist isolation (Caddy & Yamabiko)
    $serverService = $root . '/app/Services/ServerService.php';
    replaceOnce(
        $serverService,
        "    public static function getAvailableServers(User \$user): array\n    {\n        \$servers = Server::whereJsonContains('group_ids', (string) \$user->group_id)\n            ->where('show', true)",
        <<<'PHP'
    public static function getAvailableServers(User $user): array
    {
        $scope = class_exists(\App\Onenew\Yamabiko\UserNodeScope::class)
            ? \App\Onenew\Yamabiko\UserNodeScope::forUser((int) $user->id)
            : null;
        if ($scope !== null) {
            if (empty($scope['caddy_node_ids'])) {
                return [];
            }
            $baseQuery = Server::whereIn('id', $scope['caddy_node_ids']);
        } else {
            $baseQuery = Server::whereJsonContains('group_ids', (string) $user->group_id);
        }

        $servers = $baseQuery
            ->where('show', true)
PHP
    );
    replaceOnce(
        $serverService,
        "    public static function getAvailableUsers(Server \$node)\n    {\n        \$groupIds = \$node->group_ids ?? [];\n        if (empty(\$groupIds)) {\n            return collect();\n        }\n        \$users = User::toBase()\n            ->whereIn('group_id', \$groupIds)\n            ->whereRaw('u + d < transfer_enable')",
        <<<'PHP'
    public static function getAvailableUsers(Server $node)
    {
        $groupIds = $node->group_ids ?? [];
        $scopeDiff = class_exists(\App\Onenew\Yamabiko\UserNodeScope::class)
            ? \App\Onenew\Yamabiko\UserNodeScope::forCaddyNode((int) $node->id)
            : ['exclude' => [], 'include' => []];
        if (empty($groupIds) && empty($scopeDiff['include'])) {
            return collect();
        }
        $users = User::toBase()
            ->where(function ($query) use ($groupIds, $scopeDiff) {
                if (!empty($groupIds)) {
                    $query->where(function ($gq) use ($groupIds, $scopeDiff) {
                        $gq->whereIn('group_id', $groupIds);
                        if (!empty($scopeDiff['exclude'])) {
                            $gq->whereNotIn('id', $scopeDiff['exclude']);
                        }
                    });
                }
                if (!empty($scopeDiff['include'])) {
                    if (!empty($groupIds)) {
                        $query->orWhereIn('id', $scopeDiff['include']);
                    } else {
                        $query->whereIn('id', $scopeDiff['include']);
                    }
                }
            })
            ->whereRaw('u + d < transfer_enable')
PHP
    );

    $nodeSyncService = $root . '/app/Services/NodeSyncService.php';
    replaceOnce(
        $nodeSyncService,
        "    public static function notifyUserChanged(User \$user): void\n    {\n        if (!\$user->group_id)\n            return;\n\n        \$servers = Server::whereJsonContains('group_ids', (string) \$user->group_id)->get();",
        <<<'PHP'
    public static function notifyUserChanged(User $user): void
    {
        $scope = class_exists(\App\Onenew\Yamabiko\UserNodeScope::class)
            ? \App\Onenew\Yamabiko\UserNodeScope::forUser((int) $user->id)
            : null;
        if ($scope !== null) {
            if (empty($scope['caddy_node_ids'])) {
                return;
            }
            $servers = Server::whereIn('id', $scope['caddy_node_ids'])->get();
        } else {
            if (!$user->group_id)
                return;

            $servers = Server::whereJsonContains('group_ids', (string) $user->group_id)->get();
        }
PHP
    );
    replaceOnce(
        $nodeSyncService,
        "    /**\n     * Full sync: push config + users to a node\n     */",
        <<<'PHP'
    /**
     * Push delta add/remove when a user's per-node whitelist scope changes.
     *
     * @param array{enabled: bool, caddy_node_ids: int[], yamabiko_node_ids: int[]}|null $oldScope
     * @param array{enabled: bool, caddy_node_ids: int[], yamabiko_node_ids: int[]}|null $newScope
     * @return array{removed: int, added: int}
     */
    public static function notifyUserScopeChanged(User $user, ?array $oldScope, ?array $newScope): array
    {
        $groupServerIds = $user->group_id
            ? Server::whereJsonContains('group_ids', (string) $user->group_id)->pluck('id')->map(fn ($v) => (int) $v)->all()
            : [];
        $oldIds = $oldScope !== null ? $oldScope['caddy_node_ids'] : $groupServerIds;
        $newIds = $newScope !== null ? $newScope['caddy_node_ids'] : $groupServerIds;

        $removed = 0;
        foreach (array_diff($oldIds, $newIds) as $serverId) {
            if (!self::isNodeOnline($serverId)) {
                continue;
            }
            self::push($serverId, 'sync.user.delta', [
                'action' => 'remove',
                'users' => [['id' => $user->id]],
            ]);
            $removed++;
        }

        $added = 0;
        if ($user->isAvailable()) {
            foreach (array_diff($newIds, $oldIds) as $serverId) {
                if (!self::isNodeOnline($serverId)) {
                    continue;
                }
                self::push($serverId, 'sync.user.delta', [
                    'action' => 'add',
                    'users' => [
                        [
                            'id' => $user->id,
                            'uuid' => $user->uuid,
                            'speed_limit' => $user->speed_limit,
                            'device_limit' => $user->device_limit,
                        ],
                    ],
                ]);
                $added++;
            }
        }

        return ['removed' => $removed, 'added' => $added];
    }

    /**
     * Full sync: push config + users to a node
     */
PHP
    );

    $checkTraffic = $root . '/app/Console/Commands/CheckTrafficExceeded.php';
    replaceOnce(
        $checkTraffic,
        "                NodeSyncService::push(\$server->id, 'sync.user.delta', [\n                    'action' => 'remove',\n                    'users' => array_map(fn(\$id) => ['id' => \$id], \$userIdsInGroup),\n                ]);\n                \$notifiedCount++;\n            }\n        }\n\n        \$this->info(\"Checked \" . count(\$pendingUserIds) . \" users, notified {\$notifiedCount} nodes for \" . \$exceededUsers->count() . \" exceeded users.\");",
        <<<'PHP'
                NodeSyncService::push($server->id, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => array_map(fn($id) => ['id' => $id], $userIdsInGroup),
                ]);
                $notifiedCount++;
            }
        }

        if (class_exists(\App\Onenew\Yamabiko\UserNodeScope::class)) {
            $notifiedPairs = [];
            foreach ($groupedUsers as $groupId => $users) {
                if (!$groupId) {
                    continue;
                }
                $sids = Server::whereJsonContains('group_ids', (string) $groupId)->pluck('id')->all();
                foreach ($users as $u) {
                    foreach ($sids as $sid) {
                        $notifiedPairs[(int) $u->id . ':' . (int) $sid] = true;
                    }
                }
            }
            $scopedRemoves = [];
            foreach ($exceededUsers as $u) {
                $scope = \App\Onenew\Yamabiko\UserNodeScope::forUser((int) $u->id);
                if ($scope === null) {
                    continue;
                }
                foreach ($scope['caddy_node_ids'] as $sid) {
                    $key = (int) $u->id . ':' . (int) $sid;
                    if (!isset($notifiedPairs[$key])) {
                        $scopedRemoves[(int) $sid][] = (int) $u->id;
                    }
                }
            }
            foreach ($scopedRemoves as $sid => $uids) {
                if (!NodeSyncService::isNodeOnline($sid)) {
                    continue;
                }
                NodeSyncService::push($sid, 'sync.user.delta', [
                    'action' => 'remove',
                    'users' => array_map(fn($id) => ['id' => $id], array_values(array_unique($uids))),
                ]);
                $notifiedCount++;
            }
        }

        $this->info("Checked " . count($pendingUserIds) . " users, notified {$notifiedCount} nodes for " . $exceededUsers->count() . " exceeded users.");
PHP
    );
}
