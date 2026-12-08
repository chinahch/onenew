<?php
namespace App\Onenew;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Coordinates real-time user-triggered AI exit IP checks via ExitProbeService. */
final class AiExitCheckService
{
    public function __construct(
        private ExitProbeService $exitProbe,
        private ProbeStore $store,
    ) {}

    public function start(User $user, Server $node, bool $refresh = false): array
    {
        $core = $this->reportedCore($node) ?? 'singbox';
        $resolved = AiExitResolver::forNode($node, $core);
        $now = now()->timestamp;

        $session = [
            'id' => (string) Str::uuid(),
            'user_id' => (int) $user->id,
            'node_id' => (int) $node->id,
            'core' => $core,
            'items' => [],
            'pending_keys' => [],
            'active_key' => null,
            'active_task_id' => null,
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        ];

        foreach (['gpt', 'claude'] as $slot) {
            $exit = $resolved[$slot];
            $key = $exit['exit_key'];
            if (!isset($session['items'][$key])) {
                $session['items'][$key] = $this->initItem($node, $exit, $refresh);
                if ($session['items'][$key]['state'] === 'pending') {
                    $session['pending_keys'][] = $key;
                }
            }
            $session['slots'][$slot] = $key;
        }

        $session = $this->advanceQueue($user, $node, $session);
        $this->saveSession($session);
        return $this->project($session);
    }

    public function poll(User $user, Server $node, string $checkId): array
    {
        $session = $this->store->cache()->get($this->sessionKey((int) $user->id, $checkId));
        abort_unless(is_array($session) && ($session['node_id'] ?? null) === (int) $node->id, 404);

        if ($session['active_key'] !== null && $session['active_task_id'] !== null) {
            $key = $session['active_key'];
            try {
                $task = $this->exitProbe->status($session['active_task_id'], -(int) $user->id);
            } catch (HttpException) {
                $task = ['state' => 'expired', 'error_code' => 'expired'];
            }
            if (!in_array($task['state'], ['pending', 'running'], true)) {
                $session['items'][$key]['state'] = $task['state'];
                $session['items'][$key]['error_code'] = $task['error_code'] ?: null;
                $session['items'][$key]['exit_ip'] = $task['exit_ip'] ?? null;
                $session['items'][$key]['country'] = $task['country'] ?? null;
                unset($session['items'][$key]['outbound']);
                if ($task['state'] === 'succeeded' && !empty($task['exit_ip'])) {
                    $this->store->cache()->put(
                        $this->resultCacheKey((int) $node->id, $key),
                        [
                            'state' => 'succeeded',
                            'exit_ip' => $task['exit_ip'],
                            'country' => $task['country'] ?? null,
                            'error_code' => null,
                        ],
                        60
                    );
                }
                $session['active_key'] = null;
                $session['active_task_id'] = null;
                $session['checked_at'] = gmdate('Y-m-d\TH:i:s\Z');
                $session = $this->advanceQueue($user, $node, $session);
                $this->saveSession($session);
            }
        }

        return $this->project($session);
    }

    private function initItem(Server $node, array $exit, bool $refresh): array
    {
        $base = AiExitResolver::toPublic($exit);
        if ($exit['mode'] === 'block') {
            return $base + ['state' => 'blocked', 'exit_ip' => null, 'country' => null, 'error_code' => null];
        }
        if ($exit['mode'] === 'direct') {
            $ip = $this->resolveHostIp((string) $node->host);
            return $base + [
                'state' => $ip ? 'succeeded' : 'failed',
                'exit_ip' => $ip,
                'country' => null,
                'error_code' => $ip ? null : 'configuration_unavailable',
            ];
        }
        if (!$refresh) {
            $cached = $this->store->cache()->get($this->resultCacheKey((int) $node->id, $exit['exit_key']));
            if (is_array($cached) && ($cached['state'] ?? null) === 'succeeded') {
                return $base + $cached;
            }
        }
        if (!is_array($exit['outbound'] ?? null)) {
            return $base + ['state' => 'failed', 'exit_ip' => null, 'country' => null, 'error_code' => 'configuration_unavailable'];
        }
        return $base + ['state' => 'pending', 'exit_ip' => null, 'country' => null, 'error_code' => null, 'outbound' => $exit['outbound']];
    }

    private function advanceQueue(User $user, Server $node, array $session): array
    {
        if ($session['active_key'] !== null) {
            return $session;
        }
        while (!empty($session['pending_keys'])) {
            $nextKey = array_shift($session['pending_keys']);
            $item = $session['items'][$nextKey] ?? null;
            if (!$item || $item['state'] !== 'pending' || !is_array($item['outbound'] ?? null)) {
                continue;
            }
            if (!$node->machine || !$node->machine->is_active) {
                $session['items'][$nextKey]['state'] = 'failed';
                $session['items'][$nextKey]['error_code'] = 'machine_unavailable';
                unset($session['items'][$nextKey]['outbound']);
                continue;
            }
            try {
                $task = $this->exitProbe->create(
                    $node->machine,
                    -(int) $user->id,
                    $session['core'],
                    $item['outbound'],
                    $node
                );
                $session['items'][$nextKey]['state'] = 'running';
                $session['active_key'] = $nextKey;
                $session['active_task_id'] = $task['id'];
                break;
            } catch (HttpException $e) {
                $code = $e->getStatusCode() === 409 ? 'probe_busy' : 'configuration_unavailable';
                $session['items'][$nextKey]['state'] = 'failed';
                $session['items'][$nextKey]['error_code'] = $code;
                unset($session['items'][$nextKey]['outbound']);
            }
        }
        return $session;
    }

    private function project(array $session): array
    {
        $gpt = $session['items'][$session['slots']['gpt']] ?? [];
        $claude = $session['items'][$session['slots']['claude']] ?? [];
        unset($gpt['outbound'], $claude['outbound']);
        $running = $session['active_key'] !== null || !empty($session['pending_keys']);
        return [
            'id' => $session['id'],
            'node_id' => $session['node_id'],
            'state' => $running ? 'running' : 'done',
            'gpt' => $gpt,
            'claude' => $claude,
            'checked_at' => $session['checked_at'],
        ];
    }

    private function resolveHostIp(string $host): ?string
    {
        $host = trim($host);
        if ($host === '') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        $resolved = @gethostbyname($host);
        return $resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) ? $resolved : $host;
    }

    private function reportedCore(Server $node): ?string
    {
        $metrics = $node->metrics ?? [];
        $updated = $metrics['updated_at'] ?? null;
        if (!is_numeric($updated) || (int) $updated < now()->timestamp - 600 || (int) $updated > now()->timestamp + 60) {
            return null;
        }
        return match ($metrics['kernel_type'] ?? null) {
            'singbox' => 'singbox',
            'xray' => ($metrics['onenew_runtime'] ?? false) === true ? 'xray-caddy' : 'xray',
            default => null,
        };
    }

    private function saveSession(array $session): void
    {
        $this->store->cache()->put($this->sessionKey((int) $session['user_id'], $session['id']), $session, 180);
    }

    private function sessionKey(int $userId, string $checkId): string
    {
        return 'onenew:ai-exit-check:' . $userId . ':' . $checkId;
    }

    private function resultCacheKey(int $nodeId, string $exitKey): string
    {
        return 'onenew:ai-exit-cache:' . $nodeId . ':' . sha1($exitKey);
    }
}
