<?php
namespace App\Onenew;

use App\Models\Server;
use App\Services\ServerService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Resolves the final effective GPT and Claude outbound exits for a node. */
final class AiExitResolver
{
    private const GPT_DOMAINS = ['chatgpt.com', 'openai.com'];
    private const CLAUDE_DOMAINS = ['claude.ai', 'anthropic.com'];

    /** @param Collection<int, Server> $nodes */
    public static function forNodes(Collection $nodes, array $statuses): array
    {
        $landingNames = Schema::hasTable('onenew_landings')
            ? DB::table('onenew_landings')->pluck('name', 'id')->all()
            : [];

        $routeIds = [];
        foreach ($nodes as $node) {
            foreach ((array) ($node->route_ids ?? []) as $rid) {
                $routeIds[(int) $rid] = (int) $rid;
            }
        }
        $routesById = $routeIds ? ServerService::getRoutes(array_values($routeIds))->keyBy('id') : collect();

        $out = [];
        foreach ($nodes as $node) {
            $probe = $statuses[(int) $node->id] ?? null;
            $landingHealth = self::landingHealthMap($probe);
            $nodeRoutes = collect((array) ($node->route_ids ?? []))
                ->map(fn ($rid) => $routesById->get((int) $rid))
                ->filter()
                ->values();

            $out[(int) $node->id] = [
                'gpt' => self::resolve($node, self::GPT_DOMAINS, $landingNames, $nodeRoutes, $landingHealth),
                'claude' => self::resolve($node, self::CLAUDE_DOMAINS, $landingNames, $nodeRoutes, $landingHealth),
            ];
        }
        return $out;
    }

    private static function resolve(Server $node, array $targets, array $landingNames, Collection $routes, array $landingHealth): array
    {
        $bindings = is_array($node->onenew_landing_bindings) ? $node->onenew_landing_bindings : [];

        // 1. Non-global domain bindings take priority in configured order.
        foreach ($bindings as $binding) {
            if (($binding['global'] ?? false) === true) {
                continue;
            }
            if (self::matchesAny((array) ($binding['domains'] ?? []), $targets)) {
                return self::landingExit((int) ($binding['landing_id'] ?? 0), $landingNames, $landingHealth);
            }
        }

        // 2. Global landing binding catches remaining traffic.
        foreach ($bindings as $binding) {
            if (($binding['global'] ?? false) === true) {
                return self::landingExit((int) ($binding['landing_id'] ?? 0), $landingNames, $landingHealth);
            }
        }

        // 3. Fallback to legacy node routes if configured.
        foreach ($routes as $route) {
            $patterns = is_array($route->match) ? $route->match : (json_decode((string) $route->match, true) ?: []);
            if (!self::matchesAny($patterns, $targets)) {
                continue;
            }
            if ($route->action === 'block') {
                return ['label' => '拦截', 'mode' => 'block', 'landing_id' => null, 'healthy' => false];
            }
            if ($route->action === 'direct') {
                return ['label' => '本机直连', 'mode' => 'direct', 'landing_id' => null, 'healthy' => null];
            }
            if ($route->action === 'proxy') {
                $val = (string) ($route->action_value ?? '');
                if (preg_match('/^landing_(\d+)$/', $val, $m)) {
                    return self::landingExit((int) $m[1], $landingNames, $landingHealth);
                }
                $health = $landingHealth[$val] ?? null;
                return [
                    'label' => $val !== '' ? $val : '代理分流',
                    'mode' => 'landing',
                    'landing_id' => null,
                    'healthy' => is_array($health) ? $health['healthy'] : null,
                    'error_code' => is_array($health) ? $health['error_code'] : null,
                ];
            }
        }

        return ['label' => '本机直连', 'mode' => 'direct', 'landing_id' => null, 'healthy' => null];
    }

    private static function landingExit(int $landingId, array $landingNames, array $landingHealth): array
    {
        $tag = 'landing_' . $landingId;
        $name = isset($landingNames[$landingId]) && trim((string) $landingNames[$landingId]) !== ''
            ? (string) $landingNames[$landingId]
            : ('落地 #' . $landingId);
        $health = $landingHealth[$tag] ?? null;
        return [
            'label' => $name,
            'mode' => 'landing',
            'landing_id' => $landingId > 0 ? $landingId : null,
            'healthy' => is_array($health) ? $health['healthy'] : null,
            'error_code' => is_array($health) ? $health['error_code'] : null,
        ];
    }

    private static function landingHealthMap(?array $probe): array
    {
        $map = [];
        foreach ((array) ($probe['stages']['landings'] ?? []) as $landing) {
            $id = $landing['id'] ?? null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $state = $landing['state'] ?? null;
            if ($state === 'succeeded') {
                $map[$id] = ['healthy' => true, 'error_code' => null];
            } elseif ($state === 'failed') {
                $map[$id] = ['healthy' => false, 'error_code' => $landing['error_code'] ?? null];
            }
        }
        return $map;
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
