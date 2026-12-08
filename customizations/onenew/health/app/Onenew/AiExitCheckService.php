<?php
namespace App\Onenew;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Coordinates real-time user-triggered AI exit IP checks per target (GPT / Claude). */
final class AiExitCheckService
{
    private const TARGETS = [
        'gpt' => 'https://chatgpt.com/cdn-cgi/trace',
        'claude' => 'https://claude.ai/cdn-cgi/trace',
    ];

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
            'slots' => [],
            'pending_keys' => [],
            'active_key' => null,
            'active_task_id' => null,
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        ];

        foreach (['gpt', 'claude'] as $slot) {
            $exit = $resolved[$slot];
            $target = self::TARGETS[$slot];
            $key = $exit['exit_key'] . '|' . $slot;
            if (!isset($session['items'][$key])) {
                $session['items'][$key] = $this->initItem($node, $exit, $slot, $target, $refresh);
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
                // Compatibility fallback for node binaries older than target allowlist support.
                if ($task['state'] === 'failed'
                    && ($task['error_code'] ?? '') === 'configuration_unavailable'
                    && empty($session['items'][$key]['fallback_tried'])
                    && ($session['items'][$key]['target'] ?? '') !== ExitProbeService::TARGET
                    && is_array($session['items'][$key]['outbound'] ?? null)
                    && $node->machine && $node->machine->is_active) {
                    $session['items'][$key]['fallback_tried'] = true;
                    $session['items'][$key]['target'] = ExitProbeService::TARGET;
                    $session['items'][$key]['state'] = 'pending';
                    array_unshift($session['pending_keys'], $key);
                    $session['active_key'] = null;
                    $session['active_task_id'] = null;
                    $session = $this->advanceQueue($user, $node, $session);
                    $this->saveSession($session);
                    return $this->project($session);
                }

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

    private function initItem(Server $node, array $exit, string $slot, string $target, bool $refresh): array
    {
        $base = AiExitResolver::toPublic($exit);
        $cacheKey = $exit['exit_key'] . '|' . $slot;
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
            $cached = $this->store->cache()->get($this->resultCacheKey((int) $node->id, $cacheKey));
            if (is_array($cached) && ($cached['state'] ?? null) === 'succeeded') {
                return $base + $cached;
            }
        }
        $outbound = $exit['outbound'] ?? null;
        if (!is_array($outbound)) {
            return $base + ['state' => 'failed', 'exit_ip' => null, 'country' => null, 'error_code' => 'configuration_unavailable'];
        }

        // Fast direct SOCKS5 probe from panel against the exact AI domain trace when reachable.
        if (($outbound['protocol'] ?? '') === 'socks' && !app()->runningUnitTests()) {
            $direct = $this->probeSocksTrace($outbound, $target);
            if ($direct !== null) {
                $this->store->cache()->put($this->resultCacheKey((int) $node->id, $cacheKey), $direct, 60);
                return $base + $direct;
            }
        }

        return $base + [
            'state' => 'pending',
            'exit_ip' => null,
            'country' => null,
            'error_code' => null,
            'target' => $target,
            'outbound' => $outbound,
        ];
    }

    private function probeSocksTrace(array $outbound, string $target): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $settings = $outbound['settings'] ?? [];
        $host = $settings['server'] ?? ($settings['servers'][0]['address'] ?? null);
        $port = $settings['server_port'] ?? ($settings['servers'][0]['port'] ?? null);
        $user = $settings['username'] ?? ($settings['servers'][0]['users'][0]['user'] ?? null);
        $pass = $settings['password'] ?? ($settings['servers'][0]['users'][0]['pass'] ?? null);
        if (!is_string($host) || $host === '' || !is_numeric($port) || (int) $port < 1 || (int) $port > 65535) {
            return null;
        }

        $ch = curl_init($target);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_PROXY => $host . ':' . (int) $port,
            CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5_HOSTNAME,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
        ]);
        if (is_string($user) && $user !== '') {
            curl_setopt($ch, CURLOPT_PROXYUSERPWD, $user . ':' . (is_string($pass) ? $pass : ''));
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $code !== 200 || strlen($body) > 8192) {
            return null;
        }
        $ip = null;
        $country = null;
        foreach (explode("\n", $body) as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $v = trim($v);
            if ($k === 'ip' && filter_var($v, FILTER_VALIDATE_IP)) {
                $ip = $v;
            } elseif ($k === 'loc' && preg_match('/^[A-Z]{2}$/', $v)) {
                $country = $v;
            }
        }
        if (!$ip) {
            return null;
        }
        return ['state' => 'succeeded', 'exit_ip' => $ip, 'country' => $country, 'error_code' => null];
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
                    $node,
                    $item['target'] ?? null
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
        unset($gpt['outbound'], $claude['outbound'], $gpt['target'], $claude['target'], $gpt['fallback_tried'], $claude['fallback_tried']);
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
