<?php

namespace Tests\Feature;

use App\Onenew\Yamabiko\YamabikoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class YamabikoSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_peer_ip_allocation_resolves_mod150_collisions_inside_slash24(): void
    {
        $pairs = [
            [244, 394],
            [98, 398],
            [329, 179],
            [374, 74],
            [97, 397],
            [235, 385],
            [59, 359],
            [304, 4],
            [243, 393],
        ];
        $users = [];
        foreach ($pairs as [$a, $b]) {
            $users[] = (object) ['id' => $a];
            $users[] = (object) ['id' => $b];
        }
        $manualPeers = [
            (object) ['id' => 1, 'name' => 'manual1', 'tunnel_ip' => '10.9.0.2/32'],
        ];

        $map = YamabikoService::allocatePeerTunnelIps('10.9.0.1/24', $manualPeers, $users);

        self::assertCount(count($users), $map);
        $seen = ['10.9.0.1/32' => true, '10.9.0.2/32' => true];
        foreach ($map as $uid => $ip) {
            self::assertMatchesRegularExpression('/^10\.9\.0\.(\d+)\/32$/', $ip, "User {$uid} escaped /24: {$ip}");
            preg_match('/^10\.9\.0\.(\d+)\/32$/', $ip, $m);
            $oct4 = (int) $m[1];
            self::assertGreaterThanOrEqual(2, $oct4);
            self::assertLessThanOrEqual(254, $oct4);
            self::assertArrayNotHasKey($ip, $seen, "Duplicate tunnel IP {$ip} for user {$uid}");
            $seen[$ip] = true;
        }
    }

    public function test_look_site_helpers_support_sni_at_ip_port_format(): void
    {
        self::assertTrue(YamabikoService::isLoopbackLookSite('127.0.0.1:8443'));
        self::assertTrue(YamabikoService::isLoopbackLookSite('www.dell.com@127.0.0.1:8443'));
        self::assertFalse(YamabikoService::isLoopbackLookSite('www.dell.com@198.51.100.10:443'));

        // Literal Cloudflare IP must be rejected both plain and in sni@ip:port form.
        self::assertNotNull(YamabikoService::checkSharedCdnLookSite('104.16.179.112:443'));
        self::assertNotNull(YamabikoService::checkSharedCdnLookSite('example.test@104.16.179.112:443'));
        self::assertNull(YamabikoService::checkSharedCdnLookSite('127.0.0.1:8443'));
    }

    public function test_node_tun_addr_avoids_nid_multiple_of_200_collision(): void
    {
        $srv = (object) ['id' => 999999, 'tun_addr' => '10.9.0.1/24'];
        $node200 = (object) ['id' => 200, 'server_id' => 999999, 'channel' => 'yamabiko', 'enabled' => true];
        $node400 = (object) ['id' => 400, 'server_id' => 999999, 'channel' => 'yamabiko', 'enabled' => true];

        self::assertSame('10.210.0.1/24', YamabikoService::nodeTunAddr($srv, $node200));
        self::assertSame('10.210.0.1/24', YamabikoService::nodeTunAddr($srv, $node400));
    }

    public function test_node_landing_config_rejects_private_and_keeps_look_bounce_direct(): void
    {
        $node = (object) [
            'id' => 12,
            'channel' => 'yamabiko',
            'landing_enabled' => false,
            'landing_id' => null,
            'landing_rules' => [],
            'ip_prefer' => 'v4',
        ];
        $health = [];
        $cfg = YamabikoService::buildNodeLandingSingboxConfig($node, 12362, 22362, $health, 'secret', 'www.dell.com:443', true);
        self::assertIsArray($cfg);

        $rules = $cfg['route']['rules'] ?? [];
        $sniffRule = $rules[0] ?? [];
        self::assertSame('sniff', $sniffRule['action'] ?? null);
        self::assertNotContains('ymbk-look-bounce', $sniffRule['inbound'] ?? []);

        $bounceIdx = null;
        $privateIdx = null;
        $cidrIdx = null;
        foreach ($rules as $i => $rule) {
            if (($rule['inbound'] ?? null) === ['ymbk-look-bounce'] && ($rule['outbound'] ?? null) === 'direct') {
                $bounceIdx = $i;
            }
            if (($rule['ip_is_private'] ?? false) === true && ($rule['action'] ?? null) === 'reject') {
                $privateIdx = $i;
            }
            if (is_array($rule['ip_cidr'] ?? null) && ($rule['action'] ?? null) === 'reject' && in_array('100.64.0.0/10', $rule['ip_cidr'], true)) {
                $cidrIdx = $i;
                self::assertContains('100.64.0.0/10', $rule['ip_cidr']);
                self::assertContains('169.254.0.0/16', $rule['ip_cidr']);
            }
        }
        self::assertNotNull($bounceIdx);
        self::assertNotNull($privateIdx);
        self::assertNotNull($cidrIdx);
        self::assertLessThan($privateIdx, $bounceIdx);
    }

    public function test_render_node_server_install_script_contains_hardening_guards(): void
    {
        $sid = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
            'name' => 'sec-srv',
            'host' => '198.51.100.20',
            'sync_token' => 'tok_sec_test_1234567890',
            'udp_port_start' => 15300,
            'udp_port_end' => 15310,
            'tun_addr' => '10.9.0.1/24',
            'look_mode' => 'quic',
            'look_site' => '127.0.0.1:8443',
            'look_name' => 'blog.example.test',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $nid = DB::table('v2_onenew_yamabiko_nodes')->insertGetId([
            'name' => 'sec-node',
            'channel' => 'yamabiko',
            'server_id' => $sid,
            'group_ids' => json_encode([1]),
            'host' => '127.0.0.1',
            'port' => 1083,
            'udp_port_start' => 15300,
            'udp_port_end' => 15310,
            'look_mode' => 'quic',
            'look_site' => '127.0.0.1:8443',
            'look_name' => 'blog.example.test',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->first();
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $nid)->first();
        $script = YamabikoService::renderNodeServerInstallScript($server, $node, 'https://panel.example.test');

        self::assertStringContainsString("tsubasa_guard_node_{$nid}", $script);
        self::assertStringContainsString("ExecStartPost=-/usr/local/bin/tsubasa-guard-node-{$nid}.sh", $script);
        self::assertStringContainsString('oifname "tsub*" drop', $script);
        self::assertStringContainsString('100.64.0.0/10', $script);
        self::assertStringContainsString('169.254.0.0/16', $script);
        self::assertStringContainsString('LimitNOFILE=131072', $script);
        self::assertStringContainsString('TimeoutStartSec=180', $script);
        self::assertStringContainsString('/usr/local/bin/tsubasa-tun.new', $script);
        self::assertStringContainsString('-look-site "blog.example.test@127.0.0.1:8443"', $script);
        self::assertStringContainsString('v314.75-p250', $script);
        self::assertStringContainsString('ymbk-meter-v1.4.1', $script);

        $uninstall = YamabikoService::renderNodeUninstallCommands($node);
        self::assertStringContainsString("tsubasa_guard_node_{$nid}", $uninstall['vps']);
        self::assertStringContainsString("tsubasa_faketcp_syn_node_{$nid}", $uninstall['vps']);
    }

    public function test_render_tsubasa_uri_strict_vs_extended_params(): void
    {
        $server = (object) [
            'host' => '203.0.113.10',
            'udp_port_start' => 38524,
            'look_mode' => 'quic',
            'look_name' => 'www.bing.com',
            'ymbk_transport' => 'udp',
            'paths' => 2,
            'hop_interval' => '5m',
            'ymbk_max_rate' => '100M',
            'ymbk_window' => 'auto',
            'ymbk_fec_target' => 0.01,
            'streams_tcp' => false,
        ];
        $peer = (object) [
            'password' => 'deadbeefdeadbeefdeadbeefdeadbeef',
            'name' => 'peer1',
            'label' => 'US-Node',
        ];
        $officialKeys = ['transport', 'obfs', 'sni', 'look', 'hello', 'via', 'ip', 'also'];

        // Default strict mode (VergeTsubasa & standard official clients)
        $strictUri = YamabikoService::renderTsubasaUri($server, $peer, 'US-Node', false, '10.9.0.42/24');
        self::assertNotNull($strictUri);
        parse_str((string) parse_url($strictUri, PHP_URL_QUERY), $strictQuery);
        foreach (array_keys($strictQuery) as $k) {
            self::assertContains($k, $officialKeys, "Unexpected non-official query key '{$k}' in strict URI");
        }
        self::assertSame('quic', $strictQuery['look'] ?? null);
        self::assertSame('www.bing.com', $strictQuery['sni'] ?? null);
        self::assertSame('10.9.0.42/24', $strictQuery['ip'] ?? null);
        foreach (['paths', 'hop', 'max-rate', 'window', 'fec-target', 'streams'] as $ext) {
            self::assertArrayNotHasKey($ext, $strictQuery);
        }

        // Extended mode (v2rayN / NekoBox)
        $extUri = YamabikoService::renderTsubasaUri($server, $peer, 'US-Node', false, '10.9.0.42/24', true);
        self::assertNotNull($extUri);
        parse_str((string) parse_url($extUri, PHP_URL_QUERY), $extQuery);
        self::assertSame('quic', $extQuery['look'] ?? null);
        self::assertSame('www.bing.com', $extQuery['sni'] ?? null);
        self::assertSame('10.9.0.42/24', $extQuery['ip'] ?? null);
        self::assertSame('2', $extQuery['paths'] ?? null);
        self::assertSame('5m', $extQuery['hop'] ?? null);
        self::assertSame('100M', $extQuery['max-rate'] ?? null);
        self::assertSame('auto', $extQuery['window'] ?? null);
        self::assertSame('0.01', $extQuery['fec-target'] ?? null);
        self::assertSame('0', $extQuery['streams'] ?? null);
    }

    public function test_default_route_ids_picks_news_sensitive_bt(): void
    {
        $now = time();
        $newsId = DB::table('v2_server_route')->insertGetId([
            'remarks' => '新闻',
            'match' => json_encode(['nytimes.com']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $sensId = DB::table('v2_server_route')->insertGetId([
            'remarks' => '敏感',
            'match' => json_encode(['example.org']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $btId = DB::table('v2_server_route')->insertGetId([
            'remarks' => 'BT',
            'match' => json_encode(['nyaa.si']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('v2_server_route')->insertGetId([
            'remarks' => 'ping0',
            'match' => json_encode(['ping0.cc']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::assertSame([$newsId, $sensId, $btId], YamabikoService::defaultRouteIds());
    }

    public function test_build_node_landing_singbox_config_direct_node_with_route_ids_blocks_domains(): void
    {
        $now = time();
        $ping0Id = DB::table('v2_server_route')->insertGetId([
            'remarks' => 'ping0',
            'match' => json_encode(['ping0.cc', 'geosite:category-ads']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $newsId = DB::table('v2_server_route')->insertGetId([
            'remarks' => '新闻',
            'match' => json_encode(['nytimes.com']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $node = (object) [
            'id' => 77,
            'channel' => 'yamabiko',
            'landing_enabled' => false,
            'landing_id' => null,
            'landing_rules' => [],
            'route_ids' => json_encode([$ping0Id, $newsId]),
            'ip_prefer' => '',
        ];
        $health = [];
        $cfg = YamabikoService::buildNodeLandingSingboxConfig($node, 12427, 22427, $health, '', '', false);
        self::assertIsArray($cfg);
        self::assertSame([], $health);
        self::assertSame('direct', $cfg['route']['final'] ?? null);

        $rules = $cfg['route']['rules'] ?? [];
        self::assertSame('sniff', $rules[0]['action'] ?? null);
        foreach ($cfg['inbounds'] ?? [] as $ib) {
            self::assertArrayNotHasKey('sniff', $ib);
            self::assertArrayNotHasKey('sniff_override_destination', $ib);
        }
        $blocked = [];
        foreach ($rules as $r) {
            self::assertNotSame('resolve', $r['action'] ?? null, 'Direct node without ip_prefer must not emit resolve rule');
            if (($r['action'] ?? null) === 'reject' && isset($r['domain_suffix'])) {
                foreach ($r['domain_suffix'] as $d) {
                    $blocked[] = $d;
                }
            }
        }
        self::assertContains('ping0.cc', $blocked);
        self::assertContains('nytimes.com', $blocked);
    }

    public function test_build_node_landing_singbox_config_landing_node_places_route_blocks_before_landing_rules(): void
    {
        $now = time();
        $ping0Id = DB::table('v2_server_route')->insertGetId([
            'remarks' => 'ping0',
            'match' => json_encode(['ping0.cc']),
            'action' => 'block',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $landingId = DB::table('onenew_landings')->insertGetId([
            'name' => 'test-landing',
            'link_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                'link' => 'socks://198.51.100.99:1080#test-landing',
                'variants' => [
                    'singbox' => [
                        'protocol' => 'socks',
                        'settings' => [
                            'server' => '198.51.100.99',
                            'server_port' => 1080,
                            'version' => '5',
                        ],
                    ],
                ],
            ])),
            'enabled' => true,
            'sort' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $node = (object) [
            'id' => 78,
            'channel' => 'yamabiko',
            'landing_enabled' => true,
            'landing_id' => $landingId,
            'landing_rules' => json_encode([
                ['landing_id' => $landingId, 'domains' => ['instagram.com']],
            ]),
            'route_ids' => json_encode([$ping0Id]),
            'ip_prefer' => '',
        ];
        $health = [];
        $cfg = YamabikoService::buildNodeLandingSingboxConfig($node, 12428, 22428, $health, '', '', false);
        self::assertIsArray($cfg);
        self::assertSame('landing_sel', $cfg['route']['final'] ?? null);

        $rules = $cfg['route']['rules'] ?? [];
        self::assertSame('sniff', $rules[0]['action'] ?? null);
        $inboundsByTag = [];
        foreach ($cfg['inbounds'] ?? [] as $ib) {
            $inboundsByTag[$ib['tag'] ?? ''] = $ib;
        }
        self::assertTrue($inboundsByTag['ymbk-node-redirect']['sniff'] ?? false);
        self::assertTrue($inboundsByTag['ymbk-node-redirect']['sniff_override_destination'] ?? false);
        self::assertArrayNotHasKey('sniff', $inboundsByTag['ymbk-meter-socks'] ?? []);
        self::assertArrayNotHasKey('sniff_override_destination', $inboundsByTag['ymbk-meter-socks'] ?? []);
        self::assertSame([
            'inbound' => ['ymbk-node-redirect', 'ymbk-meter-socks'],
            'action' => 'resolve',
            'strategy' => 'prefer_ipv4',
        ], $rules[1] ?? null);
        $ssrfIdx = null;
        $blockIdx = null;
        $landingRuleIdx = null;
        foreach ($rules as $i => $r) {
            if (($r['ip_is_private'] ?? false) === true && ($r['action'] ?? null) === 'reject') {
                $ssrfIdx = $i;
            }
            if (($r['action'] ?? null) === 'reject' && in_array('ping0.cc', $r['domain_suffix'] ?? [], true)) {
                $blockIdx = $i;
            }
            if (($r['outbound'] ?? null) === 'landing_r_sel_0') {
                $landingRuleIdx = $i;
            }
        }
        self::assertNotNull($ssrfIdx);
        self::assertNotNull($blockIdx);
        self::assertNotNull($landingRuleIdx);
        self::assertLessThan($blockIdx, $ssrfIdx);
        self::assertLessThan($landingRuleIdx, $blockIdx);
    }

    public function test_save_server_links_machine_id_and_suggest_port_avoids_collisions(): void
    {
        $controller = new \App\Onenew\Yamabiko\YamabikoAdminController();
        $machineId = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('v2_server_machine')) {
            $now = time();
            $machineId = DB::table('v2_server_machine')->insertGetId([
                'name' => 'Test Unified VPS',
                'token' => 'tok_test_machine_' . bin2hex(random_bytes(8)),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (\Illuminate\Support\Facades\Schema::hasTable('v2_server')) {
                DB::table('v2_server')->insert([
                    'name' => 'Caddy Node',
                    'machine_id' => $machineId,
                    'host' => '198.51.100.50',
                    'port' => '25000',
                    'server_port' => 25010,
                    'type' => 'vless',
                    'group_ids' => json_encode([]),
                    'route_ids' => json_encode([]),
                    'tags' => json_encode([]),
                    'protocol_settings' => json_encode([]),
                    'show' => 1,
                    'rate' => '1',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $req = \Illuminate\Http\Request::create('/api/onenew/admin/yamabiko/servers/save', 'POST', [
            'name' => 'ymbk-unified',
            'machine_id' => $machineId,
            'host' => '198.51.100.50',
            'udp_port_start' => 20000,
            'udp_port_end' => 20020,
            'look_mode' => 'quic',
            'look_site' => 'www.dell.com:443',
            'look_name' => 'www.dell.com',
            'enabled' => true,
        ]);
        $saveResp = $controller->saveServer($req);
        self::assertSame(200, $saveResp->getStatusCode());
        $saved = $saveResp->getData(true);
        self::assertTrue($saved['ok'] ?? false);
        $sid = (int) ($saved['id'] ?? 0);
        self::assertGreaterThan(0, $sid);

        $row = DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->first();
        self::assertNotNull($row);
        if ($machineId !== null) {
            self::assertSame($machineId, (int) $row->machine_id);
        }

        // Insert a Yamabiko node occupying 26000-26009 and TCP 26020.
        DB::table('v2_onenew_yamabiko_nodes')->insert([
            'name' => 'ymbk-existing',
            'channel' => 'yamabiko',
            'server_id' => $sid,
            'group_ids' => json_encode([1]),
            'host' => '127.0.0.1',
            'port' => 1083,
            'udp_port_start' => 26000,
            'udp_port_end' => 26009,
            'tcp_listen_port' => 26020,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Deterministic collision check via private helpers covering both tables.
        $ref = new \ReflectionMethod($controller, 'collectUsedPortRanges');
        $ref->setAccessible(true);
        $ranges = $ref->invoke($controller, $row, null);
        $containsRange = static function (array $list, int $p): bool {
            foreach ($list as [$a, $b]) {
                if ($p >= $a && $p <= $b) {
                    return true;
                }
            }
            return false;
        };
        self::assertTrue($containsRange($ranges, 26005));
        self::assertTrue($containsRange($ranges, 26020));
        if ($machineId !== null && \Illuminate\Support\Facades\Schema::hasTable('v2_server')) {
            self::assertTrue($containsRange($ranges, 25000));
            self::assertTrue($containsRange($ranges, 25010));
        }

        $suggestResp = $controller->suggestPort($sid);
        self::assertSame(200, $suggestResp->getStatusCode());
        $sug = $suggestResp->getData(true);
        self::assertSame('198.51.100.50', $sug['host'] ?? null);
        $uStart = (int) ($sug['udp_port_start'] ?? 0);
        $uEnd = (int) ($sug['udp_port_end'] ?? 0);
        $tcp = (int) ($sug['tcp_listen_port'] ?? 0);
        self::assertSame(9, $uEnd - $uStart);
        for ($p = $uStart; $p <= $uEnd; $p++) {
            self::assertFalse($containsRange($ranges, $p), "Suggested UDP port {$p} collided with used range");
        }
        self::assertFalse($containsRange($ranges, $tcp), "Suggested TCP port {$tcp} collided with used range");

        // Manual WS sync single + all must bump wanted_rev.
        $syncOne = $controller->syncServer(\Illuminate\Http\Request::create('/api/onenew/admin/yamabiko/servers/sync', 'POST', ['id' => $sid]));
        self::assertSame(200, $syncOne->getStatusCode());
        $oneData = $syncOne->getData(true);
        self::assertTrue($oneData['ok'] ?? false);
        self::assertSame([$sid], $oneData['synced_ids'] ?? []);
        $rev1 = (int) ($oneData['wanted_revs'][$sid] ?? 0);
        self::assertGreaterThan(0, $rev1);

        $syncAll = $controller->syncServer(\Illuminate\Http\Request::create('/api/onenew/admin/yamabiko/servers/sync', 'POST', ['all' => true]));
        self::assertSame(200, $syncAll->getStatusCode());
        $allData = $syncAll->getData(true);
        self::assertContains($sid, $allData['synced_ids'] ?? []);
        self::assertGreaterThan($rev1, (int) ($allData['wanted_revs'][$sid] ?? 0));
    }

    public function test_machine_unified_deploy_and_separate_uninstall_commands(): void
    {
        $caddyUninstall = YamabikoService::renderCaddyUninstallCommand();
        self::assertStringContainsString('caddy.service', $caddyUninstall);
        self::assertStringContainsString('/etc/caddy', $caddyUninstall);
        self::assertStringContainsString('/usr/local/bin/caddy', $caddyUninstall);
        self::assertStringNotContainsString('tsubasa', $caddyUninstall);
        self::assertStringNotContainsString('ymbk', $caddyUninstall);

        $ymbkUninstall = YamabikoService::renderServerUninstallCommand();
        self::assertStringContainsString('tsubasa', $ymbkUninstall);
        self::assertStringContainsString('ymbk-meter', $ymbkUninstall);
        self::assertStringNotContainsString('/etc/caddy', $ymbkUninstall);
        self::assertStringNotContainsString('caddy.service', $ymbkUninstall);

        $srvStub = (object) ['id' => 42, 'sync_token' => 'tok_combined_test_12345'];
        $combined = YamabikoService::renderCombinedInstallCommand(
            ' unset HISTFILE; printf \'%s\n\' \'mach_tok\' | bash install.sh --token-stdin',
            $srvStub,
            'https://panel.example.test'
        );
        self::assertStringStartsWith(' unset HISTFILE; ', $combined);
        self::assertStringContainsString('} && {', $combined);
        self::assertStringContainsString('install.sh --token-stdin', $combined);
        self::assertStringContainsString('master-sync.sh?token=tok_combined_test_12345', $combined);

        if (!\Illuminate\Support\Facades\Schema::hasTable('v2_server_machine')) {
            return;
        }
        $now = time();
        $machineId = DB::table('v2_server_machine')->insertGetId([
            'name' => 'Dual Deploy VPS',
            'token' => 'tok_dual_machine_' . bin2hex(random_bytes(8)),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $controller = new \App\Onenew\Yamabiko\YamabikoAdminController();
        $before = $controller->machineDeployCommands(
            \Illuminate\Http\Request::create('https://panel.example.test/api/onenew/admin/yamabiko/machine/' . $machineId . '/deploy-commands', 'GET'),
            $machineId
        )->getData(true);
        self::assertFalse($before['linked'] ?? true);
        self::assertSame($caddyUninstall, $before['caddy_uninstall_command'] ?? '');
        self::assertSame($ymbkUninstall, $before['yamabiko_uninstall_command'] ?? '');

        $enabled1 = $controller->enableMachineYamabiko(
            \Illuminate\Http\Request::create('https://panel.example.test/api/onenew/admin/yamabiko/machine/' . $machineId . '/enable', 'POST', [
                'host' => '198.51.100.77',
            ]),
            $machineId
        )->getData(true);
        self::assertTrue($enabled1['linked'] ?? false);
        self::assertSame('198.51.100.77', $enabled1['server']['host'] ?? null);
        self::assertStringContainsString('master-sync.sh', $enabled1['yamabiko_install_command'] ?? '');
        self::assertStringContainsString('} && {', $enabled1['combined_install_command'] ?? '');
        self::assertSame($caddyUninstall, $enabled1['caddy_uninstall_command'] ?? '');
        self::assertSame($ymbkUninstall, $enabled1['yamabiko_uninstall_command'] ?? '');

        // Calling enable again updates the existing linked row instead of duplicating it.
        $enabled2 = $controller->enableMachineYamabiko(
            \Illuminate\Http\Request::create('https://panel.example.test/api/onenew/admin/yamabiko/machine/' . $machineId . '/enable', 'POST', [
                'host' => '198.51.100.88',
            ]),
            $machineId
        )->getData(true);
        self::assertSame('198.51.100.88', $enabled2['server']['host'] ?? null);
        self::assertSame(
            1,
            DB::table('v2_onenew_yamabiko_servers')->where('machine_id', $machineId)->count()
        );
    }

    public function test_ip_prefer_v4_enforces_ipv4_exit_on_ipv6_entry_node(): void
    {
        $sid = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
            'name' => 'ipv6-entry-v4-exit',
            'host' => '2a06:9801:3541:f5::a',
            'sync_token' => 'tok_ipv6_v4_' . bin2hex(random_bytes(8)),
            'udp_port_start' => 40261,
            'udp_port_end' => 40270,
            'tun_addr' => '10.9.0.1/24',
            'look_mode' => 'quic',
            'look_site' => 'www.bing.com:443',
            'look_name' => 'www.bing.com',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $nid = DB::table('v2_onenew_yamabiko_nodes')->insertGetId([
            'name' => 'v6-in-v4-out',
            'channel' => 'yamabiko',
            'server_id' => $sid,
            'group_ids' => json_encode([1]),
            'host' => '127.0.0.1',
            'port' => 1099,
            'udp_port_start' => 40261,
            'udp_port_end' => 40270,
            'look_mode' => 'quic',
            'look_site' => 'www.bing.com:443',
            'look_name' => 'www.bing.com',
            'ip_prefer' => 'v4',
            'streams_tcp' => true,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $server = DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->first();
        $node = DB::table('v2_onenew_yamabiko_nodes')->where('id', $nid)->first();

        $health = [];
        $cfg = YamabikoService::buildNodeLandingSingboxConfig($node, 12376, 22376, $health, '', 'www.bing.com:443', true);
        self::assertIsArray($cfg);
        $rules = $cfg['route']['rules'] ?? [];
        $hasResolve = false;
        $hasRejectV6 = false;
        foreach ($rules as $r) {
            if (($r['action'] ?? null) === 'resolve' && ($r['strategy'] ?? null) === 'ipv4_only') {
                $hasResolve = true;
            }
            if (($r['action'] ?? null) === 'reject' && ($r['ip_cidr'] ?? null) === ['::/0']) {
                $hasRejectV6 = true;
            }
        }
        self::assertTrue($hasResolve, 'Expected ipv4_only resolve rule');
        self::assertTrue($hasRejectV6, 'Expected ::/0 reject rule in sing-box config');

        $script = YamabikoService::renderNodeServerInstallScript($server, $node, 'https://panel.example.test');
        self::assertStringContainsString('priority -150', $script);
        self::assertStringContainsString('udp sport 40261-40270 accept', $script);
        self::assertStringContainsString('udp dport 53 accept', $script);
        self::assertStringContainsString('meta l4proto tcp reject with icmpx type no-route', $script);
        self::assertStringContainsString('meta l4proto udp reject with icmpx type no-route', $script);
        self::assertStringContainsString("iifname \"tsub{$nid}\" meta nfproto ipv6 reject with icmpx type no-route", $script);
        self::assertStringNotContainsString('RestrictAddressFamilies=~AF_INET6', $script);

        // Direct node with explicit ip_prefer='v4' must enable sniff_override_destination on redirect inbound.
        $directIb = [];
        foreach ($cfg['inbounds'] ?? [] as $ib) {
            $directIb[$ib['tag'] ?? ''] = $ib;
        }
        self::assertTrue($directIb['ymbk-node-redirect']['sniff'] ?? false);
        self::assertTrue($directIb['ymbk-node-redirect']['sniff_override_destination'] ?? false);

        // Non-SOCKS (hysteria2) landing node with default ip_prefer must restore FQDN via sniff_override_destination
        // and omit resolve rule so the remote landing resolves domains automatically.
        $hy2Id = DB::table('onenew_landings')->insertGetId([
            'name' => 'hy2-test-landing',
            'link_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                'link' => 'hysteria2://pw@198.51.100.88:52242?sni=example.com#hy2-test-landing',
                'variants' => [
                    'singbox' => [
                        'protocol' => 'hysteria2',
                        'settings' => [
                            'server' => '198.51.100.88',
                            'server_port' => 52242,
                            'password' => 'pw',
                            'tls' => ['enabled' => true, 'server_name' => 'example.com', 'insecure' => true],
                        ],
                    ],
                ],
            ])),
            'enabled' => true,
            'sort' => 0,
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $hy2Node = (object) [
            'id' => 79,
            'channel' => 'yamabiko',
            'landing_enabled' => true,
            'landing_id' => $hy2Id,
            'landing_rules' => [],
            'route_ids' => [],
            'ip_prefer' => '',
        ];
        $hy2Health = [];
        $hy2Cfg = YamabikoService::buildNodeLandingSingboxConfig($hy2Node, 12429, 22429, $hy2Health, '', 'www.bing.com:443', true);
        self::assertIsArray($hy2Cfg);
        $hy2Ib = [];
        foreach ($hy2Cfg['inbounds'] ?? [] as $ib) {
            $hy2Ib[$ib['tag'] ?? ''] = $ib;
        }
        self::assertTrue($hy2Ib['ymbk-node-redirect']['sniff'] ?? false);
        self::assertTrue($hy2Ib['ymbk-node-redirect']['sniff_override_destination'] ?? false);
        foreach ($hy2Cfg['route']['rules'] ?? [] as $r) {
            self::assertNotSame('resolve', $r['action'] ?? null, 'Non-SOCKS landing with default ip_prefer must not emit resolve rule');
        }
    }

    public function test_render_mihomo_tsubasa_proxy_and_subscription(): void
    {
        $peer = (object) [
            'password' => 'deadbeefdeadbeefdeadbeefdeadbeef',
            'name' => 'peer1',
            'label' => 'US-Node',
        ];

        $quicServer = (object) [
            'host' => '[2a06:9801:3541::1]',
            'udp_port_start' => 38524,
            'look_mode' => 'quic',
            'look_name' => 'www.bing.com',
            'ymbk_transport' => 'udp',
            'paths' => 2,
            'hop_interval' => '5m',
            'ymbk_max_rate' => '100',
            'ymbk_window' => 'auto',
            'ymbk_fec_target' => 0.01,
            'streams_tcp' => true,
        ];
        $quicProxy = YamabikoService::buildMihomoTsubasaProxy($quicServer, $peer, 'US-IPv6');
        self::assertIsArray($quicProxy);
        self::assertSame('US-IPv6', $quicProxy['name']);
        self::assertSame('tsubasa', $quicProxy['type']);
        self::assertSame('2a06:9801:3541::1', $quicProxy['server']);
        self::assertSame(38524, $quicProxy['port']);
        self::assertTrue($quicProxy['udp']);
        self::assertSame('quic', $quicProxy['look']);
        self::assertSame('www.bing.com', $quicProxy['look-name']);
        self::assertArrayNotHasKey('obfs', $quicProxy);
        self::assertTrue($quicProxy['fec']);
        self::assertTrue($quicProxy['harq']);
        self::assertSame(2, $quicProxy['paths']);
        self::assertSame('5m', $quicProxy['hop']);
        self::assertSame('100M', $quicProxy['max-rate']);
        self::assertSame('auto', $quicProxy['window']);
        self::assertSame(0.01, $quicProxy['fec-target']);

        $obfsServer = (object) [
            'host' => '203.0.113.10',
            'udp_port_start' => 15300,
            'look_mode' => 'obfs',
            'ymbk_transport' => 'udp',
            'streams_tcp' => true,
        ];
        $obfsProxy = YamabikoService::buildMihomoTsubasaProxy($obfsServer, $peer, 'OBFS-Node');
        self::assertIsArray($obfsProxy);
        self::assertTrue($obfsProxy['obfs']);
        self::assertSame('tls', $obfsProxy['obfs-prefix']);
        self::assertArrayNotHasKey('look', $obfsProxy);
        self::assertArrayNotHasKey('look-name', $obfsProxy);

        $faketcpServer = (object) [
            'host' => '203.0.113.10',
            'udp_port_start' => 15300,
            'ymbk_transport' => 'faketcp',
            'streams_tcp' => true,
        ];
        self::assertNull(YamabikoService::buildMihomoTsubasaProxy($faketcpServer, $peer, 'FTCP'));

        $autoServer = (object) [
            'host' => '203.0.113.10',
            'udp_port_start' => 15300,
            'ymbk_transport' => 'faketcp-auto',
            'streams_tcp' => true,
        ];
        self::assertIsArray(YamabikoService::buildMihomoTsubasaProxy($autoServer, $peer, 'AUTO'));

        $noStreamsServer = (object) [
            'host' => '203.0.113.10',
            'udp_port_start' => 15300,
            'ymbk_transport' => 'udp',
            'streams_tcp' => false,
        ];
        self::assertNull(YamabikoService::buildMihomoTsubasaProxy($noStreamsServer, $peer, 'NOST'));

        $now = time();
        $uid = DB::table('v2_user')->insertGetId([
            'email' => 'mihomo-test@example.com',
            'password' => 'hashed',
            'uuid' => '00000000-0000-0000-0000-000000000099',
            'token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'group_id' => 99,
            'transfer_enable' => 10737418240,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'expired_at' => $now + 86400,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $user = DB::table('v2_user')->where('id', $uid)->first();

        $sid = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
            'name' => 'mh-srv',
            'host' => '[2a06:9801:3541::1]',
            'sync_token' => 'tok_mh_test_1234567890',
            'udp_port_start' => 38524,
            'udp_port_end' => 38534,
            'tun_addr' => '10.9.0.1/24',
            'look_mode' => 'quic',
            'look_name' => 'www.bing.com',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Two enabled yamabiko nodes with identical name (should deduplicate), plus skipped faketcp & kcp nodes.
        DB::table('v2_onenew_yamabiko_nodes')->insert([
            [
                'name' => 'Dup-Node',
                'channel' => 'yamabiko',
                'server_id' => $sid,
                'group_ids' => json_encode([99]),
                'host' => '127.0.0.1',
                'port' => 1091,
                'udp_port_start' => 38524,
                'udp_port_end' => 38534,
                'ymbk_transport' => 'udp',
                'look_mode' => 'quic',
                'look_name' => 'www.bing.com',
                'streams_tcp' => true,
                'enabled' => true,
                'sort' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Dup-Node',
                'channel' => 'yamabiko',
                'server_id' => $sid,
                'group_ids' => json_encode([99]),
                'host' => '127.0.0.1',
                'port' => 1092,
                'udp_port_start' => 38540,
                'udp_port_end' => 38550,
                'ymbk_transport' => 'udp',
                'look_mode' => 'quic',
                'look_name' => 'www.bing.com',
                'streams_tcp' => true,
                'enabled' => true,
                'sort' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Skip-FakeTCP',
                'channel' => 'yamabiko',
                'server_id' => $sid,
                'group_ids' => json_encode([99]),
                'host' => '127.0.0.1',
                'port' => 1093,
                'udp_port_start' => 38560,
                'udp_port_end' => 38570,
                'ymbk_transport' => 'faketcp',
                'look_mode' => 'quic',
                'look_name' => 'www.bing.com',
                'streams_tcp' => true,
                'enabled' => true,
                'sort' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Skip-KCP',
                'channel' => 'kcp',
                'server_id' => $sid,
                'group_ids' => json_encode([99]),
                'host' => '127.0.0.1',
                'port' => 1094,
                'udp_port_start' => 38580,
                'udp_port_end' => 38590,
                'ymbk_transport' => 'udp',
                'look_mode' => 'quic',
                'look_name' => 'www.bing.com',
                'streams_tcp' => true,
                'enabled' => true,
                'sort' => 4,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $yaml = YamabikoService::renderUserMihomoSubscription($user, 'sub.example.com');
        $parsed = \Symfony\Component\Yaml\Yaml::parse($yaml);
        self::assertIsArray($parsed);
        self::assertCount(2, $parsed['proxies']);
        $names = array_column($parsed['proxies'], 'name');
        self::assertSame(['Dup-Node', 'Dup-Node #2'], $names);
        self::assertSame('2a06:9801:3541::1', $parsed['proxies'][0]['server']);
        self::assertSame('tsubasa', $parsed['proxies'][0]['type']);
        self::assertNotEmpty($parsed['proxy-groups']);
        self::assertContains('DOMAIN,sub.example.com,DIRECT', $parsed['rules']);
    }

    public function test_user_node_scope_true_isolation_for_caddy_and_yamabiko(): void
    {
        $now = time();
        $scopedUid = DB::table('v2_user')->insertGetId([
            'email' => 'scoped@example.com',
            'password' => 'hashed',
            'uuid' => '00000000-0000-0000-0000-000000000101',
            'token' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'group_id' => 55,
            'transfer_enable' => 10737418240,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'expired_at' => $now + 86400,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $normalUid = DB::table('v2_user')->insertGetId([
            'email' => 'normal@example.com',
            'password' => 'hashed',
            'uuid' => '00000000-0000-0000-0000-000000000102',
            'token' => 'cccccccccccccccccccccccccccccccc',
            'group_id' => 55,
            'transfer_enable' => 10737418240,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'expired_at' => $now + 86400,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $caddyA = \App\Models\Server::create([
            'type' => 'vless',
            'name' => 'Caddy-A-Group55',
            'group_ids' => ['55'],
            'host' => '198.51.100.1',
            'port' => '443',
            'server_port' => 443,
            'rate' => 1,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 0],
            'show' => true,
            'enabled' => true,
            'sort' => 1,
        ]);
        $caddyB = \App\Models\Server::create([
            'type' => 'vless',
            'name' => 'Caddy-B-Group88',
            'group_ids' => ['88'],
            'host' => '198.51.100.2',
            'port' => '443',
            'server_port' => 443,
            'rate' => 1,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 0],
            'show' => true,
            'enabled' => true,
            'sort' => 2,
        ]);

        $sid = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
            'name' => 'scope-srv',
            'host' => '198.51.100.3',
            'sync_token' => 'tok_scope_test_1234567890',
            'udp_port_start' => 15300,
            'udp_port_end' => 15310,
            'tun_addr' => '10.9.0.1/24',
            'look_mode' => 'quic',
            'look_name' => 'www.bing.com',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ymbkAId = DB::table('v2_onenew_yamabiko_nodes')->insertGetId([
            'name' => 'Ymbk-A-Group55',
            'channel' => 'yamabiko',
            'server_id' => $sid,
            'group_ids' => json_encode([55]),
            'host' => '127.0.0.1',
            'port' => 1091,
            'udp_port_start' => 15300,
            'udp_port_end' => 15310,
            'enabled' => true,
            'sort' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ymbkBId = DB::table('v2_onenew_yamabiko_nodes')->insertGetId([
            'name' => 'Ymbk-B-Group88',
            'channel' => 'yamabiko',
            'server_id' => $sid,
            'group_ids' => json_encode([88]),
            'host' => '127.0.0.1',
            'port' => 1092,
            'udp_port_start' => 15320,
            'udp_port_end' => 15330,
            'enabled' => true,
            'sort' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $srv = DB::table('v2_onenew_yamabiko_servers')->where('id', $sid)->first();
        $ymbkA = DB::table('v2_onenew_yamabiko_nodes')->where('id', $ymbkAId)->first();
        $ymbkB = DB::table('v2_onenew_yamabiko_nodes')->where('id', $ymbkBId)->first();
        $scopedUser = \App\Models\User::findOrFail($scopedUid);

        // Enable strict whitelist allowing ONLY Caddy-B and Ymbk-B (both in group 88, NOT 55).
        \App\Onenew\Yamabiko\UserNodeScope::save($scopedUid, true, [$caddyB->id], [$ymbkBId]);

        $caddyList = \App\Services\ServerService::getAvailableServers($scopedUser);
        self::assertSame([$caddyB->id], array_column($caddyList, 'id'));

        $usersA = \App\Services\ServerService::getAvailableUsers($caddyA)->pluck('id')->all();
        $usersB = \App\Services\ServerService::getAvailableUsers($caddyB)->pluck('id')->all();
        self::assertContains($normalUid, $usersA);
        self::assertNotContains($scopedUid, $usersA);
        self::assertContains($scopedUid, $usersB);

        $ymbkList = YamabikoService::nodesForUser($scopedUser);
        self::assertSame([$ymbkBId], array_map(fn ($n) => (int) $n->id, $ymbkList));

        $tomlA = YamabikoService::renderPeersToml($srv, $now, null, $ymbkA)['toml'];
        $tomlB = YamabikoService::renderPeersToml($srv, $now, null, $ymbkB)['toml'];
        self::assertStringContainsString("[u{$normalUid}]", $tomlA);
        self::assertStringNotContainsString("[u{$scopedUid}]", $tomlA);
        self::assertStringContainsString("[u{$scopedUid}]", $tomlB);

        $meterA = array_column(YamabikoService::buildNodeMeterUsers($ymbkA), 'user_id');
        $meterB = array_column(YamabikoService::buildNodeMeterUsers($ymbkB), 'user_id');
        self::assertNotContains($scopedUid, $meterA);
        self::assertContains($scopedUid, $meterB);

        // Yamabiko-only whitelist (0 Caddy nodes allowed).
        \App\Onenew\Yamabiko\UserNodeScope::save($scopedUid, true, [], [$ymbkBId]);
        self::assertSame([], \App\Services\ServerService::getAvailableServers($scopedUser));
        self::assertNotContains($scopedUid, \App\Services\ServerService::getAvailableUsers($caddyB)->pluck('id')->all());

        // Disable whitelist -> reverts cleanly to permission group 55.
        \App\Onenew\Yamabiko\UserNodeScope::save($scopedUid, false, [], []);
        self::assertSame([$caddyA->id], array_column(\App\Services\ServerService::getAvailableServers($scopedUser), 'id'));
        self::assertSame([$ymbkAId], array_map(fn ($n) => (int) $n->id, YamabikoService::nodesForUser($scopedUser)));
    }

    public function test_tsubasa_landing_bridge_toml_manifest_install_and_node_config(): void
    {
        $now = time();
        $machine = \App\Models\ServerMachine::create([
            'name' => 'BridgeMachine',
            'token' => bin2hex(random_bytes(16)),
            'is_active' => true,
        ]);
        $srvId = DB::table('v2_onenew_yamabiko_servers')->insertGetId([
            'name' => 'BridgeSrv',
            'host' => 'entry.example',
            'udp_port_start' => 15300,
            'udp_port_end' => 15331,
            'tun_addr' => '10.90.0.1/24',
            'look_mode' => 'quic',
            'look_name' => 'www.dell.com',
            'sync_token' => bin2hex(random_bytes(24)),
            'machine_id' => $machine->id,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $srv = DB::table('v2_onenew_yamabiko_servers')->where('id', $srvId)->first();

        $link = 'tsubasa://p%24ss%22w0rd@exit.example:15300?look=quic&sni=www.dell.com&paths=5&hop=45s&max-rate=120M&fec-target=0.05&streams=1&udp=1';
        $variant = [
            'tag' => 'landing',
            'protocol' => 'tsubasa',
            'settings' => [
                'server' => 'exit.example',
                'server_port' => 15300,
                'password' => 'p$ss"w0rd',
                'transport' => 'udp',
                'look' => 'quic',
                'sni' => 'www.dell.com',
                'paths' => 5,
                'hop' => '45s',
                'max_rate' => '120M',
                'fec_target' => 0.05,
                'streams_tcp' => true,
                'streams_udp' => true,
            ],
        ];
        $payload = ['link' => $link, 'variants' => ['singbox' => $variant, 'xray' => $variant, 'xray-caddy' => $variant]];
        $lidY = DB::table('onenew_landings')->insertGetId([
            'name' => 'TS-Y',
            'enabled' => true,
            'sort' => 0,
            'version' => 1,
            'link_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $lidC = DB::table('onenew_landings')->insertGetId([
            'name' => 'TS-C',
            'enabled' => true,
            'sort' => 1,
            'version' => 1,
            'link_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $lidUnused = DB::table('onenew_landings')->insertGetId([
            'name' => 'TS-Unused',
            'enabled' => true,
            'sort' => 2,
            'version' => 1,
            'link_ciphertext' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // TOML uses legacy password + exits (required by yamabiko v314.67 runSocksMode) and places extended keys at top-level.
        $toml = \App\Onenew\LandingLibrary\TsubasaBridge::renderBridgeToml($lidY, $payload);
        $portY = \App\Onenew\LandingLibrary\TsubasaBridge::portForLanding($lidY);
        self::assertStringNotContainsString('nodes =', $toml);
        self::assertStringContainsString('password = "p$ss\\"w0rd"', $toml);
        self::assertStringContainsString("exits = [\"landing-{$lidY}=exit.example:15300\"]", $toml);
        self::assertStringContainsString('transport = "udp"', $toml);
        self::assertStringContainsString("socks-listen = \"127.0.0.1:{$portY}\"", $toml);
        self::assertStringContainsString('paths = 5', $toml);
        self::assertStringContainsString('hop = "45s"', $toml);
        self::assertStringContainsString('max-rate = "120M"', $toml);
        self::assertStringContainsString('target = 0.05', $toml);
        self::assertStringContainsString('look = "quic"', $toml);
        self::assertStringContainsString('look-name = "www.dell.com"', $toml);
        self::assertStringContainsString("[obfs]\nenabled = false", $toml);
        self::assertStringContainsString('udp = true', $toml);

        // obfs=tls + network address ip=10.9.0.0/24 normalizes to usable host 10.9.0.2/24 and enables [obfs] prefix="tls".
        $obfsPayload = [
            'link' => 'tsubasa://secret@exit.example:59037?obfs=tls&ip=10.9.0.0%2F24',
            'variants' => ['singbox' => [
                'tag' => 'landing',
                'protocol' => 'tsubasa',
                'settings' => [
                    'server' => 'exit.example',
                    'server_port' => 59037,
                    'password' => 'secret',
                    'transport' => 'udp',
                    'obfs' => 'tls',
                    'ip' => '10.9.0.0/24',
                ],
            ]],
        ];
        $obfsToml = \App\Onenew\LandingLibrary\TsubasaBridge::renderBridgeToml(69, $obfsPayload);
        self::assertStringContainsString('tun-addr = "10.9.0.2/24"', $obfsToml);
        self::assertStringContainsString("[obfs]\nenabled = true\nprefix = \"tls\"", $obfsToml);
        self::assertStringNotContainsString('look =', $obfsToml);

        // Bind $lidY to Yamabiko node and $lidC to linked Caddy node.
        $nid = DB::table('v2_onenew_yamabiko_nodes')->insertGetId([
            'server_id' => $srvId,
            'name' => 'YmbkNode',
            'channel' => 'yamabiko',
            'host' => '127.0.0.1',
            'port' => 1091,
            'udp_port_start' => 15300,
            'udp_port_end' => 15331,
            'landing_enabled' => true,
            'landing_id' => $lidY,
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ymbkNode = DB::table('v2_onenew_yamabiko_nodes')->where('id', $nid)->first();
        $caddyNode = \App\Models\Server::create([
            'name' => 'CaddyBridge',
            'type' => 'vless',
            'host' => 'entry.example',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
            'machine_id' => $machine->id,
            'group_ids' => [],
            'enabled' => true,
        ]);
        \App\Services\ServerService::updateMetrics($caddyNode, ['kernel_type' => 'singbox', 'onenew_runtime' => true]);
        $caddyNode->onenew_landing_bindings = [['landing_id' => $lidC, 'global' => true, 'domains' => []]];
        $caddyNode->save();

        // buildNodeLandingSingboxConfig emits loopback SOCKS5 outbound.
        $sbCfg = YamabikoService::buildNodeLandingSingboxConfig($ymbkNode, 12351);
        self::assertNotNull($sbCfg);
        $landingOut = collect($sbCfg['outbounds'])->firstWhere('tag', 'landing');
        self::assertSame('socks', $landingOut['type']);
        self::assertSame('127.0.0.1', $landingOut['server']);
        self::assertSame($portY, $landingOut['server_port']);

        // Manifest v=1 (default) omits bridges for v6 VPS backwards compatibility; v=2 includes both.
        $mV1 = YamabikoService::buildServerSyncManifest($srv, 'https://panel.example', false);
        self::assertCount(1, $mV1);
        $mV2 = YamabikoService::buildServerSyncManifest($srv, 'https://panel.example', true);
        $bridgeIds = array_column(array_filter($mV2, fn ($item) => $item['channel'] === 'tsubasa-bridge'), 'id');
        self::assertSame(['bridge-' . $lidY, 'bridge-' . $lidC], array_values($bridgeIds));

        // Node install script embeds inline bridge block BEFORE sing-box-ymbk and upgrades to v7.
        $nodeScript = YamabikoService::renderNodeServerInstallScript($srv, $ymbkNode, 'https://panel.example');
        $bridgePos = strpos($nodeScript, "landing-bridge-{$lidY}.toml");
        $singboxPos = strpos($nodeScript, "landing-node-{$nid}.json");
        self::assertNotFalse($bridgePos);
        self::assertNotFalse($singboxPos);
        self::assertLessThan($singboxPos, $bridgePos);
        self::assertStringContainsString('ymbk-server-sync-v7', $nodeScript);

        // Endpoint auth + referenced-only enforcement.
        $this->get("/api/onenew/yamabiko/server/{$srvId}/tsubasa-bridge/{$lidY}/install.sh")->assertStatus(403);
        $this->withToken($srv->sync_token)
            ->get("/api/onenew/yamabiko/server/{$srvId}/tsubasa-bridge/{$lidUnused}/install.sh")
            ->assertStatus(404);
        $resp = $this->withToken($srv->sync_token)
            ->get("/api/onenew/yamabiko/server/{$srvId}/tsubasa-bridge/{$lidC}/install.sh");
        $resp->assertOk();
        $body = $resp->getContent();
        self::assertStringContainsString('/usr/local/bin/yamabiko-bridge -check', $body);
        self::assertStringContainsString(\App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_AMD64_SHA256, $body);
        self::assertStringContainsString("tsubasa-landing-bridge-{$lidC}.service", $body);
        self::assertStringContainsString("<<'EOF_BR_TOML'", $body);
    }

    public function test_check_traffic_exceeded_kicks_newly_expired_and_traffic_fallback_users(): void
    {
        $now = time();
        $groupId = 77;
        $caddyGroup = \App\Models\Server::create([
            'type' => 'vless',
            'name' => 'CaddyGrp',
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'group_ids' => [(string) $groupId],
            'rate' => 1,
            'show' => 1,
        ]);
        $caddyScoped = \App\Models\Server::create([
            'type' => 'vless',
            'name' => 'CaddyScoped',
            'host' => '127.0.0.2',
            'port' => 443,
            'server_port' => 443,
            'group_ids' => [],
            'rate' => 1,
            'show' => 1,
        ]);

        \Illuminate\Support\Facades\Cache::put("node_ws_alive:{$caddyGroup->id}", true, 600);
        \Illuminate\Support\Facades\Cache::put("node_ws_alive:{$caddyScoped->id}", true, 600);
        \Illuminate\Support\Facades\Cache::forget('onenew:expiry_kick_watermark');

        // User A: newly expired within window, still has traffic left, has scoped Caddy node.
        $uA = DB::table('v2_user')->insertGetId([
            'email' => 'exp-proactive@example.test',
            'password' => 'x',
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => $groupId,
            'transfer_enable' => 1000000,
            'u' => 100,
            'd' => 100,
            'banned' => 0,
            'expired_at' => $now - 30,
            'created_at' => $now - 3600,
            'updated_at' => $now - 30,
        ]);
        \App\Onenew\Yamabiko\UserNodeScope::save($uA, true, [$caddyScoped->id], []);

        // User B: expired > 24h ago (outside proactive window), still sending traffic (Redis pending_check).
        $uB = DB::table('v2_user')->insertGetId([
            'email' => 'exp-fallback@example.test',
            'password' => 'x',
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => $groupId,
            'transfer_enable' => 1000000,
            'u' => 100,
            'd' => 100,
            'banned' => 0,
            'expired_at' => $now - 172800,
            'created_at' => $now - 200000,
            'updated_at' => $now - 172800,
        ]);
        $pushed = [];
        \Illuminate\Support\Facades\Redis::shouldReceive('scard')->with('traffic:pending_check')->andReturn(1, 0);
        \Illuminate\Support\Facades\Redis::shouldReceive('spop')->with('traffic:pending_check', 1)->andReturn([(string) $uB]);
        \Illuminate\Support\Facades\Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $payload) use (&$pushed) {
            if ($channel === 'node:push') {
                $pushed[] = json_decode($payload, true);
            }
            return 1;
        });

        // First run: kicks both User A (proactive) and User B (fallback).
        $this->artisan('check:traffic-exceeded')->assertExitCode(0);
        $removedByNode = [];
        foreach ($pushed as $msg) {
            if (($msg['event'] ?? '') === 'sync.user.delta' && ($msg['data']['action'] ?? '') === 'remove') {
                $nid = (int) ($msg['node_id'] ?? 0);
                foreach ($msg['data']['users'] ?? [] as $row) {
                    $removedByNode[$nid][] = (int) ($row['id'] ?? 0);
                }
            }
        }
        self::assertContains($uA, $removedByNode[$caddyGroup->id] ?? []);
        self::assertContains($uA, $removedByNode[$caddyScoped->id] ?? []);
        self::assertContains($uB, $removedByNode[$caddyGroup->id] ?? []);
        self::assertNotNull(\Illuminate\Support\Facades\Cache::get('onenew:expiry_kick_watermark'));

        // Second run: User A is already kicked for this expired_at timestamp -> no duplicate push.
        $pushed = [];
        $this->artisan('check:traffic-exceeded')->assertExitCode(0);
        self::assertEmpty($pushed);
    }
}
