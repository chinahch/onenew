<?php
namespace App\Onenew;

use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Resolves the final effective GPT and Claude outbound exits (and probeable outbounds) for a node. */
final class AiExitResolver
{
    private const GPT_DOMAINS = ['chatgpt.com', 'openai.com'];
    private const CLAUDE_DOMAINS = ['claude.ai', 'anthropic.com'];

    /** @return array{gpt: array, claude: array} */
    public static function forNode(Server $node, string $core = 'singbox'): array
    {
        $landingRows = Schema::hasTable('onenew_landings')
            ? DB::table('onenew_landings')->get()->keyBy('id')
            : collect();
        $routes = collect((array) ($node->route_ids ?? []))
            ->pipe(fn (Collection $ids) => $ids->isEmpty() ? collect() : ServerService::getRoutes($ids->map(fn ($v) => (int) $v)->all()));

        $customByTag = [];
        foreach ((array) ($node->custom_outbounds ?? []) as $out) {
            if (is_array($out) && is_string($out['tag'] ?? null) && $out['tag'] !== '') {
                $customByTag[$out['tag']] = $out;
            }
        }

        return [
            'gpt' => self::resolve($node, self::GPT_DOMAINS, $landingRows, $routes, $customByTag, $core),
            'claude' => self::resolve($node, self::CLAUDE_DOMAINS, $landingRows, $routes, $customByTag, $core),
        ];
    }

    public static function toPublic(array $exit): array
    {
        unset($exit['outbound'], $exit['label'], $exit['landing_id'], $exit['exit_key']);
        return $exit;
    }

    private static function resolve(Server $node, array $targets, Collection $landingRows, Collection $routes, array $customByTag, string $core): array
    {
        $bindings = is_array($node->onenew_landing_bindings) ? $node->onenew_landing_bindings : [];
        $activeRoles = class_exists(\App\Onenew\LandingLibrary\LandingFailover::class)
            ? \App\Onenew\LandingLibrary\LandingFailover::activeMap($node)
            : [];

        foreach ($bindings as $binding) {
            if (($binding['global'] ?? false) === true) {
                continue;
            }
            if (self::matchesAny((array) ($binding['domains'] ?? []), $targets)) {
                $pid = (int) ($binding['landing_id'] ?? 0);
                $bid = isset($binding['backup_landing_id']) ? (int) $binding['backup_landing_id'] : 0;
                $role = $activeRoles[$pid] ?? 'primary';
                if ($bid <= 0 && $role === 'direct') {
                    return ['exit_key' => 'direct', 'label' => '本机直连（主故障兜底）', 'mode' => 'direct', 'landing_id' => null, 'outbound' => null];
                }
                $effectiveId = ($bid > 0 && $role === 'backup') ? $bid : $pid;
                return self::landingExit($effectiveId, $landingRows, $customByTag, $core);
            }
        }

        foreach ($bindings as $binding) {
            if (($binding['global'] ?? false) === true) {
                $pid = (int) ($binding['landing_id'] ?? 0);
                $bid = isset($binding['backup_landing_id']) ? (int) $binding['backup_landing_id'] : 0;
                $role = $activeRoles[$pid] ?? 'primary';
                if ($bid <= 0 && $role === 'direct') {
                    return ['exit_key' => 'direct', 'label' => '本机直连（主故障兜底）', 'mode' => 'direct', 'landing_id' => null, 'outbound' => null];
                }
                $effectiveId = ($bid > 0 && $role === 'backup') ? $bid : $pid;
                return self::landingExit($effectiveId, $landingRows, $customByTag, $core);
            }
        }

        foreach ($routes as $route) {
            $patterns = is_array($route->match) ? $route->match : (json_decode((string) $route->match, true) ?: []);
            if (!self::matchesAny($patterns, $targets)) {
                continue;
            }
            if ($route->action === 'block') {
                return ['exit_key' => 'block', 'label' => '已拦截', 'mode' => 'block', 'landing_id' => null, 'outbound' => null];
            }
            if ($route->action === 'direct') {
                return ['exit_key' => 'direct', 'label' => '本机直连', 'mode' => 'direct', 'landing_id' => null, 'outbound' => null];
            }
            if ($route->action === 'proxy') {
                $val = (string) ($route->action_value ?? '');
                if (preg_match('/^landing_(\d+)$/', $val, $m)) {
                    return self::landingExit((int) $m[1], $landingRows, $customByTag, $core);
                }
                return [
                    'exit_key' => 'tag:' . $val,
                    'label' => $val !== '' ? $val : '代理分流',
                    'mode' => 'landing',
                    'landing_id' => null,
                    'outbound' => $customByTag[$val] ?? null,
                ];
            }
        }

        return ['exit_key' => 'direct', 'label' => '本机直连', 'mode' => 'direct', 'landing_id' => null, 'outbound' => null];
    }

    private static function landingExit(int $landingId, Collection $landingRows, array $customByTag, string $core): array
    {
        $row = $landingRows->get($landingId);
        $name = $row && trim((string) ($row->name ?? '')) !== '' ? (string) $row->name : ('落地 #' . $landingId);
        $tag = 'landing_' . $landingId;
        $outbound = null;
        if ($row) {
            try {
                $payload = \App\Onenew\LandingLibrary\Library::payload($row);
                $variantKey = $core === 'singbox' ? 'singbox' : 'xray-caddy';
                $outbound = $payload['variants'][$variantKey] ?? $payload['variants']['singbox'] ?? null;
                if (is_array($outbound) && ($outbound['protocol'] ?? null) === 'tsubasa') {
                    $outbound = \App\Onenew\LandingLibrary\TsubasaBridge::compiledOutbound($landingId, $variantKey, $tag);
                } elseif (is_array($outbound)) {
                    $outbound['tag'] = $tag;
                }
            } catch (\Throwable) {
                $outbound = null;
            }
        }
        if (!$outbound && isset($customByTag[$tag])) {
            $outbound = $customByTag[$tag];
        }
        return [
            'exit_key' => 'landing:' . $landingId,
            'label' => $name,
            'mode' => 'landing',
            'landing_id' => $landingId > 0 ? $landingId : null,
            'outbound' => $outbound,
        ];
    }

    private static function matchesAny(array $patterns, array $targets): bool
    {
        foreach ($patterns as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            $rule = strtolower(trim($pattern));
            $rule = preg_replace('/^(?:domain|full|regexp):/', '', $rule);
            $rule = ltrim($rule, '*.');
            if ($rule === '') {
                continue;
            }
            foreach ($targets as $target) {
                if ($target === $rule || str_ends_with($target, '.' . $rule)) {
                    return true;
                }
            }
        }
        return false;
    }
}
