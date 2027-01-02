<?php

namespace App\Onenew\Yamabiko;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

final class YamabikoService
{
    public const DEFAULT_TSUBASA_VERSION = 'v314.75-p250';
    public const DEFAULT_TSUBASA_RELEASE_BASE = 'https://github.com/chinahch/onenew/releases/download/tsubasa-tun-v314.75-p250';
    public const DEFAULT_TSUBASA_AMD64_SHA256 = '3fd988b674f7a4dc06fb2d16aa7ba9eda92c4a15a9769f8cead19f9c2367a4a6';
    public const DEFAULT_TSUBASA_ARM64_SHA256 = '97433db76544766ce977e7a7552138b022332f9d099e0b554cdaed0b45f10e7b';
    public const DEFAULT_CLIENT_ZIP_URL = 'https://github.com/AFK-in-RL/yamabiko/releases/download/v314.75/yamabiko-314.75-windows-amd64.zip';
    public const DEFAULT_SINGBOX_VERSION = 'v1.12.12';
    public const DEFAULT_METER_VERSION = '1.4.1';
    public const DEFAULT_METER_AMD64_URL = 'https://github.com/chinahch/onenew/releases/download/ymbk-meter-v1.4.1/ymbk-meter-linux-amd64';
    public const DEFAULT_METER_ARM64_URL = 'https://github.com/chinahch/onenew/releases/download/ymbk-meter-v1.4.1/ymbk-meter-linux-arm64';
    public const DEFAULT_METER_AMD64_SHA256 = '0ab5323784dfd195ab4e92d9c0ba87029b654d6604443ab2eb9777ec2dd66a00';
    public const DEFAULT_METER_ARM64_SHA256 = 'fab450b24ac8662a5cb0b96439a642899ede2cbc139eeabb68519aaf5ca6ad9f';
    public const MAX_PEERS_PER_NODE = 250;
    public const DEFAULT_LOOK_SITE = 'www.dell.com:443';
    public const DEFAULT_LOOK_NAME = 'www.dell.com';
    public const LOOK_SITE_PRESETS = [
        'www.dell.com',
        'www.maersk.com',
        'www.swarovski.com',
        'www.trivago.com',
        'www.bing.com',
        'www.intel.com',
    ];
    public const LANDING_REDIRECT_PORT = 12345;
    public const DEFAULT_ROUTE_REMARKS = ['新闻', '敏感', 'BT'];

    public static function bumpServerWantedRev(int $serverId): int
    {
        if ($serverId <= 0) {
            return 0;
        }
        $key = "onenew:ymbk:server_wanted_rev:{$serverId}";
        try {
            Cache::add($key, 0, 86400 * 30);
            $rev = (int) Cache::increment($key);
            if ($rev > 0) {
                return $rev;
            }
        } catch (\Throwable) {
        }
        $rev = (int) time();
        try {
            Cache::put($key, $rev, 86400 * 30);
        } catch (\Throwable) {
        }
        return $rev;
    }

    public static function notifyServerSync(int $serverId, ?int $nodeId = null, string $reason = 'updated'): int
    {
        if ($serverId <= 0) {
            return 0;
        }
        $rev = self::bumpServerWantedRev($serverId);
        try {
            Redis::publish('node:push', json_encode([
                'ymbk_server_id' => $serverId,
                'event' => 'ymbk.sync',
                'data' => [
                    'server_id' => $serverId,
                    'node_id' => (int) ($nodeId ?? 0),
                    'reason' => $reason,
                    'rev' => $rev,
                ],
            ]));
        } catch (\Throwable) {
        }
        return $rev;
    }

    public static function notifyServerPeers(int $serverId, ?int $nodeId = null): int
    {
        if ($serverId <= 0) {
            return 0;
        }
        $rev = self::bumpServerWantedRev($serverId);
        try {
            Redis::publish('node:push', json_encode([
                'ymbk_server_id' => $serverId,
                'event' => 'ymbk.peers',
                'data' => [
                    'server_id' => $serverId,
                    'node_id' => (int) ($nodeId ?? 0),
                    'rev' => $rev,
                ],
            ]));
        } catch (\Throwable) {
        }
        return $rev;
    }

    public static function notifyLandingUpdated(int $landingId): void
    {
        if ($landingId <= 0) {
            return;
        }
        try {
            $serverIds = [];
            $rows = DB::table('v2_onenew_yamabiko_nodes')
                ->whereNull('alias_of')
                ->where('enabled', true)
                ->get(['id', 'server_id', 'landing_id', 'landing_backup_id', 'landing_rules']);
            foreach ($rows as $r) {
                $hit = ((int) ($r->landing_id ?? 0) === $landingId)
                    || ((int) ($r->landing_backup_id ?? 0) === $landingId);
                if (!$hit && !empty($r->landing_rules)) {
                    foreach (self::parseLandingRules($r->landing_rules) as $rule) {
                        if ((int) ($rule['landing_id'] ?? 0) === $landingId
                            || (int) ($rule['backup_landing_id'] ?? 0) === $landingId) {
                            $hit = true;
                            break;
                        }
                    }
                }
                if ($hit) {
                    $serverIds[(int) $r->server_id] = true;
                }
            }
            if (Schema::hasTable('v2_server') && Schema::hasColumn('v2_server', 'onenew_landing_bindings')) {
                $machineIds = [];
                foreach (\App\Onenew\LandingLibrary\Library::references($landingId) as $caddyNode) {
                    if (!empty($caddyNode->machine_id)) {
                        $machineIds[(int) $caddyNode->machine_id] = true;
                    }
                }
                if ($machineIds) {
                    $linked = DB::table('v2_onenew_yamabiko_servers')
                        ->where('enabled', true)
                        ->whereIn('machine_id', array_keys($machineIds))
                        ->pluck('id');
                    foreach ($linked as $sid) {
                        $serverIds[(int) $sid] = true;
                    }
                }
            }
            foreach (array_keys($serverIds) as $sid) {
                self::notifyServerSync($sid, null, 'landing_updated');
            }
        } catch (\Throwable) {
        }
    }

    public static function notifyMachineLandingUpdated(int $machineId): void
    {
        if ($machineId <= 0) {
            return;
        }
        try {
            if (!Schema::hasTable('v2_onenew_yamabiko_servers')) {
                return;
            }
            $sids = DB::table('v2_onenew_yamabiko_servers')
                ->where('enabled', true)
                ->where('machine_id', $machineId)
                ->pluck('id');
            foreach ($sids as $sid) {
                self::notifyServerSync((int) $sid, null, 'landing_updated');
            }
        } catch (\Throwable) {
        }
    }

    public static function notifyRouteUpdated(int $routeId): void
    {
        if ($routeId <= 0) {
            return;
        }
        try {
            if (!Schema::hasTable('v2_onenew_yamabiko_nodes') || !Schema::hasColumn('v2_onenew_yamabiko_nodes', 'route_ids')) {
                return;
            }
            $rows = DB::table('v2_onenew_yamabiko_nodes')
                ->whereNull('alias_of')
                ->where('enabled', true)
                ->get(['id', 'server_id', 'route_ids']);
            $serverIds = [];
            foreach ($rows as $r) {
                if (in_array($routeId, self::parseRouteIds($r->route_ids ?? null), true)) {
                    $serverIds[(int) $r->server_id] = true;
                }
            }
            foreach (array_keys($serverIds) as $sid) {
                self::notifyServerSync($sid, null, 'route_updated');
            }
        } catch (\Throwable) {
        }
    }

    public static function renderServerWsDaemonBlock(int $sid): string
    {
        $unit = "ymbk-server-{$sid}-ws";
        $curlCfg = "/etc/ymbk-server/server-{$sid}.curl";
        $syncCmd = "/usr/local/bin/ymbk-server-{$sid}-sync.sh";
        return <<<WSBLK
if [ -f "{$curlCfg}" ] && [ -x "{$syncCmd}" ] && [ -x /usr/local/bin/ymbk-meter ]; then
  _WS_HELP=\$(/usr/local/bin/ymbk-meter -h 2>&1 || true)
  case "\$_WS_HELP" in
    *-ws-sync*)
      WS_UNIT_CHANGED=0
      if [ "\$INIT_SYS" = "systemd" ]; then
        TMP_WSU=\$(mktemp)
        cat > "\$TMP_WSU" <<'EOF_WSU'
[Unit]
Description=Yamabiko instant push sync daemon ({$sid})
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
UMask=0077
KillMode=process
Environment="GOMEMLIMIT=24MiB"
MemoryMax=64M
ExecStart=/usr/local/bin/ymbk-meter -ws-sync -curl-cfg {$curlCfg} -sync-cmd {$syncCmd}
StandardOutput=null
StandardError=null
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF_WSU
        if [ ! -f /etc/systemd/system/{$unit}.service ] || ! cmp -s "\$TMP_WSU" /etc/systemd/system/{$unit}.service; then
          install -m 0600 "\$TMP_WSU" /etc/systemd/system/{$unit}.service
          WS_UNIT_CHANGED=1
        fi
        rm -f "\$TMP_WSU"
        if [ "\$WS_UNIT_CHANGED" = "1" ]; then
          systemctl daemon-reload
        fi
        WS_STALE=0
        WS_PID=\$(systemctl show -p MainPID --value {$unit}.service 2>/dev/null || echo "")
        if [ -n "\$WS_PID" ] && [ "\$WS_PID" != "0" ] && [ -e "/proc/\$WS_PID/exe" ]; then
          WS_EXE=\$(readlink "/proc/\$WS_PID/exe" 2>/dev/null || echo "")
          case "\$WS_EXE" in
            *" (deleted)") WS_STALE=1 ;;
          esac
          if [ "\$WS_STALE" = "0" ] && ! cmp -s "/proc/\$WS_PID/exe" /usr/local/bin/ymbk-meter 2>/dev/null; then
            WS_STALE=1
          fi
        fi
        if [ "\$WS_UNIT_CHANGED" = "1" ] || [ "\$WS_STALE" = "1" ] || ! systemctl is-active --quiet {$unit}.service; then
          systemctl enable {$unit}.service >/dev/null 2>&1 || true
          systemctl restart --no-block {$unit}.service >/dev/null 2>&1 || true
        fi
      elif [ "\$INIT_SYS" = "openrc" ]; then
        TMP_WSR=\$(mktemp)
        cat > "\$TMP_WSR" <<'EOF_WSR'
#!/sbin/openrc-run
name="{$unit}"
description="Yamabiko instant push sync daemon ({$sid})"
command="/usr/local/bin/ymbk-meter"
command_args="-ws-sync -curl-cfg {$curlCfg} -sync-cmd {$syncCmd}"
command_background="yes"
pidfile="/run/\${RC_SVCNAME}.pid"
output_log="/dev/null"
error_log="/dev/null"
export GOMEMLIMIT="24MiB"
depend() { need net; }
EOF_WSR
        if [ ! -f /etc/init.d/{$unit} ] || ! cmp -s "\$TMP_WSR" /etc/init.d/{$unit}; then
          install -m 0700 "\$TMP_WSR" /etc/init.d/{$unit}
          WS_UNIT_CHANGED=1
        fi
        rm -f "\$TMP_WSR"
        rc-update add {$unit} default >/dev/null 2>&1 || true
        WS_STALE=0
        WS_PID=""
        if [ -f /run/{$unit}.pid ]; then
          WS_PID=\$(cat /run/{$unit}.pid 2>/dev/null || echo "")
          if [ -n "\$WS_PID" ] && [ -e "/proc/\$WS_PID/exe" ]; then
            WS_EXE=\$(readlink "/proc/\$WS_PID/exe" 2>/dev/null || echo "")
            case "\$WS_EXE" in
              *" (deleted)") WS_STALE=1 ;;
            esac
            if [ "\$WS_STALE" = "0" ] && ! cmp -s "/proc/\$WS_PID/exe" /usr/local/bin/ymbk-meter 2>/dev/null; then
              WS_STALE=1
            fi
          fi
        fi
        if [ "\$WS_UNIT_CHANGED" = "1" ] || [ "\$WS_STALE" = "1" ] || [ -z "\$WS_PID" ] || ! kill -0 "\$WS_PID" 2>/dev/null; then
          (rc-service {$unit} restart >/dev/null 2>&1 &)
        fi
      fi
      ;;
  esac
fi
WSBLK;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bitsStr] = array_pad(explode('/', $cidr, 2), 2, '');
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = (int) $bitsStr;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            return (ord($ipBin[$bytes]) & $mask) === (ord($subBin[$bytes]) & $mask);
        }
        return true;
    }

    public static function isLoopbackLookSite(string $lookSite): bool
    {
        $raw = trim($lookSite);
        if ($raw === '') {
            return false;
        }
        if (str_contains($raw, '@')) {
            [, $raw] = explode('@', $raw, 2);
            $raw = trim($raw);
        }
        if (str_starts_with($raw, '[')) {
            $end = strpos($raw, ']');
            $host = $end !== false ? substr($raw, 1, $end - 1) : trim($raw, '[]');
        } elseif (substr_count($raw, ':') === 1) {
            $host = explode(':', $raw, 2)[0];
        } else {
            $host = $raw;
        }
        $host = rtrim(strtolower(trim($host)), '.');
        return in_array($host, ['127.0.0.1', '::1', 'localhost'], true);
    }

    /**
     * Reject known multi-tenant shared CDN domains/IPs (Cloudflare, Fastly, CloudFront)
     * as -look-site to prevent ProxyIP traffic abuse. Returns a Chinese error string or null.
     */
    public static function checkSharedCdnLookSite(string $lookSite): ?string
    {
        $raw = trim($lookSite);
        if ($raw === '') {
            return null;
        }
        $candidates = [];
        if (str_contains($raw, '@')) {
            [$sniPart, $dialPart] = explode('@', $raw, 2);
            $candidates[] = trim($sniPart);
            $candidates[] = trim($dialPart);
        } else {
            $candidates[] = $raw;
        }
        foreach ($candidates as $cand) {
            $err = self::checkSingleSharedCdnHost($cand);
            if ($err !== null) {
                return $err;
            }
        }
        return null;
    }

    private static function checkSingleSharedCdnHost(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, '[')) {
            $end = strpos($raw, ']');
            $host = $end !== false ? substr($raw, 1, $end - 1) : trim($raw, '[]');
        } elseif (substr_count($raw, ':') === 1) {
            $host = explode(':', $raw, 2)[0];
        } else {
            $host = $raw;
        }
        $host = rtrim(strtolower(trim($host)), '.');
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return null;
        }

        $suffixes = [
            'Cloudflare' => ['cloudflare.com', 'cloudflare.net', 'workers.dev', 'pages.dev', 'jsdelivr.net'],
            'Fastly' => ['fastly.com', 'fastly.net', 'fastlylb.net', 'mozilla.org'],
            'CloudFront' => ['cloudfront.net', 'figma.com'],
        ];
        foreach ($suffixes as $provider => $domains) {
            foreach ($domains as $d) {
                if ($host === $d || str_ends_with($host, '.' . $d)) {
                    return "伪装回落站点 {$host} 属于 {$provider} 共享 CDN，存在被扫描器当成免费 ProxyIP 滥用封机的风险，请更换为非共享 CDN 站点或自建 HTTPS 站（如 www.bing.com:443 / www.intel.com:443 / www.dell.com:443）";
                }
            }
        }

        $cidrs = [
            'Cloudflare' => [
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
            ],
            'Fastly' => [
                '23.235.32.0/20', '43.249.72.0/22', '103.244.50.0/24', '103.245.222.0/23',
                '103.245.224.0/24', '104.156.80.0/20', '140.248.64.0/18', '140.248.128.0/17',
                '146.75.0.0/17', '151.101.0.0/16', '157.52.64.0/18', '167.82.0.0/17',
                '167.82.128.0/20', '167.82.160.0/20', '167.82.224.0/20', '172.111.64.0/18',
                '185.31.16.0/22', '199.27.72.0/21', '199.232.0.0/16',
                '2a04:4e40::/32', '2a04:4e42::/32',
            ],
            'CloudFront' => [
                '13.32.0.0/15', '13.35.0.0/16', '13.224.0.0/14', '13.249.0.0/16',
                '18.64.0.0/14', '18.154.0.0/15', '18.160.0.0/15', '18.164.0.0/14',
                '18.172.0.0/15', '18.238.0.0/15', '18.244.0.0/15', '52.84.0.0/15',
                '54.182.0.0/16', '54.192.0.0/16', '54.230.0.0/16', '54.239.128.0/18',
                '54.239.192.0/19', '64.252.64.0/18', '64.252.128.0/18', '65.8.0.0/14',
                '70.132.0.0/18', '71.152.0.0/17', '99.84.0.0/16', '99.86.0.0/16',
                '108.138.0.0/15', '108.156.0.0/14', '116.129.226.0/25', '120.52.22.96/27',
                '120.52.39.128/27', '120.52.153.192/26', '130.176.0.0/16', '143.204.0.0/16',
                '144.220.0.0/16', '204.246.164.0/22', '204.246.168.0/22', '204.246.174.0/23',
                '204.246.176.0/20', '205.251.192.0/19', '205.251.249.0/24', '205.251.250.0/23',
                '205.251.252.0/23', '205.251.254.0/24', '216.137.32.0/19',
            ],
        ];

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $host;
        } else {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }
        foreach ($ips as $ip) {
            foreach ($cidrs as $provider => $ranges) {
                foreach ($ranges as $cidr) {
                    if (self::ipInCidr($ip, $cidr)) {
                        return "伪装回落站点 {$host}（解析至 {$ip}）位于 {$provider} 共享 CDN 网段（{$cidr}），存在被扫描器当成免费 ProxyIP 滥用封机的风险，请更换为非共享 CDN 站点或自建 HTTPS 站";
                    }
                }
            }
        }
        return null;
    }

    public static function isPrimaryYamabikoNode(object $node): bool
    {
        if ((string) ($node->channel ?? 'yamabiko') === 'kcp' || !empty($node->alias_of)) {
            return false;
        }
        $serverId = (int) ($node->server_id ?? 0);
        if ($serverId <= 0) {
            return true;
        }
        $firstId = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', $serverId)
            ->where('enabled', true)
            ->whereNull('alias_of')
            ->where('channel', '!=', 'kcp')
            ->orderBy('id')
            ->value('id');
        return $firstId !== null && (int) $firstId === (int) $node->id;
    }

    public static function nodeTunAddr(object $server, object $node): string
    {
        if (self::isPrimaryYamabikoNode($node)) {
            $base = trim((string) ($server->tun_addr ?? ''));
            return $base !== '' ? $base : '10.9.0.1/24';
        }
        $nid = (int) $node->id;
        $octet = 9 + ($nid % 200);
        if ($octet === 9) {
            $octet = 210;
        }
        return "10.{$octet}.0.1/24";
    }

    public static function meterHostForNode(object $node, ?object $server = null): string
    {
        if ((string) $node->channel === 'kcp') {
            return '127.0.0.1';
        }
        if ($server !== null) {
            return explode('/', self::nodeTunAddr($server, $node), 2)[0] ?: '10.9.0.1';
        }
        $nid = (int) $node->id;
        return '10.' . (9 + ($nid % 240)) . '.0.1';
    }

    public static function meterPortForNode(int $nodeId): int
    {
        return 18000 + ($nodeId % 1000);
    }

    public static function meterPasswordForUser(object $node, object $user): string
    {
        $secret = (string) ($user->token ?? '') . '|' . (string) ($user->uuid ?? '');
        return substr(hash_hmac('sha256', 'ymbk-meter:' . (int) $node->id . ':' . (int) $user->id, $secret), 0, 24);
    }

    /**
     * @return array<int, array{user_id: int, username: string, password: string}>
     */
    public static function buildNodeMeterUsers(object $node): array
    {
        $srvStub = (object) ['id' => (int) ($node->server_id ?? 0)];
        $rows = self::activeUsersForYamabikoTarget($srvStub, $node, time());
        $out = [];
        foreach ($rows as $u) {
            $out[] = [
                'user_id' => (int) $u->id,
                'username' => 'u' . (int) $u->id,
                'password' => self::meterPasswordForUser($node, $u),
            ];
        }
        return $out;
    }

    public static function renderNodeMeterBlock(object $server, object $node, string $panelUrl, int $upstreamPort = 0, bool $enableReport = true): string
    {
        $nid = (int) $node->id;
        $meterHost = self::meterHostForNode($node, $server);
        $meterPort = self::meterPortForNode($nid);
        $legacyUnit = "ymbk-meter-node-{$nid}.service";
        $legacyRcUnit = "ymbk-meter-node-{$nid}";
        $usersPath = "/etc/ymbk-meter/node-{$nid}-users.json";
        $reportFile = "/etc/ymbk-meter/node-{$nid}.report";
        $curlCfgPath = "/etc/ymbk-meter/node-{$nid}.curl";
        $nodeCfgPath = "/etc/ymbk-meter/nodes.d/node-{$nid}.json";
        $usersUrl = rtrim($panelUrl, '/') . "/api/onenew/yamabiko/node/{$nid}/meter-users.json";
        $reportUrl = rtrim($panelUrl, '/') . "/api/onenew/yamabiko/node/{$nid}/traffic?token=" . rawurlencode((string) $server->sync_token);
        $syncToken = (string) $server->sync_token;
        $prefVal = strtolower(trim((string) ($node->ip_prefer ?? '')));
        $ipPreferVal = ($prefVal === 'v4' || $prefVal === 'v6') ? $prefVal : '';
        $amd64Url = self::DEFAULT_METER_AMD64_URL;
        $arm64Url = self::DEFAULT_METER_ARM64_URL;
        $amd64Sha = self::DEFAULT_METER_AMD64_SHA256;
        $arm64Sha = self::DEFAULT_METER_ARM64_SHA256;
        $nodeCfg = [
            'id' => $nid,
            'listen' => "{$meterHost}:{$meterPort}",
            'users' => $usersPath,
            'report_interval' => 60,
            'half_close_timeout' => 60,
        ];
        if ($enableReport) {
            $nodeCfg['report_url_file'] = $reportFile;
        }
        if ($upstreamPort > 0) {
            $nodeCfg['upstream'] = "127.0.0.1:{$upstreamPort}";
        }
        if ($ipPreferVal !== '') {
            $nodeCfg['ip_prefer'] = $ipPreferVal;
        }
        $nodeCfgJson = json_encode($nodeCfg, JSON_UNESCAPED_SLASHES);
        $reportSetup = $enableReport
            ? "  cat > {$reportFile} <<'EOF_MRF'\n{$reportUrl}\nEOF_MRF\n  chmod 0600 {$reportFile}"
            : "  rm -f {$reportFile}";

        return <<<MBLK
METER_HAS_CFG() {
  local _b="\$1" _h _v
  [ -x "\$_b" ] || return 1
  _h=\$("\$_b" -h 2>&1 || true)
  case "\$_h" in
    *-config*)
      case "\$_h" in
        *-check*)
          case "\$_h" in
            *-tsubasa-report*)
              case "\$_h" in
                *-ws-sync*)
                  _v=\$("\$_b" -version 2>/dev/null || true)
                  case "\$_v" in
                    *"1.4.1"*) return 0 ;;
                  esac
                  ;;
              esac
              ;;
          esac
          ;;
      esac
      ;;
  esac
  return 1
}
METER_BIN_UPDATED=0
if ! METER_HAS_CFG /usr/local/bin/ymbk-meter; then
  echo "[meter] Downloading ymbk-meter v1.4.1..."
  M_ARCH=\$(uname -m)
  case "\$M_ARCH" in
    x86_64|amd64) M_URL="{$amd64Url}"; M_EXPECTED_SHA="{$amd64Sha}" ;;
    aarch64|arm64) M_URL="{$arm64Url}"; M_EXPECTED_SHA="{$arm64Sha}" ;;
    *) echo "[meter] ERROR: unsupported arch \$M_ARCH" >&2; exit 1 ;;
  esac
  if ! curl -fsSL --max-time 30 "\$M_URL" -o /usr/local/bin/ymbk-meter.tmp || [ ! -s /usr/local/bin/ymbk-meter.tmp ]; then
    rm -f /usr/local/bin/ymbk-meter.tmp
    echo "[meter] ERROR: download ymbk-meter failed; keeping previous service untouched" >&2
    exit 1
  fi
  if command -v sha256sum >/dev/null 2>&1; then
    ACTUAL_M_SHA=\$(sha256sum /usr/local/bin/ymbk-meter.tmp | awk '{print \$1}')
    if [ "\$ACTUAL_M_SHA" != "\$M_EXPECTED_SHA" ]; then
      rm -f /usr/local/bin/ymbk-meter.tmp
      echo "[meter] ERROR: ymbk-meter SHA-256 mismatch (got \$ACTUAL_M_SHA, want \$M_EXPECTED_SHA)" >&2
      exit 1
    fi
  fi
  chmod 0755 /usr/local/bin/ymbk-meter.tmp
  if ! METER_HAS_CFG /usr/local/bin/ymbk-meter.tmp; then
    rm -f /usr/local/bin/ymbk-meter.tmp
    echo "[meter] ERROR: downloaded ymbk-meter missing v1.4.1 -config/-check/-tsubasa-report/-ws-sync support" >&2
    exit 1
  fi
  mv -f /usr/local/bin/ymbk-meter.tmp /usr/local/bin/ymbk-meter
  METER_BIN_UPDATED=1
fi
if ! METER_HAS_CFG /usr/local/bin/ymbk-meter; then
  echo "[meter] ERROR: ymbk-meter v1.4.1+ not available" >&2
  exit 1
fi
mkdir -p /etc/ymbk-meter /etc/ymbk-meter/nodes.d
chmod 700 /etc/ymbk-meter /etc/ymbk-meter/nodes.d
cat > {$curlCfgPath}.tmp <<'EOF_MC'
url = "{$usersUrl}"
header = "Authorization: Bearer {$syncToken}"
EOF_MC
chmod 0600 {$curlCfgPath}.tmp && mv -f {$curlCfgPath}.tmp {$curlCfgPath}
{$reportSetup}
USERS_CHANGED=0
if curl -fsSL --max-time 20 -K {$curlCfgPath} -o {$usersPath}.tmp && [ -s {$usersPath}.tmp ]; then
  chmod 0600 {$usersPath}.tmp
  if [ ! -f {$usersPath} ] || ! cmp -s {$usersPath}.tmp {$usersPath}; then
    mv -f {$usersPath}.tmp {$usersPath}
    USERS_CHANGED=1
  else
    rm -f {$usersPath}.tmp
  fi
else
  rm -f {$usersPath}.tmp
  if [ ! -s {$usersPath} ]; then
    echo "[meter] ERROR: initial users fetch failed for node {$nid} and no cached users file exists" >&2
    exit 1
  fi
  echo "[meter] WARN: users fetch failed for node {$nid}; keeping existing {$usersPath}" >&2
fi

# Backup previous node config & legacy service state for rollback
PREV_NODE_CFG=""
if [ -f {$nodeCfgPath} ]; then
  PREV_NODE_CFG=\$(mktemp)
  cp -a {$nodeCfgPath} "\$PREV_NODE_CFG"
fi
HAD_LEGACY=0
LEGACY_WAS_ACTIVE=0
if [ "\$INIT_SYS" = "systemd" ]; then
  if [ -f /etc/systemd/system/{$legacyUnit} ]; then
    HAD_LEGACY=1
    if systemctl is-active --quiet {$legacyUnit}; then
      LEGACY_WAS_ACTIVE=1
    fi
  fi
else
  if [ -f /etc/init.d/{$legacyRcUnit} ]; then
    HAD_LEGACY=1
    if rc-service {$legacyRcUnit} status >/dev/null 2>&1; then
      LEGACY_WAS_ACTIVE=1
    fi
  fi
fi

METER_COMMITTED=0
METER_ROLLED_BACK=0
meter_rollback() {
  if [ "\${METER_ROLLED_BACK:-0}" = "1" ]; then
    exit 1
  fi
  METER_ROLLED_BACK=1
  trap - EXIT
  echo "[meter] ERROR: \$1; rolling back node {$nid}" >&2
  rm -f {$nodeCfgPath}.tmp 2>/dev/null || true
  if [ -n "\$PREV_NODE_CFG" ] && [ -f "\$PREV_NODE_CFG" ]; then
    cp -a "\$PREV_NODE_CFG" {$nodeCfgPath}
    chmod 0600 {$nodeCfgPath} 2>/dev/null || true
    rm -f "\$PREV_NODE_CFG"
  else
    rm -f {$nodeCfgPath}
  fi
  [ -x /usr/local/bin/ymbk-meter-rebuild-config.sh ] && /usr/local/bin/ymbk-meter-rebuild-config.sh || true
  if [ "\$HAD_LEGACY" = "1" ] && [ "\$LEGACY_WAS_ACTIVE" = "1" ]; then
    if [ "\$INIT_SYS" = "systemd" ]; then
      systemctl enable --now {$legacyUnit} >/dev/null 2>&1 || true
    else
      rc-service {$legacyRcUnit} start >/dev/null 2>&1 || true
    fi
  fi
  exit 1
}

# Shared users sync script (1 timer/cron per server for all nodes)
TMP_MSYNC=\$(mktemp)
cat > "\$TMP_MSYNC" <<'EOF_MSYNC'
#!/usr/bin/env bash
set -euo pipefail
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/ymbk-meter-sync.lock
  flock -n 9 || exit 0
fi
CHANGED=0
for CFG in /etc/ymbk-meter/node-*.curl; do
  [ -f "\$CFG" ] || continue
  BASE=\$(basename "\$CFG" .curl)
  OUT="/etc/ymbk-meter/\${BASE}-users.json"
  if curl -fsSL --max-time 15 -K "\$CFG" -o "\${OUT}.tmp" && [ -s "\${OUT}.tmp" ]; then
    chmod 0600 "\${OUT}.tmp"
    if [ ! -f "\$OUT" ] || ! cmp -s "\${OUT}.tmp" "\$OUT"; then
      mv -f "\${OUT}.tmp" "\$OUT"
      CHANGED=1
    else
      rm -f "\${OUT}.tmp"
    fi
  else
    rm -f "\${OUT}.tmp"
  fi
done
if [ "\$CHANGED" = "1" ]; then
  if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
    systemctl reload ymbk-meter.service 2>/dev/null || systemctl kill -s HUP ymbk-meter.service 2>/dev/null || true
  elif [ -f /run/ymbk-meter.pid ] && kill -0 "\$(cat /run/ymbk-meter.pid 2>/dev/null)" 2>/dev/null; then
    kill -HUP "\$(cat /run/ymbk-meter.pid)" 2>/dev/null || true
  fi
fi
EOF_MSYNC
chmod 0700 "\$TMP_MSYNC"
if [ ! -f /usr/local/bin/ymbk-meter-sync.sh ] || ! cmp -s "\$TMP_MSYNC" /usr/local/bin/ymbk-meter-sync.sh; then
  mv -f "\$TMP_MSYNC" /usr/local/bin/ymbk-meter-sync.sh
else
  rm -f "\$TMP_MSYNC"
fi

# Shared config builder & hot-reload helper (POSIX sh, validates before swapping)
TMP_MRB=\$(mktemp)
cat > "\$TMP_MRB" <<'EOF_MRB'
#!/usr/bin/env sh
set -eu
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/ymbk-meter-config.lock
  flock -x 9
fi
DIR="/etc/ymbk-meter"
NODES_DIR="\$DIR/nodes.d"
CFG="\$DIR/config.json"
mkdir -p "\$NODES_DIR"
COUNT=0
{
  printf '{"nodes":[\n'
  SEP=""
  for F in "\$NODES_DIR"/node-*.json; do
    [ -f "\$F" ] || continue
    printf '%s' "\$SEP"
    cat "\$F"
    printf '\n'
    SEP=","
    COUNT=\$((COUNT + 1))
  done
  printf ']}\n'
} > "\$CFG.tmp"
chmod 0600 "\$CFG.tmp"
if ! /usr/local/bin/ymbk-meter -config "\$CFG.tmp" -check >/dev/null 2>&1; then
  rm -f "\$CFG.tmp"
  echo "[meter] ERROR: generated config.json failed validation" >&2
  exit 1
fi
mv -f "\$CFG.tmp" "\$CFG"

if [ "\$COUNT" -eq 0 ]; then
  if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
    systemctl disable --now ymbk-meter.service ymbk-meter-sync.timer ymbk-meter-sync.service 2>/dev/null || true
  elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
    rc-service ymbk-meter stop 2>/dev/null || true
    rc-update del ymbk-meter default 2>/dev/null || true
  fi
  exit 0
fi

if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  if [ -f /etc/systemd/system/ymbk-meter.service ]; then
    if systemctl is-active --quiet ymbk-meter.service; then
      systemctl reload ymbk-meter.service 2>/dev/null || systemctl kill -s HUP ymbk-meter.service
    else
      systemctl enable --now ymbk-meter.service
    fi
  fi
elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
  if [ -f /etc/init.d/ymbk-meter ]; then
    if [ -f /run/ymbk-meter.pid ] && kill -0 "\$(cat /run/ymbk-meter.pid 2>/dev/null)" 2>/dev/null; then
      kill -HUP "\$(cat /run/ymbk-meter.pid)"
    else
      rc-service ymbk-meter restart
    fi
  fi
fi
EOF_MRB
chmod 0700 "\$TMP_MRB"
if [ ! -f /usr/local/bin/ymbk-meter-rebuild-config.sh ] || ! cmp -s "\$TMP_MRB" /usr/local/bin/ymbk-meter-rebuild-config.sh; then
  mv -f "\$TMP_MRB" /usr/local/bin/ymbk-meter-rebuild-config.sh
else
  rm -f "\$TMP_MRB"
fi

# Compute memory guardrails based on host RAM (MiB)
MM_TOTAL_MB=\$(awk '/^MemTotal:/ {print int(\$2/1024)}' /proc/meminfo 2>/dev/null || echo 1024)
MM_TOTAL_MB=\${MM_TOTAL_MB:-1024}
if [ "\$MM_TOTAL_MB" -le 768 ] 2>/dev/null; then
  MM_GOMEM="128MiB"; MM_MEMMAX="192M"
elif [ "\$MM_TOTAL_MB" -le 1536 ] 2>/dev/null; then
  MM_GOMEM="192MiB"; MM_MEMMAX="256M"
else
  MM_GOMEM="256MiB"; MM_MEMMAX=""
fi

# Prepare shared unit files & validate candidate config BEFORE stopping legacy service
M_UNIT_CHANGED=0
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_MS=\$(mktemp)
  cat > "\$TMP_MS" <<'EOF_MS'
[Unit]
Description=Local Proxy Service (shared)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
UMask=0077
ExecStart=/usr/local/bin/ymbk-meter -config /etc/ymbk-meter/config.json
ExecReload=/bin/kill -HUP \$MAINPID
StandardOutput=null
StandardError=null
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF_MS
  sed -i "/^RestartSec=3$/a Environment=\"GOMEMLIMIT=\${MM_GOMEM}\"" "\$TMP_MS"
  if [ -n "\$MM_MEMMAX" ]; then
    sed -i "/^RestartSec=3$/a MemoryMax=\${MM_MEMMAX}" "\$TMP_MS"
  fi
  if [ ! -f /etc/systemd/system/ymbk-meter.service ] || ! cmp -s "\$TMP_MS" /etc/systemd/system/ymbk-meter.service; then
    install -m 0600 "\$TMP_MS" /etc/systemd/system/ymbk-meter.service
    M_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_MS"

  TMP_MT=\$(mktemp)
  cat > "\$TMP_MT" <<'EOF_MT'
[Unit]
Description=Local Service Timer (shared)

[Timer]
OnBootSec=30s
OnUnitActiveSec=1min

[Install]
WantedBy=timers.target
EOF_MT
  if [ ! -f /etc/systemd/system/ymbk-meter-sync.timer ] || ! cmp -s "\$TMP_MT" /etc/systemd/system/ymbk-meter-sync.timer; then
    install -m 0600 "\$TMP_MT" /etc/systemd/system/ymbk-meter-sync.timer
    M_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_MT"

  TMP_MTS=\$(mktemp)
  cat > "\$TMP_MTS" <<'EOF_MTS'
[Unit]
Description=Local Service Task (shared)

[Service]
Type=oneshot
ExecStart=/usr/local/bin/ymbk-meter-sync.sh
StandardOutput=null
StandardError=null
EOF_MTS
  if [ ! -f /etc/systemd/system/ymbk-meter-sync.service ] || ! cmp -s "\$TMP_MTS" /etc/systemd/system/ymbk-meter-sync.service; then
    install -m 0600 "\$TMP_MTS" /etc/systemd/system/ymbk-meter-sync.service
    M_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_MTS"

  if [ "\$M_UNIT_CHANGED" = "1" ]; then
    systemctl daemon-reload
  fi
else
  TMP_MR=\$(mktemp)
  cat > "\$TMP_MR" <<'EOF_MR'
#!/sbin/openrc-run
name="ymbk-meter"
description="Local Proxy Service (shared)"
command="/usr/local/bin/ymbk-meter"
command_args="-config /etc/ymbk-meter/config.json"
command_background="yes"
pidfile="/run/\${RC_SVCNAME}.pid"
output_log="/dev/null"
error_log="/dev/null"
depend() { need net; }
EOF_MR
  sed -i "/^depend()/i export GOMEMLIMIT=\"\${MM_GOMEM}\"" "\$TMP_MR"
  if [ ! -f /etc/init.d/ymbk-meter ] || ! cmp -s "\$TMP_MR" /etc/init.d/ymbk-meter; then
    install -m 0700 "\$TMP_MR" /etc/init.d/ymbk-meter
    M_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_MR"
  rc-update add ymbk-meter default >/dev/null 2>&1 || true
fi

# Detect if resident ymbk-meter process is running an outdated/deleted binary
NEED_RESTART=0
if [ "\$M_UNIT_CHANGED" = "1" ] || [ "\$METER_BIN_UPDATED" = "1" ]; then
  NEED_RESTART=1
else
  CUR_MPID=""
  if [ "\$INIT_SYS" = "systemd" ]; then
    CUR_MPID=\$(systemctl show -p MainPID --value ymbk-meter.service 2>/dev/null || echo "")
  elif [ -f /run/ymbk-meter.pid ]; then
    CUR_MPID=\$(cat /run/ymbk-meter.pid 2>/dev/null || echo "")
  fi
  if [ -n "\$CUR_MPID" ] && [ "\$CUR_MPID" != "0" ] && [ -e "/proc/\$CUR_MPID/exe" ]; then
    CUR_EXE=\$(readlink "/proc/\$CUR_MPID/exe" 2>/dev/null || echo "")
    case "\$CUR_EXE" in
      *" (deleted)") NEED_RESTART=1 ;;
    esac
    if [ "\$NEED_RESTART" = "0" ] && ! cmp -s "/proc/\$CUR_MPID/exe" /usr/local/bin/ymbk-meter 2>/dev/null; then
      NEED_RESTART=1
    fi
  fi
fi

# Stage candidate node config & dry-run validate full merged config BEFORE stopping legacy service
cat > {$nodeCfgPath}.tmp <<'EOF_MN'
{$nodeCfgJson}
EOF_MN
chmod 0600 {$nodeCfgPath}.tmp
NODE_CFG_CHANGED=1
if [ -f {$nodeCfgPath} ] && cmp -s {$nodeCfgPath}.tmp {$nodeCfgPath}; then
  NODE_CFG_CHANGED=0
fi
if [ "\$METER_BIN_UPDATED" = "0" ] && [ "\$M_UNIT_CHANGED" = "0" ] && [ "\$NEED_RESTART" = "0" ] && [ "\$HAD_LEGACY" = "0" ] && [ "\$NODE_CFG_CHANGED" = "0" ]; then
  METER_FAST_OK=0
  if [ "\$INIT_SYS" = "systemd" ]; then
    systemctl is-active --quiet ymbk-meter.service && METER_FAST_OK=1
  elif [ -f /run/ymbk-meter.pid ] && kill -0 "\$(cat /run/ymbk-meter.pid 2>/dev/null)" 2>/dev/null; then
    METER_FAST_OK=1
  fi
  if [ "\$METER_FAST_OK" = "1" ] && command -v ss >/dev/null 2>&1; then
    if ! ss -H -tln 2>/dev/null | grep -F "{$meterHost}:{$meterPort}" >/dev/null; then
      METER_FAST_OK=0
    fi
  fi
  if [ "\$METER_FAST_OK" = "1" ]; then
    rm -f {$nodeCfgPath}.tmp "\$PREV_NODE_CFG"
    if [ "\$USERS_CHANGED" = "1" ]; then
      if [ "\$INIT_SYS" = "systemd" ]; then
        systemctl reload ymbk-meter.service 2>/dev/null || systemctl kill -s HUP ymbk-meter.service 2>/dev/null || true
      elif [ -f /run/ymbk-meter.pid ]; then
        kill -HUP "\$(cat /run/ymbk-meter.pid)" 2>/dev/null || true
      fi
    fi
    echo "[meter] shared ymbk-meter unchanged for node {$nid} (fast-path)."
  else
    METER_FAST_OK=0
  fi
else
  METER_FAST_OK=0
fi
if [ "\$METER_FAST_OK" != "1" ]; then
TMP_DRY_CFG=\$(mktemp)
{
  printf '{"nodes":[\n'
  _SEP=""
  for _F in /etc/ymbk-meter/nodes.d/node-*.json; do
    [ -f "\$_F" ] || continue
    [ "\$_F" = "{$nodeCfgPath}" ] && continue
    printf '%s' "\$_SEP"
    cat "\$_F"
    printf '\n'
    _SEP=","
  done
  printf '%s' "\$_SEP"
  cat {$nodeCfgPath}.tmp
  printf '\n]}\n'
} > "\$TMP_DRY_CFG"
if ! /usr/local/bin/ymbk-meter -config "\$TMP_DRY_CFG" -check >/dev/null 2>&1; then
  rm -f "\$TMP_DRY_CFG" {$nodeCfgPath}.tmp "\$PREV_NODE_CFG"
  echo "[meter] ERROR: candidate config.json failed validation; keeping legacy service untouched" >&2
  exit 1
fi
rm -f "\$TMP_DRY_CFG"

# Guarantee rollback on ANY unexpected failure between stopping legacy service and final verification
trap 'if [ "\${METER_COMMITTED:-0}" != "1" ]; then meter_rollback "unexpected error during cutover"; fi' EXIT

mv -f {$nodeCfgPath}.tmp {$nodeCfgPath}

# Stop legacy service temporarily ONLY so shared ymbk-meter can bind {$meterHost}:{$meterPort}
# (unit files are kept until after shared listener is verified alive)
if [ "\$HAD_LEGACY" = "1" ] && [ "\$LEGACY_WAS_ACTIVE" = "1" ]; then
  if [ "\$INIT_SYS" = "systemd" ]; then
    systemctl stop {$legacyUnit} >/dev/null 2>&1 || true
  else
    rc-service {$legacyRcUnit} stop >/dev/null 2>&1 || true
  fi
fi

if [ "\$INIT_SYS" = "systemd" ]; then
  if ! /usr/local/bin/ymbk-meter-rebuild-config.sh; then
    meter_rollback "config rebuild or reload failed"
  fi
  if [ "\$NEED_RESTART" = "1" ] && systemctl is-active --quiet ymbk-meter.service; then
    systemctl restart ymbk-meter.service || meter_rollback "ymbk-meter.service restart failed"
  fi
  systemctl enable --now ymbk-meter.service >/dev/null 2>&1 || meter_rollback "ymbk-meter.service failed to start"
  systemctl enable --now ymbk-meter-sync.timer >/dev/null 2>&1 || true
else
  if ! /usr/local/bin/ymbk-meter-rebuild-config.sh; then
    meter_rollback "config rebuild or OpenRC reload failed"
  fi
  if [ "\$NEED_RESTART" = "1" ]; then
    rc-service ymbk-meter restart || meter_rollback "OpenRC ymbk-meter restart failed"
  fi
  (crontab -l 2>/dev/null | grep -v "ymbk-meter-sync.sh"; echo "* * * * * /usr/local/bin/ymbk-meter-sync.sh >/dev/null 2>&1") | crontab -
fi

# Verify shared ymbk-meter is active, running current binary (not deleted), AND listening on {$meterHost}:{$meterPort} (up to 10s)
METER_OK=0
for _i in 1 2 3 4 5 6 7 8 9 10; do
  SVC_ALIVE=0
  CHK_MPID=""
  if [ "\$INIT_SYS" = "systemd" ]; then
    if systemctl is-active --quiet ymbk-meter.service; then
      SVC_ALIVE=1
      CHK_MPID=\$(systemctl show -p MainPID --value ymbk-meter.service 2>/dev/null || echo "")
    fi
  else
    if [ -f /run/ymbk-meter.pid ]; then
      CHK_MPID=\$(cat /run/ymbk-meter.pid 2>/dev/null || echo "")
      [ -n "\$CHK_MPID" ] && kill -0 "\$CHK_MPID" 2>/dev/null && SVC_ALIVE=1
    fi
  fi
  if [ "\$SVC_ALIVE" = "1" ]; then
    EXE_OK=1
    if [ -n "\$CHK_MPID" ] && [ "\$CHK_MPID" != "0" ] && [ -e "/proc/\$CHK_MPID/exe" ]; then
      CHK_EXE=\$(readlink "/proc/\$CHK_MPID/exe" 2>/dev/null || echo "")
      case "\$CHK_EXE" in
        *" (deleted)") EXE_OK=0 ;;
      esac
    fi
    if [ "\$EXE_OK" = "1" ]; then
      if command -v ss >/dev/null 2>&1; then
        if ss -H -tln 2>/dev/null | grep -F "{$meterHost}:{$meterPort}" >/dev/null; then
          METER_OK=1
          break
        fi
      elif command -v python3 >/dev/null 2>&1; then
        if python3 -c "import socket; s=socket.create_connection(('{$meterHost}',{$meterPort}),1); s.close()" 2>/dev/null; then
          METER_OK=1
          break
        fi
      else
        METER_OK=1
        break
      fi
    fi
  fi
  sleep 1
done
if [ "\$METER_OK" != "1" ]; then
  meter_rollback "shared ymbk-meter not healthy/listening on {$meterHost}:{$meterPort}"
fi

# Commit point: disarm rollback trap before cleaning legacy unit files
METER_COMMITTED=1
trap - EXIT
rm -f "\$PREV_NODE_CFG"
if [ "\$INIT_SYS" = "systemd" ]; then
  systemctl disable --now {$legacyUnit} ymbk-meter-node-{$nid}-sync.timer ymbk-meter-node-{$nid}-sync.service 2>/dev/null || true
  rm -f /etc/systemd/system/{$legacyUnit} /etc/systemd/system/ymbk-meter-node-{$nid}-sync.timer /etc/systemd/system/ymbk-meter-node-{$nid}-sync.service
else
  rc-update del {$legacyRcUnit} default 2>/dev/null || true
  rm -f /etc/init.d/{$legacyRcUnit}
  (crontab -l 2>/dev/null | grep -v "ymbk-meter-node-{$nid}-sync.sh" || true) | crontab - 2>/dev/null || true
fi
rm -f /usr/local/bin/ymbk-meter-node-{$nid}-sync.sh
echo "[meter] shared ymbk-meter verified node {$nid} on {$meterHost}:{$meterPort}."
fi
MBLK;
    }

    public static function panelUrl(string $fallback): string
    {
        $configured = trim((string) admin_setting('app_url', ''));
        return rtrim($configured !== '' ? $configured : $fallback, '/');
    }

    public static function clientDownloadUrl(): string
    {
        $custom = trim((string) admin_setting('onenew_yamabiko_client_url', ''));
        return $custom !== '' ? $custom : self::DEFAULT_CLIENT_ZIP_URL;
    }

    public static function formatHostPort(string $host, int $port): string
    {
        $trimmed = trim($host, " []\t\n\r");
        if (str_contains($trimmed, ':')) {
            return '[' . $trimmed . ']:' . $port;
        }
        return $trimmed . ':' . $port;
    }

    public static function isPeerActive(object $peer, ?int $now = null): bool
    {
        $now ??= time();
        if (!((bool) $peer->enabled)) {
            return false;
        }
        if ($peer->expires_at !== null && (int) $peer->expires_at <= $now) {
            return false;
        }
        return true;
    }

    public static function nextTunnelIp(int $serverId, string $tunAddr): string
    {
        $ipPart = explode('/', trim($tunAddr))[0] ?? '10.9.0.1';
        $parts = explode('.', $ipPart);
        $prefix = (count($parts) === 4 && ctype_digit($parts[0]) && ctype_digit($parts[1]) && ctype_digit($parts[2]))
            ? "{$parts[0]}.{$parts[1]}.{$parts[2]}"
            : '10.9.0';
        $serverHost = (count($parts) === 4 && ctype_digit($parts[3])) ? (int) $parts[3] : 1;

        $used = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', $serverId)
            ->pluck('tunnel_ip')
            ->map(function ($ip) {
                $bare = explode('/', (string) $ip)[0];
                $segs = explode('.', $bare);
                return count($segs) === 4 ? (int) $segs[3] : 0;
            })
            ->all();

        for ($i = 2; $i <= 254; $i++) {
            if ($i === $serverHost) {
                continue;
            }
            if (!in_array($i, $used, true)) {
                return "{$prefix}.{$i}/32";
            }
        }
        return "{$prefix}.254/32";
    }

    public static function parseGroupIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            if (is_numeric($v) && (int) $v > 0) {
                $ids[] = (int) $v;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    /**
     * @return int[]
     */
    public static function parseRouteIds(mixed $raw): array
    {
        return self::parseGroupIds($raw);
    }

    /**
     * @return int[]
     */
    public static function defaultRouteIds(): array
    {
        try {
            if (!Schema::hasTable('v2_server_route')) {
                return [];
            }
            return DB::table('v2_server_route')
                ->whereIn('remarks', self::DEFAULT_ROUTE_REMARKS)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array{block: array<int, array<string, mixed>>, direct: array<int, array<string, mixed>>}
     */
    public static function compileNodeRouteGroupRules(object $node): array
    {
        $out = ['block' => [], 'direct' => []];
        $routeIds = self::parseRouteIds($node->route_ids ?? null);
        if (empty($routeIds)) {
            return $out;
        }
        try {
            if (!Schema::hasTable('v2_server_route')) {
                return $out;
            }
            $rows = DB::table('v2_server_route')
                ->whereIn('id', $routeIds)
                ->orderBy('id')
                ->get(['id', 'match', 'action', 'action_value']);
        } catch (\Throwable) {
            return $out;
        }
        foreach ($rows as $row) {
            $rawMatch = $row->match ?? null;
            $items = is_array($rawMatch) ? $rawMatch : (json_decode((string) $rawMatch, true) ?: []);
            if (!is_array($items) || empty($items)) {
                continue;
            }
            $domains = [];
            $domainSuffixes = [];
            $domainKeywords = [];
            $domainRegexes = [];
            $ipCidrs = [];
            foreach ($items as $item) {
                if (!is_string($item)) {
                    continue;
                }
                $item = trim($item);
                if ($item === '') {
                    continue;
                }
                $lower = strtolower($item);
                if (str_starts_with($lower, 'geosite:') || str_starts_with($lower, 'geoip:')) {
                    continue;
                }
                if (str_starts_with($lower, 'full:')) {
                    $v = strtolower(trim(substr($item, 5)));
                    if ($v !== '') {
                        $domains[$v] = $v;
                    }
                    continue;
                }
                if (str_starts_with($lower, 'keyword:')) {
                    $v = strtolower(trim(substr($item, 8)));
                    if ($v !== '') {
                        $domainKeywords[$v] = $v;
                    }
                    continue;
                }
                if (str_starts_with($lower, 'regexp:')) {
                    $v = trim(substr($item, 7));
                    if ($v !== '') {
                        $domainRegexes[$v] = $v;
                    }
                    continue;
                }
                if (str_contains($item, '/')) {
                    $ipCidrs[$item] = $item;
                    continue;
                }
                if (filter_var($item, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $cidr = $item . '/32';
                    $ipCidrs[$cidr] = $cidr;
                    continue;
                }
                if (filter_var($item, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    $cidr = $item . '/128';
                    $ipCidrs[$cidr] = $cidr;
                    continue;
                }
                if (str_starts_with($lower, 'domain:')) {
                    $item = substr($item, 7);
                }
                $item = strtolower(ltrim(trim($item), '*.'));
                $item = trim($item, '.');
                if ($item !== '') {
                    $domainSuffixes[$item] = $item;
                }
            }
            $action = strtolower(trim((string) ($row->action ?? 'block')));
            if ($action === 'direct') {
                $bucket = 'direct';
                $target = ['outbound' => 'direct'];
            } else {
                $bucket = 'block';
                $target = ['action' => 'reject'];
            }
            if (!empty($domains)) {
                $out[$bucket][] = array_merge(['domain' => array_values($domains)], $target);
            }
            if (!empty($domainSuffixes)) {
                $out[$bucket][] = array_merge(['domain_suffix' => array_values($domainSuffixes)], $target);
            }
            if (!empty($domainKeywords)) {
                $out[$bucket][] = array_merge(['domain_keyword' => array_values($domainKeywords)], $target);
            }
            if (!empty($domainRegexes)) {
                $out[$bucket][] = array_merge(['domain_regex' => array_values($domainRegexes)], $target);
            }
            if (!empty($ipCidrs)) {
                $out[$bucket][] = array_merge(['ip_cidr' => array_values($ipCidrs)], $target);
            }
        }
        return $out;
    }

    public static function userPeerName(object $user): string
    {
        return 'u' . (int) $user->id;
    }

    public static function userPeerPassword(object $server, object $user): string
    {
        return hash_hmac(
            'sha256',
            'yamabiko-peer:' . (int) $server->id . ':' . (int) $user->id . ':' . (string) ($user->token ?? ''),
            (string) $server->sync_token
        );
    }

    public static function userInstallSig(object $server, object $user): string
    {
        return substr(hash_hmac(
            'sha256',
            'yamabiko-install:' . (int) $server->id . ':' . (int) $user->id . ':' . (string) ($user->token ?? ''),
            (string) $server->sync_token
        ), 0, 32);
    }

    public static function userTunnelIp(object $server, int $userId): string
    {
        $parts = explode('/', trim((string) ($server->tun_addr ?: '10.9.0.1/24')));
        $ipPart = $parts[0] ?? '10.9.0.1';
        $mask = (int) ($parts[1] ?? 24);
        $segs = explode('.', $ipPart);
        $a = (count($segs) === 4 && ctype_digit($segs[0])) ? (int) $segs[0] : 10;
        $b = (count($segs) === 4 && ctype_digit($segs[1])) ? (int) $segs[1] : 9;
        $c = (count($segs) === 4 && ctype_digit($segs[2])) ? (int) $segs[2] : 0;
        if ($mask <= 16) {
            $oct3 = (($userId >> 8) % 250) + 1;
            $oct4 = ($userId % 250) + 2;
            return "{$a}.{$b}.{$oct3}.{$oct4}/32";
        }
        $oct4 = ($userId % 150) + 100;
        return "{$a}.{$b}.{$c}.{$oct4}/32";
    }

    public static function userPeerStatus(object $user, ?int $now = null): string
    {
        $now ??= time();
        if ((bool) ($user->banned ?? false)) {
            return 'banned';
        }
        if ($user->expired_at !== null && (int) $user->expired_at > 0 && (int) $user->expired_at <= $now) {
            return 'expired';
        }
        $used = (int) ($user->u ?? 0) + (int) ($user->d ?? 0);
        $limit = (int) ($user->transfer_enable ?? 0);
        if ($limit > 0 && $used >= $limit) {
            return 'over_quota';
        }
        return 'active';
    }

    public static function isV2UserActive(object $user, ?int $now = null): bool
    {
        return self::userPeerStatus($user, $now) === 'active';
    }

    public static function buildBoundPeerObject(object $server, object $user, ?object $node = null, ?string $resolvedTunnelIp = null): object
    {
        $socksPort = $node !== null ? max(1, min(65535, (int) $node->port)) : 1084;
        $ctrlPort = ($socksPort >= 1000 && $socksPort <= 60000) ? ($socksPort + 8220) : 9304;
        return (object) [
            'id' => (int) $user->id,
            'name' => self::userPeerName($user),
            'label' => $node !== null ? (string) $node->name : trim((string) $server->name),
            'password' => self::userPeerPassword($server, $user),
            'tunnel_ip' => ($resolvedTunnelIp !== null && trim($resolvedTunnelIp) !== '')
                ? trim($resolvedTunnelIp)
                : self::userTunnelIp($server, (int) $user->id),
            'local_socks_port' => $socksPort,
            'local_control_port' => $ctrlPort,
            'expires_at' => ($user->expired_at !== null && (int) $user->expired_at > 0) ? (int) $user->expired_at : null,
            'enabled' => !((bool) ($user->banned ?? false)),
        ];
    }

    public static function renderBoundUserInstallCommand(object $server, object $user, string $panelUrl): string
    {
        $sig = self::userInstallSig($server, $user);
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/u/' . (int) $server->id
            . '/' . (int) $user->id
            . '/' . $sig
            . '/install.ps1';
        return 'irm "' . $url . '" | iex';
    }

    public static function renderBoundUserClientInstallScript(object $server, object $user, string $panelUrl): string
    {
        $node = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $server->id)
            ->where('channel', 'yamabiko')
            ->whereNull('alias_of')
            ->where('enabled', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->first();
        $peer = self::buildBoundPeerObject($server, $user, $node);
        $sig = self::userInstallSig($server, $user);
        $tomlUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/u/' . (int) $server->id
            . '/' . (int) $user->id
            . '/' . $sig
            . '/yamabiko.toml';
        return self::renderClientInstallScriptWithTomlUrl($server, $peer, $tomlUrl);
    }

    public static function nodeSocksLink(object $node): string
    {
        $host = trim((string) ($node->host ?: '127.0.0.1'));
        $port = max(1, min(65535, (int) ($node->port ?: 1084)));
        $addr = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        return 'socks://Og@' . $addr . ':' . $port . '#' . rawurlencode((string) $node->name);
    }

    public static function nodeClashSnippet(object $node): string
    {
        $host = trim((string) ($node->host ?: '127.0.0.1'), '[]');
        $port = max(1, min(65535, (int) ($node->port ?: 1084)));
        $name = str_replace(['"', "\r", "\n"], ['\\"', '', ''], (string) $node->name);
        return "- name: \"{$name}\"\n  type: socks5\n  server: {$host}\n  port: {$port}";
    }

    public static function resolveNodeAlias(object $row, array $byId, bool $requireEnabledTarget = true): ?object
    {
        $aliasOf = isset($row->alias_of) ? (int) $row->alias_of : 0;
        if ($aliasOf <= 0) {
            return $row;
        }
        $target = $byId[$aliasOf] ?? null;
        if (!$target || !empty($target->alias_of)) {
            return null;
        }
        if ($requireEnabledTarget && !((bool) ($target->enabled ?? false))) {
            return null;
        }
        $merged = clone $target;
        $merged->id = $row->id;
        $merged->name = $row->name;
        $merged->group_ids = $row->group_ids;
        $merged->enabled = $row->enabled;
        $merged->sort = $row->sort;
        $merged->remarks = $row->remarks ?? '';
        $merged->alias_of = $aliasOf;
        $merged->created_at = $row->created_at ?? $target->created_at ?? null;
        $merged->updated_at = $row->updated_at ?? $target->updated_at ?? null;
        return $merged;
    }

    public static function nodesForUser(object $user): array
    {
        $scope = UserNodeScope::forUser((int) ($user->id ?? 0));
        if ($scope !== null && empty($scope['yamabiko_node_ids'])) {
            return [];
        }
        $gid = (int) ($user->group_id ?? 0);
        if ($scope === null && $gid <= 0) {
            return [];
        }
        $rows = DB::table('v2_onenew_yamabiko_nodes')
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row->id] = $row;
        }
        $allowedSet = $scope !== null ? array_fill_keys($scope['yamabiko_node_ids'], true) : null;
        $matched = [];
        foreach ($rows as $row) {
            if (!((bool) ($row->enabled ?? false))) {
                continue;
            }
            if ($allowedSet !== null) {
                if (!isset($allowedSet[(int) $row->id])) {
                    continue;
                }
            } elseif (!in_array($gid, self::parseGroupIds($row->group_ids ?? null), true)) {
                continue;
            }
            $resolved = self::resolveNodeAlias($row, $byId, true);
            if ($resolved !== null) {
                $matched[] = $resolved;
            }
        }
        return $matched;
    }

    /**
     * Build the 2 subscription info display names prepended before real nodes.
     * Matches native Xboard ClientController wording.
     *
     * @return array{0: string, 1: string}
     */
    public static function subscriptionInfoLabels(object $user): array
    {
        $used = max(0, (int) ($user->u ?? 0)) + max(0, (int) ($user->d ?? 0));
        $total = (int) ($user->transfer_enable ?? 0);
        if ($total > 0) {
            $remaining = \App\Utils\Helper::trafficConvert(max(0, $total - $used));
        } else {
            $remaining = '不限';
        }
        $expiredAt = isset($user->expired_at) && $user->expired_at !== null ? (int) $user->expired_at : 0;
        $expiredDate = $expiredAt > 0 ? date('Y-m-d', $expiredAt) : '长期有效';
        return [
            "剩余流量：{$remaining}",
            "套餐到期：{$expiredDate}",
        ];
    }

    public static function subscriptionUserInfoHeader(object $user): string
    {
        $u = max(0, (int) ($user->u ?? 0));
        $d = max(0, (int) ($user->d ?? 0));
        $total = max(0, (int) ($user->transfer_enable ?? 0));
        $expire = isset($user->expired_at) && $user->expired_at !== null ? max(0, (int) $user->expired_at) : 0;
        return "upload={$u}; download={$d}; total={$total}; expire={$expire}";
    }

    public static function renderUserSocksSubscription(object $user, bool $asClash): string
    {
        $nodes = self::nodesForUser($user);
        $infoLabels = self::subscriptionInfoLabels($user);
        if ($asClash) {
            $proxies = [];
            $names = [];
            if (!empty($nodes)) {
                $firstHost = trim((string) ($nodes[0]->host ?: '127.0.0.1'), '[]');
                $firstPort = max(1, min(65535, (int) ($nodes[0]->port ?: 1084)));
                foreach ($infoLabels as $label) {
                    $safe = str_replace(['"', "\r", "\n"], ['\\"', '', ''], $label);
                    $proxies[] = "  - name: \"{$safe}\"\n    type: socks5\n    server: {$firstHost}\n    port: {$firstPort}";
                    $names[] = "      - \"{$safe}\"";
                }
            }
            foreach ($nodes as $node) {
                $host = trim((string) ($node->host ?: '127.0.0.1'), '[]');
                $port = max(1, min(65535, (int) ($node->port ?: 1084)));
                $name = str_replace(['"', "\r", "\n"], ['\\"', '', ''], (string) $node->name);
                $proxies[] = "  - name: \"{$name}\"\n    type: socks5\n    server: {$host}\n    port: {$port}";
                $names[] = "      - \"{$name}\"";
            }
            if (empty($proxies)) {
                return "proxies: []\nproxy-groups: []\nrules:\n  - MATCH,DIRECT\n";
            }
            $proxyBlock = implode("\n", $proxies);
            $nameBlock = implode("\n", $names);
            return <<<YAML
proxies:
{$proxyBlock}

proxy-groups:
  - name: "Yamabiko"
    type: select
    proxies:
{$nameBlock}
      - DIRECT

rules:
  - MATCH,Yamabiko
YAML . "\n";
        }

        $links = array_map(fn ($n) => self::nodeSocksLink($n), $nodes);
        if (!empty($links)) {
            $firstBase = explode('#', $links[0], 2)[0];
            array_unshift(
                $links,
                $firstBase . '#' . rawurlencode($infoLabels[0]),
                $firstBase . '#' . rawurlencode($infoLabels[1])
            );
        }
        return base64_encode(implode("\n", $links));
    }

    /**
     * Render a standard tsubasa:// share URI compatible with official yamabiko and byJoey/tsubasactl.
     */
    public static function renderTsubasaUri(object $server, object $peer, ?string $label = null, bool $tcpFallback = false, ?string $clientIp = null, bool $includeExtendedParams = false): ?string
    {
        $password = trim((string) ($peer->password ?? ''));
        $host = trim((string) ($server->host ?? ''));
        if ($password === '' || $host === '') {
            return null;
        }
        $lookMode = strtolower(trim((string) ($server->look_mode ?? 'quic')));
        $ymbkTr = strtolower(trim((string) ($server->ymbk_transport ?? 'udp')));
        if ($ymbkTr === 'auto') {
            $ymbkTr = 'faketcp-auto';
        }
        if (!in_array($ymbkTr, ['udp', 'faketcp', 'faketcp-auto'], true)) {
            $ymbkTr = 'udp';
        }
        $sni = trim((string) ($server->look_name ?? '')) ?: self::DEFAULT_LOOK_NAME;
        $displayName = trim((string) ($label ?? ''));
        if ($displayName === '') {
            $displayName = trim((string) ($peer->label ?? '')) !== ''
                ? trim((string) $peer->label)
                : ((string) ($server->name ?? 'Tsubasa') . '-' . (string) ($peer->name ?? 'peer'));
        }

        $query = [];
        if ($tcpFallback) {
            $tcpPort = isset($server->tcp_listen_port) ? (int) $server->tcp_listen_port : 0;
            // tsubasa-tun forbids combining -transport faketcp with -tcp-listen.
            if ($tcpPort <= 0 || $ymbkTr === 'faketcp') {
                return null;
            }
            $port = max(1, min(65535, $tcpPort));
            $query['transport'] = 'tcp';
            if ($lookMode === 'quic') {
                $query['look'] = 'tls';
                $query['sni'] = $sni;
            } elseif ($lookMode === 'obfs') {
                $query['obfs'] = 'tls';
            }
            $displayName .= '-TCP';
        } else {
            $port = max(1, min(65535, (int) ($server->udp_port_start ?? 15300)));
            if ($lookMode === 'quic') {
                if ($ymbkTr === 'faketcp') {
                    $query['transport'] = 'faketcp';
                    $query['look'] = 'tls';
                    $query['sni'] = $sni;
                } elseif ($ymbkTr === 'faketcp-auto') {
                    $query['transport'] = 'faketcp-auto';
                    $query['look'] = 'quic';
                    $query['sni'] = $sni;
                } else {
                    $query['look'] = 'quic';
                    $query['sni'] = $sni;
                }
            } elseif ($lookMode === 'obfs') {
                if ($ymbkTr === 'faketcp' || $ymbkTr === 'faketcp-auto') {
                    $query['transport'] = $ymbkTr;
                }
                $query['obfs'] = 'tls';
            } elseif ($ymbkTr !== 'udp' && $ymbkTr !== 'auto') {
                $query['transport'] = $ymbkTr;
            }
            if ($includeExtendedParams) {
                $paths = max(1, min(16, (int) ($server->paths ?? 4)));
                if ($paths !== 4) {
                    $query['paths'] = (string) $paths;
                }
                $hop = trim((string) ($server->hop_interval ?? ''));
                if ($hop !== '' && $hop !== '10m') {
                    $query['hop'] = $hop;
                }
                $maxRate = trim((string) ($server->ymbk_max_rate ?? ''));
                if ($maxRate !== '') {
                    if (ctype_digit($maxRate)) {
                        $maxRate .= 'M';
                    }
                    $query['max-rate'] = $maxRate;
                }
                $window = trim((string) ($server->ymbk_window ?? ''));
                if ($window !== '') {
                    $query['window'] = $window;
                }
                if (isset($server->ymbk_fec_target) && $server->ymbk_fec_target !== null && (float) $server->ymbk_fec_target > 0) {
                    $query['fec-target'] = rtrim(rtrim(number_format((float) $server->ymbk_fec_target, 4, '.', ''), '0'), '.');
                }
                if (isset($server->streams_tcp) && !((bool) $server->streams_tcp)) {
                    $query['streams'] = '0';
                }
            }
            if ($clientIp !== null && trim($clientIp) !== '') {
                $query['ip'] = trim($clientIp);
            }
        }

        $userInfo = implode(':', array_map('rawurlencode', explode(':', $password, 2)));
        $addr = self::formatHostPort($host, $port);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return 'tsubasa://' . $userInfo . '@' . $addr . ($qs !== '' ? '?' . $qs : '') . '#' . rawurlencode($displayName);
    }

    public static function renderUserTsubasaSubscription(
        object $user,
        bool $asBase64 = false,
        bool $includeFaketcp = true,
        bool $includeInfoNodes = true,
        bool $includeClientIp = true,
        bool $includeExtendedParams = false
    ): string
    {
        if (self::userPeerStatus($user) !== 'active') {
            return '';
        }
        $nodes = array_values(array_filter(self::nodesForUser($user), fn ($n) => (string) $n->channel !== 'kcp'));
        if (empty($nodes)) {
            return '';
        }
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = DB::table('v2_onenew_yamabiko_servers')
            ->whereIn('id', $serverIds)
            ->get()
            ->keyBy('id')
            ->all();

        $aliasMap = [];
        if ($includeClientIp) {
            $aliasIds = array_values(array_unique(array_filter(array_map(
                fn ($n) => !empty($n->alias_of) ? (int) $n->alias_of : 0,
                $nodes
            ))));
            if (!empty($aliasIds)) {
                $aliasMap = DB::table('v2_onenew_yamabiko_nodes')
                    ->whereIn('id', $aliasIds)
                    ->get()
                    ->keyBy('id')
                    ->all();
            }
        }

        $links = [];
        $ipMapCache = [];
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $eff = self::effectiveNodeServer($srv, $n);
            $tr = strtolower(trim((string) ($eff->ymbk_transport ?? 'udp')));
            if (!$includeFaketcp) {
                if ($tr === 'faketcp') {
                    continue;
                }
                if ($tr === 'faketcp-auto' || $tr === 'auto') {
                    $eff->ymbk_transport = 'udp';
                }
            }
            $clientIp = null;
            if ($includeClientIp) {
                $isAlias = !empty($n->alias_of);
                $primaryTarget = $isAlias ? ($aliasMap[(int) $n->alias_of] ?? null) : $n;
                $mapKey = $primaryTarget !== null ? ('n' . (int) $primaryTarget->id) : ('s' . (int) $srv->id);
                if (!isset($ipMapCache[$mapKey])) {
                    $ipMapCache[$mapKey] = self::resolveNodePeerIpMap($srv, $primaryTarget);
                }
                $ipInfo = $ipMapCache[$mapKey];
                $assigned = $ipInfo['users'][(int) $user->id] ?? self::userTunnelIp((object) array_merge((array) $eff, ['tun_addr' => $ipInfo['tun_addr']]), (int) $user->id);
                $clientIp = explode('/', $assigned, 2)[0] . '/' . $ipInfo['mask'];
            }
            $peer = self::buildBoundPeerObject($eff, $user, $n, $clientIp);
            $uri = self::renderTsubasaUri($eff, $peer, (string) $n->name, false, $clientIp, $includeExtendedParams);
            if ($uri !== null) {
                $links[] = $uri;
            }
        }
        if ($includeInfoNodes && !empty($links)) {
            $firstBase = explode('#', $links[0], 2)[0];
            $infoLabels = self::subscriptionInfoLabels($user);
            array_unshift(
                $links,
                $firstBase . '#' . rawurlencode($infoLabels[0]),
                $firstBase . '#' . rawurlencode($infoLabels[1])
            );
        }
        $body = implode("\n", $links);
        return $asBase64 ? base64_encode($body) : $body;
    }

    /**
     * Build a native MetaCubeX/mihomo (Alpha) `type: tsubasa` outbound proxy definition.
     *
     * @return array<string, mixed>|null
     */
    public static function buildMihomoTsubasaProxy(object $server, object $peer, ?string $label = null): ?array
    {
        $password = trim((string) ($peer->password ?? ''));
        $host = trim((string) ($server->host ?? ''), " \t\r\n[]");
        if ($password === '' || $host === '') {
            return null;
        }
        $tr = strtolower(trim((string) ($server->ymbk_transport ?? 'udp')));
        if ($tr === 'faketcp') {
            return null;
        }
        if (isset($server->streams_tcp) && !((bool) $server->streams_tcp)) {
            return null;
        }
        $name = trim((string) ($label ?? ''));
        if ($name === '') {
            $name = trim((string) ($peer->label ?? '')) !== ''
                ? trim((string) $peer->label)
                : ((string) ($server->name ?? 'Tsubasa') . '-' . (string) ($peer->name ?? 'peer'));
        }
        $name = trim(str_replace(["\r", "\n"], '', $name));
        if ($name === '') {
            $name = $host;
        }
        $port = max(1, min(65535, (int) ($server->udp_port_start ?? 15300)));

        $proxy = [
            'name' => $name,
            'type' => 'tsubasa',
            'server' => $host,
            'port' => $port,
            'password' => $password,
            'udp' => true,
        ];

        $lookMode = strtolower(trim((string) ($server->look_mode ?? 'quic')));
        if ($lookMode === 'quic') {
            $proxy['look'] = 'quic';
            $proxy['look-name'] = trim((string) ($server->look_name ?? '')) ?: self::DEFAULT_LOOK_NAME;
        } elseif ($lookMode === 'obfs') {
            $proxy['obfs'] = true;
            $proxy['obfs-prefix'] = 'tls';
        }

        $proxy['fec'] = true;
        $proxy['harq'] = true;
        if (isset($server->ymbk_fec_target) && $server->ymbk_fec_target !== null) {
            $fecTarget = (float) $server->ymbk_fec_target;
            if ($fecTarget > 0 && $fecTarget < 1) {
                $proxy['fec-target'] = $fecTarget;
            }
        }

        $proxy['paths'] = max(1, min(16, (int) ($server->paths ?? 4)));

        $hop = trim((string) ($server->hop_interval ?? ''));
        if ($hop !== '' && preg_match('/^\d+(?:ms|s|m|h)$/', $hop)) {
            $proxy['hop'] = $hop;
        }

        $maxRate = trim((string) ($server->ymbk_max_rate ?? ''));
        if (ctype_digit($maxRate) && (int) $maxRate > 0) {
            $maxRate .= 'M';
        }
        if ($maxRate !== '' && preg_match('/^\d+(?:\.\d+)?[kKmMgG]$/', $maxRate)) {
            $proxy['max-rate'] = $maxRate;
        }

        $window = strtolower(trim((string) ($server->ymbk_window ?? '')));
        if ($window === 'auto' || $window === 'none' || preg_match('/^\d+-\d+$/', $window)) {
            $proxy['window'] = $window;
        }

        return $proxy;
    }

    /**
     * Render a full Clash/Mihomo Alpha YAML profile containing native `type: tsubasa` proxies.
     */
    public static function renderUserMihomoSubscription(object $user, ?string $subsHost = null): string
    {
        $emptyYaml = "proxies: []\nproxy-groups: []\nrules:\n  - MATCH,DIRECT\n";
        if (self::userPeerStatus($user) !== 'active') {
            return $emptyYaml;
        }
        $nodes = array_values(array_filter(self::nodesForUser($user), fn ($n) => (string) $n->channel !== 'kcp'));
        if (empty($nodes)) {
            return $emptyYaml;
        }
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = DB::table('v2_onenew_yamabiko_servers')
            ->whereIn('id', $serverIds)
            ->get()
            ->keyBy('id')
            ->all();

        $proxies = [];
        $proxyNames = [];
        $seenNames = [];
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $eff = self::effectiveNodeServer($srv, $n);
            $peer = self::buildBoundPeerObject($eff, $user, $n);
            $proxy = self::buildMihomoTsubasaProxy($eff, $peer, (string) $n->name);
            if ($proxy === null) {
                continue;
            }
            $baseName = (string) $proxy['name'];
            $uniqueName = $baseName;
            $suffix = 2;
            while (isset($seenNames[$uniqueName])) {
                $uniqueName = $baseName . ' #' . $suffix;
                $suffix++;
            }
            $seenNames[$uniqueName] = true;
            $proxy['name'] = $uniqueName;
            $proxies[] = $proxy;
            $proxyNames[] = $uniqueName;
        }
        if (empty($proxies)) {
            return $emptyYaml;
        }

        $config = null;
        $template = null;
        if (function_exists('subscribe_template')) {
            try {
                $template = subscribe_template('clashmeta');
            } catch (\Throwable) {
                $template = null;
            }
        }
        if ((!is_string($template) || trim($template) === '') && function_exists('base_path')) {
            $defaultPath = base_path('resources/rules/default.clash.yaml');
            if (is_file($defaultPath) && is_readable($defaultPath)) {
                $raw = file_get_contents($defaultPath);
                if (is_string($raw) && trim($raw) !== '') {
                    $template = $raw;
                }
            }
        }
        if (is_string($template) && trim($template) !== '') {
            try {
                $parsed = \Symfony\Component\Yaml\Yaml::parse($template);
                if (is_array($parsed)) {
                    $config = $parsed;
                }
            } catch (\Throwable) {
                $config = null;
            }
        }
        if (!is_array($config)) {
            $config = [
                'mixed-port' => 7890,
                'allow-lan' => true,
                'mode' => 'rule',
                'log-level' => 'info',
                'proxies' => [],
                'proxy-groups' => [
                    ['name' => '$app_name', 'type' => 'select', 'proxies' => ['自动选择', 'DIRECT']],
                    ['name' => '自动选择', 'type' => 'url-test', 'proxies' => [], 'url' => 'http://www.gstatic.com/generate_204', 'interval' => 300, 'tolerance' => 50],
                ],
                'rules' => [
                    'GEOIP,CN,DIRECT',
                    'MATCH,$app_name',
                ],
            ];
        }

        $existingProxies = isset($config['proxies']) && is_array($config['proxies']) ? $config['proxies'] : [];
        $config['proxies'] = array_merge($existingProxies, $proxies);

        $groups = isset($config['proxy-groups']) && is_array($config['proxy-groups']) ? $config['proxy-groups'] : [];
        $resolvedGroups = [];
        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $groupProxies = isset($group['proxies']) && is_array($group['proxies']) ? $group['proxies'] : [];
            $isFilter = false;
            $nextGroupProxies = [];
            foreach ($groupProxies as $src) {
                if (is_string($src) && preg_match('/^\/.*\/[imsxuADU]*$/', $src) && @preg_match($src, '') !== false) {
                    $isFilter = true;
                    foreach ($proxyNames as $dst) {
                        if (@preg_match($src, $dst) === 1) {
                            $nextGroupProxies[] = $dst;
                        }
                    }
                } else {
                    $nextGroupProxies[] = $src;
                }
            }
            if (!$isFilter) {
                $nextGroupProxies = array_merge($nextGroupProxies, $proxyNames);
            }
            if (empty($nextGroupProxies)) {
                continue;
            }
            $group['proxies'] = array_values($nextGroupProxies);
            $resolvedGroups[] = $group;
        }
        $config['proxy-groups'] = $resolvedGroups;

        $rules = isset($config['rules']) && is_array($config['rules']) ? $config['rules'] : [];
        $cleanHost = trim(str_replace(["\r", "\n"], '', (string) ($subsHost ?? '')));
        if ($cleanHost !== '' && preg_match('/^[a-zA-Z0-9.:-]+$/', $cleanHost)) {
            $directRule = "DOMAIN,{$cleanHost},DIRECT";
            if (!in_array($directRule, $rules, true)) {
                array_unshift($rules, $directRule);
            }
        }
        $config['rules'] = array_values($rules);

        $appName = function_exists('admin_setting')
            ? (trim((string) admin_setting('app_name', '')) ?: 'Yamabiko')
            : 'Yamabiko';

        $yaml = \Symfony\Component\Yaml\Yaml::dump(
            $config,
            4,
            2,
            \Symfony\Component\Yaml\Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
        );
        $yaml = str_replace('$app_name', $appName, $yaml);
        return rtrim($yaml, "\r\n") . "\n";
    }

    /**
     * Render a clean subscription for iOS YamabikoVPN (NEPacketTunnelProvider):
     * - Omits synthetic info-banner nodes ("剩余流量" / "套餐到期")
     * - Omits faketcp-only nodes (unsupported on unjailbroken iOS)
     * - Includes ip=<userTunnelIp>/24 matching each node's server tun-addr & NAT
     * - Defaults to all UDP nodes (YamabikoVPN switches tun-addr per node)
     */
    public static function renderUserYamabikoIosSubscription(object $user, bool $includeAllUdp = true): string
    {
        if (self::userPeerStatus($user) !== 'active') {
            return '';
        }
        $nodes = array_values(array_filter(self::nodesForUser($user), fn ($n) => (string) $n->channel !== 'kcp'));
        if (empty($nodes)) {
            return '';
        }
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = DB::table('v2_onenew_yamabiko_servers')
            ->whereIn('id', $serverIds)
            ->get()
            ->keyBy('id')
            ->all();

        $links = [];
        $iosIpMapCache = [];
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $eff = self::effectiveNodeServer($srv, $n);
            $tr = strtolower(trim((string) ($eff->ymbk_transport ?? 'udp')));
            if ($tr === 'faketcp') {
                continue;
            }
            $isAlias = !empty($n->alias_of);
            $primaryTarget = $isAlias
                ? DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $n->alias_of)->first()
                : $n;
            $isPrimary = $primaryTarget !== null && self::isPrimaryYamabikoNode($primaryTarget);
            if (!$includeAllUdp && !$isPrimary) {
                continue;
            }
            $mapKey = $primaryTarget !== null ? ('n' . (int) $primaryTarget->id) : ('s' . (int) $srv->id);
            if (!isset($iosIpMapCache[$mapKey])) {
                $iosIpMapCache[$mapKey] = self::resolveNodePeerIpMap($srv, $primaryTarget);
            }
            $ipInfo = $iosIpMapCache[$mapKey];
            $assigned = $ipInfo['users'][(int) $user->id] ?? self::userTunnelIp((object) array_merge((array) $eff, ['tun_addr' => $ipInfo['tun_addr']]), (int) $user->id);
            $clientIp = explode('/', $assigned, 2)[0] . '/' . $ipInfo['mask'];
            $peer = self::buildBoundPeerObject($eff, $user, $n, $clientIp);
            $uri = self::renderTsubasaUri($eff, $peer, (string) $n->name, false, $clientIp, $includeExtendedParams);
            if ($uri !== null) {
                $links[] = $uri;
            }
        }
        return implode("\n", $links);
    }

    private static function parseDurationSeconds(string $raw, int $default = 0): int
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return $default;
        }
        if (ctype_digit($raw)) {
            return max(0, (int) $raw);
        }
        $total = 0;
        if (preg_match_all('/(\d+)\s*(h|m|s)/', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $val = (int) $m[1];
                $total += match ($m[2]) {
                    'h' => $val * 3600,
                    'm' => $val * 60,
                    default => $val,
                };
            }
            return $total > 0 ? $total : $default;
        }
        return $default;
    }

    /**
     * Render a subscription for 3915610/nekobox-tsubasa (Android):
     * - Emits tsubasa://import/v1/<base64url JSON> lines (no padding)
     * - Omits synthetic info-banner nodes, kcp nodes, and faketcp-only nodes
     * - Sets per-node tunAddr, portRange, portHopSeconds, look, and lookName
     */
    public static function renderUserNekoboxTsubasaSubscription(object $user, bool $asBase64 = false): string
    {
        if (self::userPeerStatus($user) !== 'active') {
            return '';
        }
        $nodes = array_values(array_filter(self::nodesForUser($user), fn ($n) => (string) $n->channel !== 'kcp'));
        if (empty($nodes)) {
            return '';
        }
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = DB::table('v2_onenew_yamabiko_servers')
            ->whereIn('id', $serverIds)
            ->get()
            ->keyBy('id')
            ->all();

        $links = [];
        $nekoIpMapCache = [];
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $eff = self::effectiveNodeServer($srv, $n);
            $tr = strtolower(trim((string) ($eff->ymbk_transport ?? 'udp')));
            if ($tr === 'faketcp') {
                continue;
            }
            $host = trim((string) ($eff->host ?? ''));
            if ($host === '') {
                continue;
            }
            $udpStart = max(1, min(65535, (int) ($eff->udp_port_start ?? 15300)));
            $udpEnd = max($udpStart, min(65535, (int) ($eff->udp_port_end ?? $udpStart)));
            $isAlias = !empty($n->alias_of);
            $primaryTarget = $isAlias
                ? DB::table('v2_onenew_yamabiko_nodes')->where('id', (int) $n->alias_of)->first()
                : $n;
            $mapKey = $primaryTarget !== null ? ('n' . (int) $primaryTarget->id) : ('s' . (int) $srv->id);
            if (!isset($nekoIpMapCache[$mapKey])) {
                $nekoIpMapCache[$mapKey] = self::resolveNodePeerIpMap($srv, $primaryTarget);
            }
            $ipInfo = $nekoIpMapCache[$mapKey];
            $assigned = $ipInfo['users'][(int) $user->id] ?? self::userTunnelIp((object) array_merge((array) $eff, ['tun_addr' => $ipInfo['tun_addr']]), (int) $user->id);
            $clientIp = explode('/', $assigned, 2)[0] . '/' . $ipInfo['mask'];
            $peer = self::buildBoundPeerObject($eff, $user, $n, $clientIp);
            $password = (string) ($peer->password ?? '');
            if ($password === '') {
                continue;
            }
            $lookMode = strtolower(trim((string) ($eff->look_mode ?? 'quic')));
            $sni = trim((string) ($eff->look_name ?? '')) ?: self::DEFAULT_LOOK_NAME;
            $hasRange = $udpEnd > $udpStart;
            $hopRaw = trim((string) ($eff->hop_interval ?? ''));
            $hopSeconds = $hasRange ? self::parseDurationSeconds($hopRaw, 600) : 0;

            $payload = [
                'v' => 1,
                'name' => (string) $n->name,
                'servers' => [self::formatHostPort($host, $udpStart)],
                'password' => $password,
                'fec' => true,
                'obfs' => $lookMode === 'obfs',
                'paths' => max(1, min(16, (int) ($eff->paths ?? 4))),
                'look' => $lookMode === 'quic' ? 'quic' : '',
                'lookName' => $lookMode === 'quic' ? $sni : '',
                'portRange' => $hasRange ? "{$udpStart}-{$udpEnd}" : '',
                'portHopSeconds' => $hopSeconds,
                'tunAddr' => $clientIp,
            ];
            if (isset($eff->ymbk_fec_target) && $eff->ymbk_fec_target !== null && (float) $eff->ymbk_fec_target > 0) {
                $payload['fecTarget'] = (float) $eff->ymbk_fec_target;
            }

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                continue;
            }
            $links[] = 'tsubasa://import/v1/' . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        }
        $body = implode("\n", $links);
        return $asBase64 ? base64_encode($body) : $body;
    }

    /**
     * Pure deterministic TUN IP allocator staying strictly within the node's /24 (.2..254).
     * Shared by BOTH renderPeersToml() and all subscription renderers so peers.toml and
     * client share URIs never diverge on mod-150 user_id collisions.
     *
     * @param iterable<object> $manualPeers Active manual peer rows
     * @param iterable<object> $users Active v2_user rows ordered by id ASC
     * @return array<int, string> Map of user_id => "a.b.c.d/32"
     */
    public static function allocatePeerTunnelIps(string $tunAddr, iterable $manualPeers, iterable $users): array
    {
        $cleanTun = trim($tunAddr) !== '' ? trim($tunAddr) : '10.9.0.1/24';
        $ipServer = (object) ['tun_addr' => $cleanTun];
        $seenNames = [];
        $seenIps = [];

        $tunBase = explode('/', $cleanTun, 2)[0] ?? '10.9.0.1';
        $tunSegs = explode('.', $tunBase);
        $ipA = (count($tunSegs) === 4 && ctype_digit($tunSegs[0])) ? (int) $tunSegs[0] : 10;
        $ipB = (count($tunSegs) === 4 && ctype_digit($tunSegs[1])) ? (int) $tunSegs[1] : 9;
        $ipC = (count($tunSegs) === 4 && ctype_digit($tunSegs[2])) ? (int) $tunSegs[2] : 0;
        $serverHost = (count($tunSegs) === 4 && ctype_digit($tunSegs[3])) ? (int) $tunSegs[3] : 1;
        if ($serverHost > 0) {
            $seenIps["{$ipA}.{$ipB}.{$ipC}.{$serverHost}/32"] = true;
        }

        foreach ($manualPeers as $peer) {
            $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($peer->name ?? '')) ?: ('peer' . ($peer->id ?? '0'));
            $seenNames[$name] = true;
            $tunnelIp = self::escapeTomlString((string) ($peer->tunnel_ip ?? ''));
            if ($tunnelIp !== '') {
                $seenIps[$tunnelIp] = true;
            }
        }

        $nextOct4 = 2;
        $assigned = [];
        foreach ($users as $user) {
            $uid = (int) $user->id;
            $name = self::userPeerName($user);
            if (isset($seenNames[$name])) {
                continue;
            }
            $seenNames[$name] = true;
            $rawTunnelIp = self::userTunnelIp($ipServer, $uid);
            // Strictly resolve collisions inside this node's /24 (.2..254), never wrapping oct3.
            while (isset($seenIps[$rawTunnelIp]) && $nextOct4 <= 254) {
                if ($nextOct4 === $serverHost) {
                    $nextOct4++;
                    continue;
                }
                $cand = "{$ipA}.{$ipB}.{$ipC}.{$nextOct4}/32";
                $nextOct4++;
                if (!isset($seenIps[$cand])) {
                    $rawTunnelIp = $cand;
                    break;
                }
            }
            $seenIps[$rawTunnelIp] = true;
            $assigned[$uid] = $rawTunnelIp;
        }
        return $assigned;
    }

    /**
     * Resolve active v2_user rows authorized for a Yamabiko node (+ its enabled aliases)
     * or server-wide fallback, honoring per-user UserNodeScope whitelist isolation.
     */
    private static function activeUsersForYamabikoTarget(object $server, ?object $node, int $now): \Illuminate\Support\Collection
    {
        $groupIds = [];
        $targetNodeIds = [];
        if ($node !== null) {
            $targetNodeIds[] = (int) $node->id;
            foreach (self::parseGroupIds($node->group_ids ?? null) as $gid) {
                $groupIds[$gid] = true;
            }
            $aliasRows = DB::table('v2_onenew_yamabiko_nodes')
                ->where('alias_of', (int) $node->id)
                ->where('enabled', true)
                ->get(['id', 'group_ids']);
            foreach ($aliasRows as $ar) {
                $targetNodeIds[] = (int) $ar->id;
                foreach (self::parseGroupIds($ar->group_ids ?? null) as $gid) {
                    $groupIds[$gid] = true;
                }
            }
        } else {
            $nodeRows = DB::table('v2_onenew_yamabiko_nodes')
                ->where('server_id', (int) $server->id)
                ->where('channel', 'yamabiko')
                ->where('enabled', true)
                ->get(['id', 'group_ids']);
            foreach ($nodeRows as $nr) {
                $targetNodeIds[] = (int) $nr->id;
                foreach (self::parseGroupIds($nr->group_ids ?? null) as $gid) {
                    $groupIds[$gid] = true;
                }
            }
        }

        $groupList = array_keys($groupIds);
        $scopeDiff = UserNodeScope::forYamabikoNodes($targetNodeIds);
        if (empty($groupList) && empty($scopeDiff['include'])) {
            return collect();
        }

        return DB::table('v2_user')
            ->where(function ($query) use ($groupList, $scopeDiff) {
                if (!empty($groupList)) {
                    $query->where(function ($gq) use ($groupList, $scopeDiff) {
                        $gq->whereIn('group_id', $groupList);
                        if (!empty($scopeDiff['exclude'])) {
                            $gq->whereNotIn('id', $scopeDiff['exclude']);
                        }
                    });
                }
                if (!empty($scopeDiff['include'])) {
                    if (!empty($groupList)) {
                        $query->orWhereIn('id', $scopeDiff['include']);
                    } else {
                        $query->whereIn('id', $scopeDiff['include']);
                    }
                }
            })
            ->orderBy('id')
            ->get(['id', 'email', 'token', 'uuid', 'banned', 'expired_at', 'u', 'd', 'transfer_enable'])
            ->filter(fn ($u) => self::isV2UserActive($u, $now))
            ->values();
    }

    /**
     * Resolve the exact deterministic tunnel IP map for a server+node matching renderPeersToml().
     *
     * @return array{users: array<int, string>, tun_addr: string, mask: string}
     */
    public static function resolveNodePeerIpMap(object $server, ?object $node = null, ?int $now = null, ?string $tunAddrOverride = null): array
    {
        $now ??= time();
        $tunAddr = ($tunAddrOverride !== null && trim($tunAddrOverride) !== '')
            ? trim($tunAddrOverride)
            : ($node !== null ? self::nodeTunAddr($server, $node) : (trim((string) ($server->tun_addr ?? '')) ?: '10.9.0.1/24'));
        $mask = explode('/', $tunAddr, 2)[1] ?? '24';

        $manualPeers = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', (int) $server->id)
            ->orderBy('id')
            ->get()
            ->filter(fn ($p) => self::isPeerActive($p, $now))
            ->values();

        $activeUsers = self::activeUsersForYamabikoTarget($server, $node, $now);

        return [
            'users' => self::allocatePeerTunnelIps($tunAddr, $manualPeers, $activeUsers),
            'tun_addr' => $tunAddr,
            'mask' => $mask,
        ];
    }

    /**
     * @return array{toml: string, active_count: int}
     */
    public static function renderPeersToml(object $server, ?int $now = null, ?string $tunAddrOverride = null, ?object $node = null): array
    {
        $now ??= time();
        $tunAddr = ($tunAddrOverride !== null && trim($tunAddrOverride) !== '')
            ? trim($tunAddrOverride)
            : ($node !== null ? self::nodeTunAddr($server, $node) : (trim((string) ($server->tun_addr ?? '')) ?: '10.9.0.1/24'));
        $peers = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', (int) $server->id)
            ->orderBy('id')
            ->get()
            ->filter(fn ($p) => self::isPeerActive($p, $now))
            ->values();

        $blocks = [];
        $activeCount = 0;
        $seenNames = [];

        foreach ($peers as $peer) {
            $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
            $seenNames[$name] = true;
            $activeCount++;
            $password = self::escapeTomlString((string) $peer->password);
            $tunnelIp = self::escapeTomlString((string) $peer->tunnel_ip);
            $blocks[] = '';
            $blocks[] = "[{$name}]";
            $blocks[] = "password = \"{$password}\"";
            $blocks[] = "ips = [\"{$tunnelIp}\"]";
        }

        $users = self::activeUsersForYamabikoTarget($server, $node, $now);
        if ($users->isNotEmpty()) {
            $ipMap = self::allocatePeerTunnelIps($tunAddr, $peers, $users);

            foreach ($users as $user) {
                $name = self::userPeerName($user);
                if (isset($seenNames[$name])) {
                    continue;
                }
                $seenNames[$name] = true;
                $activeCount++;
                $password = self::escapeTomlString(self::userPeerPassword($server, $user));
                $rawTunnelIp = $ipMap[(int) $user->id] ?? self::userTunnelIp((object) ['tun_addr' => $tunAddr], (int) $user->id);
                $tunnelIp = self::escapeTomlString($rawTunnelIp);
                $blocks[] = '';
                $blocks[] = "[{$name}]";
                $blocks[] = "password = \"{$password}\"";
                $blocks[] = "ips = [\"{$tunnelIp}\"]";
            }
        }

        return [
            'toml' => implode("\n", $blocks) . "\n",
            'active_count' => $activeCount,
        ];
    }

    /**
     * Count active peers (manual + deduplicated group users across the node and its enabled aliases)
     * matching renderPeersToml() semantics for 64-peer capacity checks.
     *
     * @param int[]|null $groupIdsOverride Optional simulated group_ids for $node before saving.
     * @param array<int, int[]> $aliasGroupOverrides Optional map of alias node id => simulated group_ids.
     */
    public static function countActiveNodePeers(object $server, object $node, ?int $now = null, ?array $groupIdsOverride = null): int
    {
        $now ??= time();
        $seenNames = [];
        $activeCount = 0;

        $peers = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', (int) $server->id)
            ->get(['id', 'name', 'enabled', 'expires_at']);
        foreach ($peers as $peer) {
            if (!self::isPeerActive($peer, $now)) {
                continue;
            }
            $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
            $seenNames[$name] = true;
            $activeCount++;
        }

        $groupIds = [];
        $ownGroups = $groupIdsOverride !== null ? $groupIdsOverride : self::parseGroupIds($node->group_ids ?? null);
        foreach ($ownGroups as $gid) {
            $groupIds[$gid] = true;
        }
        if (!empty($node->id)) {
            $aliasRows = DB::table('v2_onenew_yamabiko_nodes')
                ->where('alias_of', (int) $node->id)
                ->where('enabled', true)
                ->get(['group_ids']);
            foreach ($aliasRows as $ar) {
                foreach (self::parseGroupIds($ar->group_ids ?? null) as $gid) {
                    $groupIds[$gid] = true;
                }
            }
        }
        if (!empty($groupIds)) {
            $users = DB::table('v2_user')
                ->whereIn('group_id', array_keys($groupIds))
                ->get(['id', 'email', 'banned', 'expired_at', 'u', 'd', 'transfer_enable']);
            foreach ($users as $user) {
                if (!self::isV2UserActive($user, $now)) {
                    continue;
                }
                $name = self::userPeerName($user);
                if (isset($seenNames[$name])) {
                    continue;
                }
                $seenNames[$name] = true;
                $activeCount++;
            }
        }

        return $activeCount;
    }

    public static function renderClientToml(object $server, object $peer): string
    {
        $exit = self::formatHostPort((string) $server->host, (int) $server->udp_port_start);
        $tag = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $server->name) ?: 'VPS';
        $password = self::escapeTomlString((string) $peer->password);
        $lookMode = strtolower((string) ($server->look_mode ?? 'quic'));
        $lookName = self::escapeTomlString((string) ($server->look_name ?: self::DEFAULT_LOOK_NAME));
        $hop = self::escapeTomlString(trim((string) ($server->hop_interval ?? '')));
        $paths = max(1, min(8, (int) ($server->paths ?? 4)));
        $socksPort = max(1, min(65535, (int) ($peer->local_socks_port ?? 1080)));
        $ctrlPort = max(1, min(65535, (int) ($peer->local_control_port ?? 9301)));
        $streamsTcp = ((bool) ($server->streams_tcp ?? true)) ? 'true' : 'false';
        $ymbkTransport = trim((string) ($server->ymbk_transport ?? 'udp'));
        if ($ymbkTransport === 'auto') {
            $ymbkTransport = 'faketcp-auto';
        }
        if (!in_array($ymbkTransport, ['udp', 'faketcp', 'faketcp-auto'], true)) {
            $ymbkTransport = 'udp';
        }
        // yamabiko 313.43 supports paths > 1 across udp, faketcp, and faketcp-auto.
        $ymbkMaxRateRaw = trim((string) ($server->ymbk_max_rate ?? ''));
        if ($ymbkMaxRateRaw !== '' && ctype_digit($ymbkMaxRateRaw)) {
            $ymbkMaxRateRaw .= 'M';
        }
        $ymbkMaxRate = self::escapeTomlString($ymbkMaxRateRaw);
        $ymbkWindow = self::escapeTomlString(trim((string) ($server->ymbk_window ?? '')));
        $ymbkFecTarget = (isset($server->ymbk_fec_target) && $server->ymbk_fec_target !== null && (float) $server->ymbk_fec_target > 0)
            ? (float) $server->ymbk_fec_target
            : null;

        $lines = [
            "password = \"{$password}\"",
            "exits = [\"{$tag}={$exit}\"]",
            "transport = \"{$ymbkTransport}\"",
            "socks-listen = \"127.0.0.1:{$socksPort}\"",
            "control = \"127.0.0.1:{$ctrlPort}\"",
            "paths = {$paths}",
            'reorder = true',
        ];
        if ($ymbkMaxRate !== '') {
            $lines[] = "max-rate = \"{$ymbkMaxRate}\"";
        }
        if ($ymbkWindow !== '') {
            $lines[] = "window = \"{$ymbkWindow}\"";
        }
        if ($hop !== '') {
            $lines[] = "hop = \"{$hop}\"";
        }
        if ($lookMode === 'quic') {
            // faketcp requires look = "tls"; udp / faketcp-auto / auto require look = "quic".
            $effectiveLook = ($ymbkTransport === 'faketcp') ? 'tls' : 'quic';
            $lines[] = "look = \"{$effectiveLook}\"";
            $lines[] = "look-name = \"{$lookName}\"";
        }
        $lines[] = '';
        $lines[] = '[fec]';
        $lines[] = 'enabled = true';
        if ($ymbkFecTarget !== null) {
            $lines[] = 'target = ' . rtrim(rtrim(number_format($ymbkFecTarget, 4, '.', ''), '0'), '.');
        }
        $lines[] = '';
        $lines[] = '[obfs]';
        $lines[] = 'enabled = ' . ($lookMode === 'quic' ? 'false' : 'true');
        $lines[] = '';
        $lines[] = '[streams]';
        $lines[] = "tcp = {$streamsTcp}";
        $lines[] = 'udp = false';

        return implode("\n", $lines) . "\n";
    }

    public static function renderServerInstallCommand(object $server, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/install.sh?token=' . rawurlencode((string) $server->sync_token);
        return 'unset HISTFILE; curl -fsSL "' . $url . '" | bash';
    }

    public static function renderServerMasterInstallCommand(object $server, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/master-sync.sh?token=' . rawurlencode((string) $server->sync_token);
        return ' unset HISTFILE; curl -fsSL "' . $url . '" | bash';
    }

    public static function renderCaddyUninstallCommand(): string
    {
        return 'for u in caddy.service caddy-updater.service; do systemctl disable --now "$u" 2>/dev/null || true; rm -f "/etc/systemd/system/$u"; done; for u in caddy caddy-updater; do if command -v rc-service >/dev/null 2>&1; then rc-service "$u" stop 2>/dev/null || true; fi; if command -v rc-update >/dev/null 2>&1; then rc-update del "$u" default 2>/dev/null || true; fi; rm -f "/etc/init.d/$u"; done; rm -f /usr/local/bin/caddy /usr/local/bin/caddyctl /usr/local/bin/caddy-updater; rm -rf /etc/caddy; systemctl daemon-reload 2>/dev/null || true; echo "caddy (onenew-node) uninstalled."';
    }

    public static function renderCombinedInstallCommand(string $caddyInstallCmd, object $server, string $panelUrl): string
    {
        $strip = static function (string $cmd): string {
            $s = trim($cmd);
            $s = (string) preg_replace('/^unset\s+HISTFILE\s*;\s*/i', '', $s);
            return trim($s, " \t\r\n;");
        };
        $caddyBody = $strip($caddyInstallCmd);
        $ymbkCmd = self::renderServerMasterInstallCommand($server, $panelUrl);
        $ymbkBody = $strip($ymbkCmd);
        if ($caddyBody === '') {
            return $ymbkCmd;
        }
        return ' unset HISTFILE; { ' . $caddyBody . '; } && { ' . $ymbkBody . '; }';
    }

    public static function buildLandingSingboxConfig(object $server): ?array
    {
        if (!((bool) ($server->landing_enabled ?? false))) {
            return null;
        }
        $landingId = (int) ($server->landing_id ?? 0);
        if ($landingId <= 0) {
            return null;
        }
        $row = DB::table(\App\Onenew\LandingLibrary\Library::TABLE)
            ->where('id', $landingId)
            ->where('enabled', true)
            ->first();
        if (!$row) {
            return null;
        }
        $payload = \App\Onenew\LandingLibrary\Library::payload($row);
        $variant = $payload['variants']['singbox'] ?? null;
        if (!is_array($variant) || empty($variant['settings']) || !is_array($variant['settings'])) {
            return null;
        }
        if (($variant['protocol'] ?? '') === 'tsubasa') {
            $outbound = \App\Onenew\LandingLibrary\TsubasaBridge::singboxOutbound($landingId, 'landing');
        } else {
            $outbound = $variant['settings'];
            if (empty($outbound['type']) && !empty($variant['protocol'])) {
                $outbound['type'] = (string) $variant['protocol'];
            }
            $outbound['tag'] = 'landing';
            $prefVal = strtolower(trim((string) ($server->ip_prefer ?? '')));
            if ($prefVal === 'v4') {
                $outbound['domain_strategy'] = 'prefer_ipv4';
            } elseif ($prefVal === 'v6') {
                $outbound['domain_strategy'] = 'prefer_ipv6';
            }
        }

        return [
            'log' => ['level' => 'warn', 'timestamp' => true],
            'inbounds' => [
                [
                    'type' => 'redirect',
                    'tag' => 'ymbk-redirect',
                    'listen' => '::',
                    'listen_port' => self::LANDING_REDIRECT_PORT,
                    'sniff' => true,
                    'sniff_override_destination' => true,
                ],
            ],
            'outbounds' => [
                $outbound,
                ['type' => 'direct', 'tag' => 'direct'],
            ],
            'route' => [
                'rules' => [
                    ['inbound' => ['ymbk-redirect'], 'action' => 'sniff'],
                    ['ip_is_private' => true, 'action' => 'reject'],
                    ['ip_cidr' => ['100.64.0.0/10', '169.254.0.0/16', 'fc00::/7', 'fe80::/10'], 'action' => 'reject'],
                ],
                'final' => 'landing',
            ],
        ];
    }

    public static function renderServerUninstallCommand(): string
    {
        return 'for u in $(ls -1 /etc/systemd/system/ 2>/dev/null | grep -E "^(tsubasa|ymbk|yamabiko|kcp-over-tcp).*\\.(service|timer)$" || true); do systemctl disable --now "$u" 2>/dev/null || true; rm -f "/etc/systemd/system/$u"; done; for t in $(nft list tables 2>/dev/null | awk "{print \$2\":\"\$3}" | grep -E ":(tsubasa|kcp_landing)" || true); do nft delete table "${t%%:*}" "${t#*:}" 2>/dev/null || true; done; (crontab -l 2>/dev/null | grep -vE "tsubasa|ymbk-meter|ymbk-server|yamabiko-node|kcp-over-tcp" || true) | crontab - 2>/dev/null || true; rm -f /usr/local/bin/tsubasa-tun /usr/local/bin/tsubasa-sync.sh /usr/local/bin/tsubasa-node-* /usr/local/bin/tsubasa-guard-* /usr/local/bin/ymbk-* /usr/local/bin/yamabiko-* /usr/local/bin/sing-box-ymbk /usr/local/bin/kcp-over-tcp; rm -rf /etc/tsubasa /etc/ymbk-meter /etc/kcp-over-tcp /var/lib/ymbk-* /var/lib/tsubasa*; systemctl daemon-reload 2>/dev/null || true; echo "tsubasa, ymbk-meter, landing, and kcp-over-tcp uninstalled."';
    }

    public static function renderClientUninstallCommand(object $peer): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
        return "\$n='{$safeName}'; Unregister-ScheduledTask -TaskName \"YamabikoAutoStart_\$n\",\"YamabikoCleanup_\$n\" -Confirm:\$false -ErrorAction SilentlyContinue; \$d=\"\$env:LOCALAPPDATA\\Yamabiko\\\$n\"; Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like \"\$d*\" } | Stop-Process -Force; Remove-Item -Recurse -Force \$d -ErrorAction SilentlyContinue; Write-Host \"Yamabiko (\$n) uninstalled.\" -ForegroundColor Green";
    }

    public static function renderServerInstallScript(object $server, string $panelUrl): string
    {
        $version = self::DEFAULT_TSUBASA_VERSION;
        $tsReleaseBase = self::DEFAULT_TSUBASA_RELEASE_BASE;
        $tsShaAmd64 = self::DEFAULT_TSUBASA_AMD64_SHA256;
        $tsShaArm64 = self::DEFAULT_TSUBASA_ARM64_SHA256;
        $syncUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/peers.toml';
        $token = (string) $server->sync_token;
        $start = max(1, min(65535, (int) $server->udp_port_start));
        $end = max($start, min(65535, (int) $server->udp_port_end));
        $listen = $start === $end ? ":{$start}" : ":{$start}-{$end}";
        $tunAddr = (string) ($server->tun_addr ?: '10.9.0.1/24');
        $lookMode = strtolower((string) ($server->look_mode ?? 'quic'));
        $lookSite = (string) ($server->look_site ?: self::DEFAULT_LOOK_SITE);
        $tcpPort = $server->tcp_listen_port !== null && (int) $server->tcp_listen_port > 0
            ? (int) $server->tcp_listen_port
            : null;
        $streamsFlag = ((bool) ($server->streams_tcp ?? true)) ? ' -streams' : '';
        $lookFlags = $lookMode === 'quic'
            ? ' -look-site ' . escapeshellarg($lookSite)
            : '';
        // tsubasa-tun 312.25 removed -tcp-listen.
        $tcpFlag = '';
        $execStart = "/usr/local/bin/tsubasa-tun -mode server -listen {$listen} -tun-addr "
            . escapeshellarg($tunAddr)
            . " -gateway -fec{$lookFlags}{$streamsFlag}{$tcpFlag} -control 127.0.0.1:19400 -peers /etc/tsubasa/peers.toml";

        $landingCfg = self::buildLandingSingboxConfig($server);
        if ($landingCfg !== null) {
            $landingJson = json_encode($landingCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $sbVer = self::DEFAULT_SINGBOX_VERSION;
            $sbVerNoV = ltrim($sbVer, 'v');
            $redirPort = self::LANDING_REDIRECT_PORT;
            $landingBlock = <<<BASH

echo "[6/6] Configuring Yamabiko landing exit (sing-box redirect for tsub0 only)..."
SB_CUR_VER=\$(/usr/local/bin/sing-box-ymbk version 2>/dev/null | head -n1 | awk '{print \$3}' || echo "")
if [ ! -x /usr/local/bin/sing-box-ymbk ] || [ "\$SB_CUR_VER" != "{$sbVerNoV}" ]; then
  SB_URL="https://github.com/SagerNet/sing-box/releases/download/{$sbVer}/sing-box-{$sbVerNoV}-linux-\${T_ARCH}.tar.gz"
  curl -fsSL "\$SB_URL" -o "\$TMP_DIR/sing-box.tar.gz"
  tar -xzf "\$TMP_DIR/sing-box.tar.gz" -C "\$TMP_DIR"
  SB_BIN="\$(find "\$TMP_DIR" -type f -name 'sing-box' | head -n 1)"
  install -m 755 "\$SB_BIN" /usr/local/bin/sing-box-ymbk.new
  mv -f /usr/local/bin/sing-box-ymbk.new /usr/local/bin/sing-box-ymbk
fi
cat > /etc/tsubasa/landing.json <<'LANDING_EOF'
{$landingJson}
LANDING_EOF
chmod 600 /etc/tsubasa/landing.json

cat > /etc/systemd/system/tsubasa-landing.service <<'EOF'
[Unit]
Description=Local Forwarder Service
After=network-online.target tsubasa.service
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/sing-box-ymbk run -c /etc/tsubasa/landing.json
ExecStartPost=/bin/sh -c 'nft delete table inet tsubasa_landing 2>/dev/null || true; nft add table inet tsubasa_landing; nft add chain inet tsubasa_landing prerouting "{ type nat hook prerouting priority dstnat; policy accept; }"; nft add rule inet tsubasa_landing prerouting iifname "tsub0" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet tsubasa_landing prerouting iifname "tsub0" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet tsubasa_landing input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet tsubasa_landing input iifname != { "lo", "tsub0" } tcp dport {$redirPort} drop; nft add chain inet tsubasa_landing output "{ type nat hook output priority -100; policy accept; }"; nft add rule inet tsubasa_landing output socket cgroupv2 level 2 "system.slice/kcp-over-tcp-server.service" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet tsubasa_landing output socket cgroupv2 level 2 "system.slice/kcp-over-tcp-server.service" ip6 daddr { ::1/128, fc00::/7, fe80::/10 } return; nft add rule inet tsubasa_landing output socket cgroupv2 level 2 "system.slice/kcp-over-tcp-server.service" meta l4proto tcp redirect to :{$redirPort}'
ExecStopPost=/bin/sh -c 'nft delete table inet tsubasa_landing 2>/dev/null || true'
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now tsubasa-landing.service
systemctl restart tsubasa-landing.service
echo "Landing exit enabled for tsub0 TCP traffic -> 127.0.0.1:{$redirPort}."
BASH;
        } else {
            $landingBlock = <<<BASH

echo "[6/6] Landing exit disabled; cleaning up any old landing forwarder..."
systemctl disable --now tsubasa-landing.service 2>/dev/null || true
nft delete table inet tsubasa_landing 2>/dev/null || true
rm -f /etc/systemd/system/tsubasa-landing.service /etc/tsubasa/landing.json
systemctl daemon-reload
BASH;
        }

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

VERSION="{$version}"
SYNC_URL="{$syncUrl}"
SYNC_TOKEN="{$token}"

if [ "$(id -u)" -ne 0 ]; then
  echo "Please run as root." >&2
  exit 1
fi

ARCH="$(uname -m)"
case "\$ARCH" in
  x86_64|amd64) T_ARCH="amd64"; TS_EXPECTED_SHA="{$tsShaAmd64}" ;;
  aarch64|arm64) T_ARCH="arm64"; TS_EXPECTED_SHA="{$tsShaArm64}" ;;
  *) echo "Unsupported arch: \$ARCH" >&2; exit 1 ;;
esac

if ! command -v curl >/dev/null 2>&1 || ! command -v iptables >/dev/null 2>&1; then
  if command -v apt-get >/dev/null 2>&1; then
    apt-get update -y && apt-get install -y curl tar iptables openssl ca-certificates
  fi
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "\$TMP_DIR"' EXIT

if [ ! -x /usr/local/bin/tsubasa-tun ]; then
  echo "[1/4] Downloading tsubasa-tun \${VERSION} (\${T_ARCH})..."
  VER_NO_V="\$(echo "\${VERSION}" | sed 's/^v//; s/-p[0-9]*$//')"
  URL="{$tsReleaseBase}/tsubasa-\${VER_NO_V}-linux-\${T_ARCH}.tar.gz"
  curl -fsSL "\$URL" -o "\$TMP_DIR/tsubasa.tar.gz"
  if command -v sha256sum >/dev/null 2>&1; then
    ACTUAL_SHA="\$(sha256sum "\$TMP_DIR/tsubasa.tar.gz" | awk '{print \$1}')"
    if [ "\$ACTUAL_SHA" != "\$TS_EXPECTED_SHA" ]; then
      echo "ERROR: tsubasa archive SHA-256 mismatch (got \$ACTUAL_SHA, want \$TS_EXPECTED_SHA)" >&2
      exit 1
    fi
  fi
  tar -xzf "\$TMP_DIR/tsubasa.tar.gz" -C "\$TMP_DIR"
  BIN="\$(find "\$TMP_DIR" -type f -name 'tsubasa-tun' | head -n 1)"
  if [ -z "\$BIN" ]; then
    echo "tsubasa-tun binary not found in archive" >&2
    exit 1
  fi
  install -m 755 "\$BIN" /usr/local/bin/tsubasa-tun.new
  mv -f /usr/local/bin/tsubasa-tun.new /usr/local/bin/tsubasa-tun
else
  echo "[1/4] tsubasa-tun already installed, skipping download."
fi

echo "[2/4] Configuring /etc/tsubasa..."
mkdir -p /etc/tsubasa
chmod 700 /etc/tsubasa
cat > /etc/tsubasa/sync.env <<'EOF'
SYNC_URL={$syncUrl}
SYNC_TOKEN={$token}
EOF
chmod 600 /etc/tsubasa/sync.env

cat > /usr/local/bin/tsubasa-sync.sh <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
source /etc/tsubasa/sync.env
TMP="\$(mktemp)"
trap 'rm -f "\$TMP"' EXIT
curl -fsSL -H "Authorization: Bearer \${SYNC_TOKEN}" "\$SYNC_URL" -o "\$TMP"
if [ ! -f /etc/tsubasa/peers.toml ] || ! cmp -s "\$TMP" /etc/tsubasa/peers.toml; then
  install -m 600 "\$TMP" /etc/tsubasa/peers.toml
  if systemctl is-active --quiet tsubasa; then
    if ! curl -fsS -X POST --max-time 30 "http://127.0.0.1:19400/v1/reload" >/dev/null 2>&1; then
      systemctl reload tsubasa 2>/dev/null || systemctl kill -s HUP tsubasa 2>/dev/null || systemctl restart tsubasa
    fi
  fi
fi
EOF
chmod 700 /usr/local/bin/tsubasa-sync.sh

echo "[3/4] Initial peers.toml sync..."
/usr/local/bin/tsubasa-sync.sh

echo "[4/4] Installing systemd service & timer..."
cat > /etc/systemd/system/tsubasa.service <<'EOF'
[Unit]
Description=UDP Tunnel Service
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart={$execStart}
ExecReload=/bin/kill -HUP \$MAINPID
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

cat > /etc/systemd/system/tsubasa-sync.service <<'EOF'
[Unit]
Description=Periodic Sync Task
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/bin/tsubasa-sync.sh
EOF

cat > /etc/systemd/system/tsubasa-sync.timer <<'EOF'
[Unit]
Description=Periodic Tsubasa peers sync

[Timer]
OnBootSec=30s
OnUnitActiveSec=5min
Unit=tsubasa-sync.service

[Install]
WantedBy=timers.target
EOF

systemctl daemon-reload
systemctl enable --now tsubasa.service
systemctl enable --now tsubasa-sync.timer
systemctl --no-pager --full status tsubasa.service | head -n 10 || true

{$landingBlock}
echo "Done! Tsubasa (Yamabiko) is installed."
BASH;
    }

    public static function renderClientInstallCommand(object $peer, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/client/' . rawurlencode((string) $peer->install_token)
            . '/install.ps1';
        return 'irm "' . $url . '" | iex';
    }

    public static function renderClientInstallScript(object $server, object $peer, string $panelUrl): string
    {
        $tomlUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/client/' . rawurlencode((string) $peer->install_token)
            . '/yamabiko.toml';
        return self::renderClientInstallScriptWithTomlUrl($server, $peer, $tomlUrl);
    }

    public static function renderClientInstallScriptWithTomlUrl(object $server, object $peer, string $tomlUrl): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
        $zipUrl = self::clientDownloadUrl();
        $socksPort = (int) ($peer->local_socks_port ?? 1080);
        $ctrlPort = (int) ($peer->local_control_port ?? 9301);
        $displayName = trim((string) ($peer->label ?? '')) !== ''
            ? trim((string) $peer->label)
            : (string) $server->name . '-' . (string) $peer->name;
        $socksLink = 'socks://Og@127.0.0.1:' . $socksPort . '#' . rawurlencode($displayName);
        $expiresAt = $peer->expires_at !== null ? (int) $peer->expires_at : 0;
        $cleanupBlock = '';
        if ($expiresAt > 0) {
            $iso = gmdate('Y-m-d\TH:i:s\Z', $expiresAt);
            $cleanupBlock = <<<PS

# Optional local expiry cleanup (true enforcement happens server-side on VPS)
\$expireUtc = [DateTimeOffset]::Parse("{$iso}").ToLocalTime().DateTime
if (\$expireUtc -gt (Get-Date)) {
  \$taskName = "YamabikoCleanup_{$safeName}"
  \$cleanCmd = "Unregister-ScheduledTask -TaskName 'YamabikoAutoStart_{$safeName}' -Confirm:\$false -ErrorAction SilentlyContinue; Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like '\$dir*' } | Stop-Process -Force; Remove-Item -Recurse -Force '\$dir' -ErrorAction SilentlyContinue; Unregister-ScheduledTask -TaskName '\$taskName' -Confirm:\$false -ErrorAction SilentlyContinue"
  \$action = New-ScheduledTaskAction -Execute "powershell.exe" -Argument ('-NoProfile -WindowStyle Hidden -Command "{0}"' -f \$cleanCmd)
  \$trigger = New-ScheduledTaskTrigger -Once -At \$expireUtc
  Register-ScheduledTask -TaskName \$taskName -Action \$action -Trigger \$trigger -Force | Out-Null
  Write-Host "已设置本地到期自动清理时间: \$expireUtc" -ForegroundColor Yellow
}
PS;
        }

        return <<<PS
\$ErrorActionPreference = 'Stop'
\$dir = Join-Path \$env:LOCALAPPDATA "Yamabiko\\{$safeName}"
New-Item -ItemType Directory -Force -Path \$dir | Out-Null
\$exe = Join-Path \$dir "yamabiko.exe"
\$cfg = Join-Path \$dir "yamabiko.toml"

if (-not (Test-Path \$exe)) {
  Write-Host "[1/4] 正在下载 yamabiko 客户端..." -ForegroundColor Cyan
  \$zip = Join-Path \$dir "yamabiko.zip"
  Invoke-WebRequest -Uri "{$zipUrl}" -OutFile \$zip -UseBasicParsing
  Expand-Archive -Path \$zip -DestinationPath \$dir -Force
  Remove-Item \$zip -Force -ErrorAction SilentlyContinue
  \$found = Get-ChildItem -Path \$dir -Recurse -Filter "yamabiko.exe" | Select-Object -First 1
  if (-not \$found) { throw "压缩包中未找到 yamabiko.exe" }
  if (\$found.FullName -ne \$exe) { Copy-Item \$found.FullName \$exe -Force }
} else {
  Write-Host "[1/4] 已检测到 yamabiko.exe，跳过下载。" -ForegroundColor Green
}

Write-Host "[2/4] 正在写入配置文件..." -ForegroundColor Cyan
Invoke-WebRequest -Uri "{$tomlUrl}" -OutFile \$cfg -UseBasicParsing

Write-Host "[3/4] 正在注册开机自启任务..." -ForegroundColor Cyan
\$autoTask = "YamabikoAutoStart_{$safeName}"
\$startCmd = "Start-Process -FilePath '\$exe' -ArgumentList '-config','\$cfg' -WorkingDirectory '\$dir' -WindowStyle Hidden"
\$autoAction = New-ScheduledTaskAction -Execute "powershell.exe" -Argument ('-NoProfile -WindowStyle Hidden -Command "{0}"' -f \$startCmd)
\$autoTrigger = New-ScheduledTaskTrigger -AtLogOn
\$autoSettings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
Register-ScheduledTask -TaskName \$autoTask -Action \$autoAction -Trigger \$autoTrigger -Settings \$autoSettings -Force | Out-Null
{$cleanupBlock}
Write-Host "[4/4] 正在启动 yamabiko..." -ForegroundColor Cyan
Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
Start-Process -FilePath \$exe -ArgumentList "-config", \$cfg -WorkingDirectory \$dir -WindowStyle Hidden
Write-Host "启动完成！SOCKS5/HTTP: 127.0.0.1:{$socksPort} | 控制面板: http://127.0.0.1:{$ctrlPort}/" -ForegroundColor Green
Write-Host "v2rayN 导入链接: {$socksLink}" -ForegroundColor Cyan
Write-Host "已开启开机自启 (计划任务: \$autoTask) | 安装目录: \$dir" -ForegroundColor Green
PS;
    }

    private static function escapeTomlString(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $value);
    }

    public static function effectiveNodeServer(object $server, object $node): object
    {
        $eff = clone $server;
        $port = max(1, min(65535, (int) ($node->port ?? 1083)));
        if ((string) $node->channel === 'kcp') {
            $publicPort = (property_exists($node, 'kcp_public_port') && !empty($node->kcp_public_port))
                ? max(1, min(65535, (int) $node->kcp_public_port))
                : $port;
            $eff->kcp_port = $publicPort;
            $eff->kcp_listen_port = $publicPort;
            $eff->kcp_local_port = $port;
            if (!empty($node->kcp_ipv4)) {
                $eff->kcp_ipv4 = (string) $node->kcp_ipv4;
            }
            if (!empty($node->kcp_sni)) {
                $eff->kcp_sni = (string) $node->kcp_sni;
            }
            if (property_exists($node, 'kcp_bandwidth_mbps')) {
                $eff->kcp_bandwidth_mbps = (!empty($node->kcp_bandwidth_mbps) && (int) $node->kcp_bandwidth_mbps > 0)
                    ? (int) $node->kcp_bandwidth_mbps
                    : null;
            }
            if ($node->kcp_auto_fec !== null) {
                $eff->kcp_auto_fec = (bool) $node->kcp_auto_fec;
            }
            if (property_exists($node, 'kcp_auto_tune') && $node->kcp_auto_tune !== null) {
                $eff->kcp_auto_tune = (bool) $node->kcp_auto_tune;
            }
            if (property_exists($node, 'kcp_brutal_max_loss') && $node->kcp_brutal_max_loss !== null) {
                $eff->kcp_brutal_max_loss = (float) $node->kcp_brutal_max_loss;
            }
            if (!empty($node->kcp_psk)) {
                $eff->kcp_psk = (string) $node->kcp_psk;
            }
        } else {
            if (!empty($node->udp_port_start)) {
                $eff->udp_port_start = (int) $node->udp_port_start;
            }
            if (!empty($node->udp_port_end)) {
                $eff->udp_port_end = (int) $node->udp_port_end;
            }
            if ($node->tcp_listen_port !== null && (int) $node->tcp_listen_port > 0) {
                $eff->tcp_listen_port = (int) $node->tcp_listen_port;
            }
            if (!empty($node->look_mode)) {
                $eff->look_mode = (string) $node->look_mode;
            }
            if (!empty($node->look_site)) {
                $eff->look_site = (string) $node->look_site;
            }
            if (!empty($node->look_name)) {
                $eff->look_name = (string) $node->look_name;
            }
            if (!empty($node->hop_interval)) {
                $eff->hop_interval = (string) $node->hop_interval;
            }
            if (!empty($node->paths)) {
                $eff->paths = (int) $node->paths;
            }
            if ($node->streams_tcp !== null) {
                $eff->streams_tcp = (bool) $node->streams_tcp;
            }
            if (!empty($node->ymbk_transport)) {
                $eff->ymbk_transport = (string) $node->ymbk_transport;
            }
            if (!empty($node->ymbk_max_rate)) {
                $eff->ymbk_max_rate = (string) $node->ymbk_max_rate;
            }
            if (!empty($node->ymbk_window)) {
                $eff->ymbk_window = (string) $node->ymbk_window;
            }
            if (property_exists($node, 'ymbk_fec_target') && $node->ymbk_fec_target !== null) {
                $eff->ymbk_fec_target = (float) $node->ymbk_fec_target;
            }
            if (property_exists($node, 'ymbk_tail_repair') && $node->ymbk_tail_repair !== null) {
                $eff->ymbk_tail_repair = (bool) $node->ymbk_tail_repair;
            }
        }
        return $eff;
    }

    public static function renderNodeServerInstallCommand(object $server, object $node, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/node/' . (int) $node->id
            . '/install.sh?token=' . rawurlencode((string) $server->sync_token);
        return 'curl -fsSL "' . $url . '" | bash';
    }

    public static function renderNodeClientInstallCommand(object $server, object $node, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/node/' . (int) $node->id
            . '/install.ps1?token=' . rawurlencode((string) $server->sync_token);
        return 'irm "' . $url . '" | iex';
    }

    public static function renderNodeUninstallCommands(object $node): array
    {
        $nid = (int) $node->id;
        $landingUnit = "tsubasa-landing-node-{$nid}.service";
        $syncUnit = "yamabiko-node-{$nid}-sync";
        if ((string) $node->channel === 'kcp') {
            $unit = "kcp-over-tcp-node-{$nid}.service";
            $rcUnit = "kcp-over-tcp-node-{$nid}";
            $nftTable = "kcp_landing_node_{$nid}";
            return [
                'vps' => "systemctl disable --now {$unit} {$landingUnit} {$syncUnit}.timer {$syncUnit}.service 2>/dev/null || true; rc-service {$rcUnit} stop 2>/dev/null || true; rc-service tsubasa-landing-node-{$nid} stop 2>/dev/null || true; rc-update del {$rcUnit} default 2>/dev/null || true; rc-update del tsubasa-landing-node-{$nid} default 2>/dev/null || true; [ -f /etc/crontabs/root ] && sed -i '/{$syncUnit}.sh/d' /etc/crontabs/root || true; nft delete table inet {$nftTable} 2>/dev/null || true; rm -f /etc/systemd/system/{$unit} /etc/systemd/system/{$landingUnit} /etc/systemd/system/{$syncUnit}.timer /etc/systemd/system/{$syncUnit}.service /etc/init.d/{$rcUnit} /etc/init.d/tsubasa-landing-node-{$nid} /usr/local/bin/{$syncUnit}.sh /etc/kcp-over-tcp/node-{$nid}.yaml /etc/kcp-over-tcp/node-{$nid}.sha256 /etc/tsubasa/landing-node-{$nid}.json; command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload || true; echo \"{$rcUnit} uninstalled.\"",
                'windows' => "Unregister-ScheduledTask -TaskName 'KcpOverTcpAutoStart_node{$nid}' -Confirm:\$false -ErrorAction SilentlyContinue; Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like \"*\\kcp-over-tcp\\node-{$nid}*\" } | Stop-Process -Force -ErrorAction SilentlyContinue; Remove-Item -Recurse -Force \"\$env:LOCALAPPDATA\\kcp-over-tcp\\node-{$nid}\" -ErrorAction SilentlyContinue; Write-Host \"kcp-over-tcp node-{$nid} uninstalled.\"",
            ];
        }
        $nftTable = "tsubasa_landing_node_{$nid}";
        $guardTable = "tsubasa_guard_node_{$nid}";
        $faketcpSynTable = "tsubasa_faketcp_syn_node_{$nid}";
        return [
            'vps' => "systemctl disable --now tsubasa-node-{$nid}.service {$landingUnit} {$syncUnit}.timer {$syncUnit}.service tsubasa-node-{$nid}-peers-sync.timer tsubasa-node-{$nid}-peers-sync.service tsubasa-node-{$nid}-traffic-report.timer tsubasa-node-{$nid}-traffic-report.service ymbk-meter-node-{$nid}.service ymbk-meter-node-{$nid}-sync.timer ymbk-meter-node-{$nid}-sync.service 2>/dev/null || true; rc-service tsubasa-node-{$nid} stop 2>/dev/null || true; rc-service tsubasa-landing-node-{$nid} stop 2>/dev/null || true; rc-service ymbk-meter-node-{$nid} stop 2>/dev/null || true; rc-update del tsubasa-node-{$nid} default 2>/dev/null || true; rc-update del tsubasa-landing-node-{$nid} default 2>/dev/null || true; rc-update del ymbk-meter-node-{$nid} default 2>/dev/null || true; (crontab -l 2>/dev/null | grep -vE '({$syncUnit}\\.sh|tsubasa-node-{$nid}-peers-sync\\.sh|tsubasa-node-{$nid}-traffic-report\\.sh|ymbk-meter-node-{$nid}-sync\\.sh)' || true) | crontab - 2>/dev/null || true; nft delete table inet {$nftTable} 2>/dev/null || true; nft delete table inet {$guardTable} 2>/dev/null || true; nft delete table inet {$faketcpSynTable} 2>/dev/null || true; rm -f /etc/systemd/system/tsubasa-node-{$nid}.service /etc/systemd/system/{$landingUnit} /etc/systemd/system/{$syncUnit}.timer /etc/systemd/system/{$syncUnit}.service /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.timer /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.service /etc/systemd/system/tsubasa-node-{$nid}-traffic-report.timer /etc/systemd/system/tsubasa-node-{$nid}-traffic-report.service /etc/systemd/system/ymbk-meter-node-{$nid}.service /etc/systemd/system/ymbk-meter-node-{$nid}-sync.timer /etc/systemd/system/ymbk-meter-node-{$nid}-sync.service /etc/init.d/tsubasa-node-{$nid} /etc/init.d/tsubasa-landing-node-{$nid} /etc/init.d/ymbk-meter-node-{$nid} /usr/local/bin/{$syncUnit}.sh /usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh /usr/local/bin/tsubasa-node-{$nid}-traffic-report.sh /usr/local/bin/tsubasa-guard-node-{$nid}.sh /usr/local/bin/ymbk-meter-node-{$nid}-sync.sh /etc/tsubasa/landing-node-{$nid}.json /etc/tsubasa/node-{$nid}.sha256 /etc/tsubasa/node-{$nid}.curl /etc/tsubasa/peers-node-{$nid}.toml /etc/tsubasa/traffic-node-{$nid}.curl /etc/tsubasa/traffic-state-node-{$nid}.json /etc/ymbk-meter/node-{$nid}-users.json /etc/ymbk-meter/node-{$nid}.curl /etc/ymbk-meter/node-{$nid}.report /etc/ymbk-meter/nodes.d/node-{$nid}.json; [ -x /usr/local/bin/ymbk-meter-rebuild-config.sh ] && /usr/local/bin/ymbk-meter-rebuild-config.sh || true; command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload || true; echo \"tsubasa-node-{$nid} uninstalled.\"",
            'windows' => "Unregister-ScheduledTask -TaskName 'YamabikoAutoStart_node{$nid}' -Confirm:\$false -ErrorAction SilentlyContinue; Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like \"*\\Yamabiko\\node-{$nid}*\" } | Stop-Process -Force -ErrorAction SilentlyContinue; Remove-Item -Recurse -Force \"\$env:LOCALAPPDATA\\Yamabiko\\node-{$nid}\" -ErrorAction SilentlyContinue; Write-Host \"Yamabiko node-{$nid} uninstalled.\"",
        ];
    }

    /**
     * Parse and sanitize Yamabiko per-node domain landing rules.
     * Each rule: ['landing_id' => int, 'backup_landing_id' => ?int, 'domains' => string[]]
     */
    public static function parseLandingRules(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $lid = (int) ($item['landing_id'] ?? 0);
            if ($lid <= 0) {
                continue;
            }
            $bid = isset($item['backup_landing_id']) && $item['backup_landing_id'] !== null && (int) $item['backup_landing_id'] > 0
                ? (int) $item['backup_landing_id']
                : null;
            if ($bid === $lid) {
                $bid = null;
            }
            $domains = [];
            foreach ((array) ($item['domains'] ?? []) as $d) {
                $d = strtolower(trim((string) $d));
                if ($d === '' || strlen($d) > 253) {
                    continue;
                }
                if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $d)) {
                    continue;
                }
                $domains[$d] = $d;
            }
            if (!$domains) {
                continue;
            }
            $entry = [
                'landing_id' => $lid,
                'domains' => array_values(array_slice($domains, 0, 500)),
            ];
            if ($bid !== null) {
                $entry['backup_landing_id'] = $bid;
            }
            $out[] = $entry;
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    public static function landingClashPort(int $nid): int
    {
        return 29500 + ($nid % 500);
    }

    public static function landingLookBouncePort(int $nid): int
    {
        return 28000 + ($nid % 1000);
    }

    private static function parseLookSiteHostPort(string $lookSite): array
    {
        $raw = trim($lookSite);
        if ($raw === '') {
            $raw = self::DEFAULT_LOOK_SITE;
        }
        if (str_contains($raw, '@')) {
            [, $raw] = explode('@', $raw, 2);
            $raw = trim($raw);
        }
        if (str_starts_with($raw, '[')) {
            $end = strpos($raw, ']');
            if ($end !== false) {
                $host = substr($raw, 1, $end - 1);
                $rest = substr($raw, $end + 1);
                $port = (str_starts_with($rest, ':') && ctype_digit(substr($rest, 1))) ? (int) substr($rest, 1) : 443;
                return [$host !== '' ? $host : self::DEFAULT_LOOK_NAME, max(1, min(65535, $port))];
            }
        }
        $pos = strrpos($raw, ':');
        if ($pos !== false && ctype_digit(substr($raw, $pos + 1))) {
            $host = trim(substr($raw, 0, $pos));
            $port = (int) substr($raw, $pos + 1);
            return [$host !== '' ? $host : self::DEFAULT_LOOK_NAME, max(1, min(65535, $port))];
        }
        return [$raw, 443];
    }

    public static function landingClashSecret(object $server, int $nid): string
    {
        return substr(hash_hmac('sha256', "ymbk-landing-clash:{$nid}", (string) ($server->sync_token ?? '')), 0, 32);
    }

    private static function buildSingleSingboxOutbound(int $landingId, string $tag, string $ipPrefer = ''): ?array
    {
        if ($landingId <= 0) {
            return null;
        }
        $row = DB::table(\App\Onenew\LandingLibrary\Library::TABLE)
            ->where('id', $landingId)
            ->where('enabled', true)
            ->first();
        if (!$row) {
            return null;
        }
        $payload = \App\Onenew\LandingLibrary\Library::payload($row);
        $variant = $payload['variants']['singbox'] ?? null;
        if (!is_array($variant) || empty($variant['settings']) || !is_array($variant['settings'])) {
            return null;
        }
        if (($variant['protocol'] ?? '') === 'tsubasa') {
            return \App\Onenew\LandingLibrary\TsubasaBridge::singboxOutbound($landingId, $tag);
        }
        $outbound = $variant['settings'];
        if (empty($outbound['type']) && !empty($variant['protocol'])) {
            $outbound['type'] = (string) $variant['protocol'];
        }
        $outbound['tag'] = $tag;
        $prefVal = strtolower(trim($ipPrefer));
        if ($prefVal === 'v4') {
            $outbound['domain_strategy'] = 'prefer_ipv4';
        } elseif ($prefVal === 'v6') {
            $outbound['domain_strategy'] = 'prefer_ipv6';
        }
        return $outbound;
    }

    /**
     * Build sing-box config for a Yamabiko/kcp node with optional global + domain rules,
     * selector-based strict primary-priority failover (with backup -> never direct; without backup -> direct),
     * and loopback Clash API for zero-restart health probing & switching.
     */
    public static function buildNodeLandingSingboxConfig(object $node, int $redirPort, int $meterSocksPort = 0, ?array &$healthGroups = null, string $clashSecret = '', string $lookSite = '', bool $allowDirectIpPrefer = false): ?array
    {
        $nid = (int) ($node->id ?? 0);
        $ipPrefer = (string) ($node->ip_prefer ?? '');
        $outbounds = [];
        $selectors = [];
        $emittedTags = [];
        $groups = [];
        $useLookBounce = ($lookSite !== '' && $nid > 0 && (string) ($node->channel ?? 'yamabiko') === 'yamabiko');
        $rules = [];
        if ($useLookBounce) {
            // Keep unauthenticated -look-site fallback strictly direct and unsniffed so redirect sniffing
            // cannot turn -tcp-listen into an open SNI proxy through the residential landing.
            $rules[] = ['inbound' => ['ymbk-look-bounce'], 'outbound' => 'direct'];
        }
        $rules[] = ['ip_is_private' => true, 'action' => 'reject'];
        $rules[] = ['ip_cidr' => ['100.64.0.0/10', '169.254.0.0/16', 'fc00::/7', 'fe80::/10'], 'action' => 'reject'];
        $routeGroupRules = self::compileNodeRouteGroupRules($node);
        $hasRouteGroupRules = !empty($routeGroupRules['block']) || !empty($routeGroupRules['direct']);
        foreach ($routeGroupRules['block'] as $rgRule) {
            $rules[] = $rgRule;
        }

        $hasGlobal = false;
        $finalTag = 'direct';
        if ((bool) ($node->landing_enabled ?? false)) {
            $globalId = (int) ($node->landing_id ?? 0);
            $globalOut = self::buildSingleSingboxOutbound($globalId, 'landing', $ipPrefer);
            if ($globalOut !== null) {
                $outbounds[] = $globalOut;
                $emittedTags['landing'] = true;
                $hasGlobal = true;
                $globalBackupId = isset($node->landing_backup_id) && (int) $node->landing_backup_id > 0 && (int) $node->landing_backup_id !== $globalId
                    ? (int) $node->landing_backup_id
                    : 0;
                $backupOut = $globalBackupId > 0 ? self::buildSingleSingboxOutbound($globalBackupId, 'landing_backup', $ipPrefer) : null;
                if ($backupOut !== null) {
                    $outbounds[] = $backupOut;
                    $emittedTags['landing_backup'] = true;
                    // With backup: strictly NEVER include 'direct' in selector.
                    $selectors[] = ['type' => 'selector', 'tag' => 'landing_sel', 'outbounds' => ['landing', 'landing_backup'], 'default' => 'landing'];
                    $groups[] = ['key' => 'global', 'sel' => 'landing_sel', 'primary' => 'landing', 'backup' => 'landing_backup', 'primary_id' => $globalId, 'backup_id' => $globalBackupId];
                } else {
                    // Without backup: allow fallback to 'direct', strict failback to 'landing'.
                    $selectors[] = ['type' => 'selector', 'tag' => 'landing_sel', 'outbounds' => ['landing', 'direct'], 'default' => 'landing'];
                    $groups[] = ['key' => 'global', 'sel' => 'landing_sel', 'primary' => 'landing', 'backup' => '', 'primary_id' => $globalId, 'backup_id' => 0];
                }
                $finalTag = 'landing_sel';
            }
        }

        $hasRules = false;
        foreach (self::parseLandingRules($node->landing_rules ?? null) as $rIdx => $rule) {
            $lid = $rule['landing_id'];
            $pTag = 'landing_r_' . $lid;
            if (!isset($emittedTags[$pTag])) {
                $rOut = self::buildSingleSingboxOutbound($lid, $pTag, $ipPrefer);
                if ($rOut === null) {
                    continue;
                }
                $outbounds[] = $rOut;
                $emittedTags[$pTag] = true;
            }
            $bid = (int) ($rule['backup_landing_id'] ?? 0);
            $bTag = '';
            if ($bid > 0 && $bid !== $lid) {
                $candTag = 'landing_r_' . $bid;
                if (!isset($emittedTags[$candTag])) {
                    $bOut = self::buildSingleSingboxOutbound($bid, $candTag, $ipPrefer);
                    if ($bOut !== null) {
                        $outbounds[] = $bOut;
                        $emittedTags[$candTag] = true;
                        $bTag = $candTag;
                    }
                } else {
                    $bTag = $candTag;
                }
            }
            $selTag = 'landing_r_sel_' . $rIdx;
            if ($bTag !== '') {
                $selectors[] = ['type' => 'selector', 'tag' => $selTag, 'outbounds' => [$pTag, $bTag], 'default' => $pTag];
                $groups[] = ['key' => 'rule_' . $rIdx, 'sel' => $selTag, 'primary' => $pTag, 'backup' => $bTag, 'primary_id' => $lid, 'backup_id' => $bid];
            } else {
                $selectors[] = ['type' => 'selector', 'tag' => $selTag, 'outbounds' => [$pTag, 'direct'], 'default' => $pTag];
                $groups[] = ['key' => 'rule_' . $rIdx, 'sel' => $selTag, 'primary' => $pTag, 'backup' => '', 'primary_id' => $lid, 'backup_id' => 0];
            }
            $rules[] = [
                'domain_suffix' => $rule['domains'],
                'outbound' => $selTag,
            ];
            $hasRules = true;
        }

        foreach ($routeGroupRules['direct'] as $rgRule) {
            $rules[] = $rgRule;
        }

        $prefVal = strtolower(trim($ipPrefer));
        if (!$hasGlobal && !$hasRules) {
            $healthGroups = [];
            $wantDirectIpPrefer = $allowDirectIpPrefer && in_array($prefVal, ['v4', 'v6'], true);
            $emitDirectResolve = in_array($prefVal, ['v4', 'v6'], true) && ($wantDirectIpPrefer || $hasRouteGroupRules);
            if (!$hasRouteGroupRules && !$wantDirectIpPrefer) {
                return null;
            }
            $directRedirect = [
                'type' => 'redirect',
                'tag' => 'ymbk-node-redirect',
                'listen' => '::',
                'listen_port' => $redirPort,
            ];
            if ($emitDirectResolve) {
                // Restore sniffed FQDN so sing-box action:resolve (ipv4_only/ipv6_only) applies on redirect.
                $directRedirect['sniff'] = true;
                $directRedirect['sniff_override_destination'] = true;
            }
            $directInbounds = [$directRedirect];
            $directSniff = ['ymbk-node-redirect'];
            if ($meterSocksPort > 0) {
                $directInbounds[] = [
                    'type' => 'socks',
                    'tag' => 'ymbk-meter-socks',
                    'listen' => '127.0.0.1',
                    'listen_port' => $meterSocksPort,
                ];
                $directSniff[] = 'ymbk-meter-socks';
            }
            if ($useLookBounce) {
                [$lookHost, $lookPort] = self::parseLookSiteHostPort($lookSite);
                $directInbounds[] = [
                    'type' => 'direct',
                    'tag' => 'ymbk-look-bounce',
                    'listen' => '127.0.0.1',
                    'listen_port' => self::landingLookBouncePort($nid),
                    'override_address' => $lookHost,
                    'override_port' => $lookPort,
                ];
            }
            $directRules = [
                ['inbound' => $directSniff, 'action' => 'sniff'],
            ];
            if ($emitDirectResolve) {
                $directRules[] = ['inbound' => $directSniff, 'action' => 'resolve', 'strategy' => $prefVal === 'v4' ? 'ipv4_only' : 'ipv6_only'];
            }
            if ($useLookBounce) {
                $directRules[] = ['inbound' => ['ymbk-look-bounce'], 'outbound' => 'direct'];
            }
            if ($emitDirectResolve) {
                if ($prefVal === 'v4') {
                    $directRules[] = ['inbound' => $directSniff, 'ip_cidr' => ['::/0'], 'action' => 'reject'];
                } elseif ($prefVal === 'v6') {
                    $directRules[] = ['inbound' => $directSniff, 'ip_cidr' => ['0.0.0.0/0'], 'action' => 'reject'];
                }
            }
            $directRules[] = ['ip_is_private' => true, 'action' => 'reject'];
            $directRules[] = ['ip_cidr' => ['100.64.0.0/10', '169.254.0.0/16', 'fc00::/7', 'fe80::/10'], 'action' => 'reject'];
            foreach ($routeGroupRules['block'] as $rgRule) {
                $directRules[] = $rgRule;
            }
            foreach ($routeGroupRules['direct'] as $rgRule) {
                $directRules[] = $rgRule;
            }
            return [
                'log' => ['level' => 'warn', 'timestamp' => true],
                'inbounds' => $directInbounds,
                'outbounds' => [
                    ['type' => 'direct', 'tag' => 'direct'],
                ],
                'route' => [
                    'rules' => $directRules,
                    'final' => 'direct',
                ],
            ];
        }

        $healthGroups = $groups;
        $outbounds = array_merge($selectors, $outbounds, [['type' => 'direct', 'tag' => 'direct']]);

        $inbounds = [
            [
                'type' => 'redirect',
                'tag' => 'ymbk-node-redirect',
                'listen' => '::',
                'listen_port' => $redirPort,
                'sniff' => true,
                'sniff_override_destination' => true,
            ],
        ];
        $sniffInbounds = ['ymbk-node-redirect'];
        if ($meterSocksPort > 0) {
            $inbounds[] = [
                'type' => 'socks',
                'tag' => 'ymbk-meter-socks',
                'listen' => '127.0.0.1',
                'listen_port' => $meterSocksPort,
            ];
            $sniffInbounds[] = 'ymbk-meter-socks';
        }
        if ($useLookBounce) {
            [$lookHost, $lookPort] = self::parseLookSiteHostPort($lookSite);
            $inbounds[] = [
                'type' => 'direct',
                'tag' => 'ymbk-look-bounce',
                'listen' => '127.0.0.1',
                'listen_port' => self::landingLookBouncePort($nid),
                'override_address' => $lookHost,
                'override_port' => $lookPort,
            ];
        }
        $prefVal = strtolower(trim($ipPrefer));
        $hasSocksLanding = false;
        foreach ($outbounds as $ob) {
            if (is_array($ob) && strtolower((string) ($ob['type'] ?? '')) === 'socks') {
                $hasSocksLanding = true;
                break;
            }
        }
        $resolveRules = [];
        if ($prefVal === 'v4') {
            $resolveRules[] = ['inbound' => $sniffInbounds, 'action' => 'resolve', 'strategy' => 'ipv4_only'];
            $resolveRules[] = ['inbound' => $sniffInbounds, 'ip_cidr' => ['::/0'], 'action' => 'reject'];
        } elseif ($prefVal === 'v6') {
            $resolveRules[] = ['inbound' => $sniffInbounds, 'action' => 'resolve', 'strategy' => 'ipv6_only'];
            $resolveRules[] = ['inbound' => $sniffInbounds, 'ip_cidr' => ['0.0.0.0/0'], 'action' => 'reject'];
        } elseif ($hasSocksLanding) {
            // Resolve locally before sending to SOCKS5 landings so upstream domain-based
            // blocks (0x02) and IPv6-less proxies (0x01) do not break ChatGPT/OpenAI.
            $resolveRules[] = ['inbound' => $sniffInbounds, 'action' => 'resolve', 'strategy' => 'prefer_ipv4'];
        }
        $rules = array_merge(
            [['inbound' => $sniffInbounds, 'action' => 'sniff']],
            $resolveRules,
            $rules
        );

        $cfg = [
            'log' => ['level' => 'warn', 'timestamp' => true],
            'inbounds' => $inbounds,
            'outbounds' => $outbounds,
            'route' => [
                'rules' => $rules,
                'final' => $finalTag,
            ],
        ];
        if ($clashSecret !== '' && $nid > 0) {
            $cfg['experimental'] = [
                'clash_api' => [
                    'external_controller' => '127.0.0.1:' . self::landingClashPort($nid),
                    'secret' => $clashSecret,
                ],
            ];
        }
        return $cfg;
    }

    private static function renderLandingHealthInstallBlock(int $nid, string $panelUrl, object $server, array $healthGroups, string $clashSecret): string
    {
        if (!$healthGroups || $clashSecret === '') {
            return '';
        }
        $clashPort = self::landingClashPort($nid);
        $reportUrl = rtrim($panelUrl, '/') . '/api/onenew/yamabiko/node/' . $nid . '/landing-health';
        $syncToken = (string) ($server->sync_token ?? '');
        $unit = "tsubasa-landing-health-node-{$nid}";
        $scriptPath = "/usr/local/bin/{$unit}.sh";
        $clashCurl = "/etc/tsubasa/landing-health-node-{$nid}.curl";
        $reportCurl = "/etc/tsubasa/landing-health-node-{$nid}-report.curl";
        $stateFile = "/run/{$unit}.state";
        $lines = [];
        foreach ($healthGroups as $g) {
            $lines[] = implode('|', [$g['key'], $g['sel'], $g['primary'], $g['backup'], (int) $g['primary_id'], (int) $g['backup_id']]);
        }
        $groupsText = implode("\n", $lines);

        return <<<HBLK
TMP_HC=\$(mktemp)
cat > "\$TMP_HC" <<'EOF_HC'
header = "Authorization: Bearer {$clashSecret}"
EOF_HC
if [ ! -f {$clashCurl} ] || ! cmp -s "\$TMP_HC" {$clashCurl}; then
  install -m 0600 "\$TMP_HC" {$clashCurl}
fi
rm -f "\$TMP_HC"
TMP_HR=\$(mktemp)
cat > "\$TMP_HR" <<'EOF_HR'
url = "{$reportUrl}"
header = "Authorization: Bearer {$syncToken}"
header = "Content-Type: application/json"
EOF_HR
if [ ! -f {$reportCurl} ] || ! cmp -s "\$TMP_HR" {$reportCurl}; then
  install -m 0600 "\$TMP_HR" {$reportCurl}
fi
rm -f "\$TMP_HR"
TMP_HS=\$(mktemp)
cat > "\$TMP_HS" <<'EOF_HS'
#!/usr/bin/env bash
set -euo pipefail
CLASH_PORT="{$clashPort}"
CLASH_CURL="{$clashCurl}"
REPORT_CURL="{$reportCurl}"
STATE_FILE="/run/tsubasa-landing-health-node-{$nid}.state"
LANDING_GROUPS='{$groupsText}'
PROBE_URL="https%3A%2F%2Fcp.cloudflare.com%2Fgenerate_204"

probe_delay() {
  local tag="\$1"
  local out
  out=\$(curl -fsS --max-time 8 -K "\$CLASH_CURL" "http://127.0.0.1:\${CLASH_PORT}/proxies/\${tag}/delay?url=\${PROBE_URL}&timeout=5000" 2>/dev/null || true)
  echo "\$out" | sed -n 's/.*"delay"[[:space:]]*:[[:space:]]*\\([0-9][0-9]*\\).*/\\1/p' | head -n1 || true
}

get_now() {
  local sel="\$1"
  local out
  out=\$(curl -fsS --max-time 4 -K "\$CLASH_CURL" "http://127.0.0.1:\${CLASH_PORT}/proxies/\${sel}" 2>/dev/null || true)
  echo "\$out" | sed -n 's/.*"now"[[:space:]]*:[[:space:]]*"\\([^"]*\\)".*/\\1/p' | head -n1 || true
}

switch_to() {
  local sel="\$1"
  local target="\$2"
  curl -fsS --max-time 5 -K "\$CLASH_CURL" -X PUT -H 'Content-Type: application/json' -d "{\"name\":\"\${target}\"}" "http://127.0.0.1:\${CLASH_PORT}/proxies/\${sel}" >/dev/null 2>&1 || true
}

TMP_STATE=\$(mktemp)
trap 'rm -f "\$TMP_STATE"' EXIT
JSON_ITEMS=""

for ROW in \$LANDING_GROUPS; do
  [ -z "\$ROW" ] && continue
  IFS='|' read -r KEY SEL PRIMARY BACKUP PID BID <<< "\$ROW"
  [ -z "\$KEY" ] && continue
  FAIL=0; OK=0
  if [ -f "\$STATE_FILE" ]; then
    OLD=\$(grep "^\${KEY}|" "\$STATE_FILE" | head -n1 || true)
    if [ -n "\$OLD" ]; then
      FAIL=\$(echo "\$OLD" | cut -d'|' -f3)
      OK=\$(echo "\$OLD" | cut -d'|' -f4)
    fi
  fi
  FAIL=\${FAIL:-0}; OK=\${OK:-0}
  ACTUAL=\$(get_now "\$SEL")
  ACTIVE="\${ACTUAL:-\$PRIMARY}"

  PDELAY=\$(probe_delay "\$PRIMARY")
  POK="false"; PMS="null"
  if [ -n "\$PDELAY" ] && [ "\$PDELAY" -gt 0 ] 2>/dev/null; then
    POK="true"; PMS="\$PDELAY"
  fi

  BOK="null"; BMS="null"
  if [ -n "\$BACKUP" ]; then
    BDELAY=\$(probe_delay "\$BACKUP")
    if [ -n "\$BDELAY" ] && [ "\$BDELAY" -gt 0 ] 2>/dev/null; then
      BOK="true"; BMS="\$BDELAY"
    else
      BOK="false"; BMS="null"
    fi
  fi

  if [ "\$POK" = "true" ]; then
    FAIL=0
    OK=\$((OK + 1))
    if [ "\$ACTIVE" != "\$PRIMARY" ] && [ "\$OK" -ge 2 ]; then
      switch_to "\$SEL" "\$PRIMARY"
      ACTIVE="\$PRIMARY"
    fi
  else
    OK=0
    FAIL=\$((FAIL + 1))
    if [ "\$ACTIVE" = "\$PRIMARY" ] && [ "\$FAIL" -ge 2 ]; then
      if [ -n "\$BACKUP" ]; then
        if [ "\$BOK" = "true" ]; then
          switch_to "\$SEL" "\$BACKUP"
          ACTIVE="\$BACKUP"
        fi
      else
        switch_to "\$SEL" "direct"
        ACTIVE="direct"
      fi
    fi
  fi

  ROLE="primary"
  if [ "\$ACTIVE" = "direct" ]; then
    ROLE="direct"
  elif [ -n "\$BACKUP" ] && [ "\$ACTIVE" = "\$BACKUP" ]; then
    ROLE="backup"
  fi

  echo "\${KEY}|\${ROLE}|\${FAIL}|\${OK}" >> "\$TMP_STATE"
  ITEM="\"\${KEY}\":{\"active\":\"\${ROLE}\",\"primary_id\":\${PID},\"backup_id\":\${BID},\"primary_ok\":\${POK},\"primary_ms\":\${PMS},\"backup_ok\":\${BOK},\"backup_ms\":\${BMS},\"fail_streak\":\${FAIL},\"ok_streak\":\${OK}}"
  if [ -z "\$JSON_ITEMS" ]; then
    JSON_ITEMS="\$ITEM"
  else
    JSON_ITEMS="\${JSON_ITEMS},\${ITEM}"
  fi
done

mv -f "\$TMP_STATE" "\$STATE_FILE"
if [ -n "\$JSON_ITEMS" ]; then
  curl -fsS --max-time 10 -K "\$REPORT_CURL" -X POST -d "{\"groups\":{\${JSON_ITEMS}}}" >/dev/null 2>&1 || true
fi
EOF_HS
LH_SCRIPT_CHANGED=0
if [ ! -f {$scriptPath} ] || ! cmp -s "\$TMP_HS" {$scriptPath}; then
  install -m 0700 "\$TMP_HS" {$scriptPath}
  LH_SCRIPT_CHANGED=1
fi
rm -f "\$TMP_HS"
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_HUS=\$(mktemp)
  TMP_HUT=\$(mktemp)
  cat > "\$TMP_HUS" <<'EOF_HUS'
[Unit]
Description=Landing Health Probe ({$nid})
After=network-online.target tsubasa-landing-node-{$nid}.service

[Service]
Type=oneshot
ExecStart={$scriptPath}
EOF_HUS
  cat > "\$TMP_HUT" <<'EOF_HUT'
[Unit]
Description=Landing Health Probe Timer ({$nid})

[Timer]
OnBootSec=20s
OnUnitActiveSec=30s
AccuracySec=2s

[Install]
WantedBy=timers.target
EOF_HUT
  LH_UNIT_CHANGED=0
  if [ ! -f /etc/systemd/system/{$unit}.service ] || ! cmp -s "\$TMP_HUS" /etc/systemd/system/{$unit}.service; then
    install -m 0600 "\$TMP_HUS" /etc/systemd/system/{$unit}.service
    LH_UNIT_CHANGED=1
  fi
  if [ ! -f /etc/systemd/system/{$unit}.timer ] || ! cmp -s "\$TMP_HUT" /etc/systemd/system/{$unit}.timer; then
    install -m 0600 "\$TMP_HUT" /etc/systemd/system/{$unit}.timer
    LH_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_HUS" "\$TMP_HUT"
  if [ "\$LH_UNIT_CHANGED" = "1" ]; then
    systemctl daemon-reload
  fi
  if [ "\$LH_UNIT_CHANGED" = "1" ] || ! systemctl is-active --quiet {$unit}.timer; then
    systemctl enable --now {$unit}.timer >/dev/null 2>&1 || true
  fi
  if [ "\$LH_SCRIPT_CHANGED" = "1" ] || [ "\${LANDING_CFG_CHANGED:-0}" = "1" ]; then
    systemctl start --no-block {$unit}.service >/dev/null 2>&1 || true
  fi
else
  mkdir -p /etc/crontabs
  touch /etc/crontabs/root
  sed -i '/{$unit}\.sh/d' /etc/crontabs/root
  echo "* * * * * {$scriptPath} >/dev/null 2>&1" >> /etc/crontabs/root
  rc-service crond restart >/dev/null 2>&1 || rc-service crond start >/dev/null 2>&1 || true
fi
HBLK;
    }

    private static function renderLandingHealthCleanupBlock(int $nid): string
    {
        $unit = "tsubasa-landing-health-node-{$nid}";
        return <<<HCBLK
if [ "\$INIT_SYS" = "systemd" ]; then
  systemctl disable --now {$unit}.timer {$unit}.service 2>/dev/null || true
  rm -f /etc/systemd/system/{$unit}.timer /etc/systemd/system/{$unit}.service
else
  if [ -f /etc/crontabs/root ]; then
    sed -i '/{$unit}\.sh/d' /etc/crontabs/root
  fi
fi
rm -f /usr/local/bin/{$unit}.sh /etc/tsubasa/landing-health-node-{$nid}.curl /etc/tsubasa/landing-health-node-{$nid}-report.curl /run/{$unit}.state
HCBLK;
    }

    /**
     * @return int[]
     */
    private static function collectNodeReferencedLandingIds(object $node): array
    {
        $ids = [];
        if ((bool) ($node->landing_enabled ?? false)) {
            $primary = (int) ($node->landing_id ?? 0);
            if ($primary > 0) {
                $ids[$primary] = true;
            }
            $backup = (int) ($node->landing_backup_id ?? 0);
            if ($backup > 0) {
                $ids[$backup] = true;
            }
        }
        if (!empty($node->landing_rules)) {
            foreach (self::parseLandingRules($node->landing_rules) as $rule) {
                $rLid = (int) ($rule['landing_id'] ?? 0);
                if ($rLid > 0) {
                    $ids[$rLid] = true;
                }
                $rBid = (int) ($rule['backup_landing_id'] ?? 0);
                if ($rBid > 0) {
                    $ids[$rBid] = true;
                }
            }
        }
        ksort($ids);
        return array_keys($ids);
    }

    /**
     * Return enabled tsubasa:// landings referenced by either Yamabiko nodes on this server
     * or Caddy (v2_server) nodes on this server's linked machine_id.
     *
     * @return array<int, array{row: object, payload: array}>
     */
    public static function referencedTsubasaLandingsForServer(object $server): array
    {
        if (!Schema::hasTable(\App\Onenew\LandingLibrary\Library::TABLE)) {
            return [];
        }
        $ids = [];
        $ymbkNodes = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $server->id)
            ->whereNull('alias_of')
            ->where('enabled', true)
            ->get(['landing_enabled', 'landing_id', 'landing_backup_id', 'landing_rules']);
        foreach ($ymbkNodes as $n) {
            foreach (self::collectNodeReferencedLandingIds($n) as $lid) {
                $ids[$lid] = true;
            }
        }
        $machineId = (int) ($server->machine_id ?? 0);
        if ($machineId > 0 && Schema::hasTable('v2_server') && Schema::hasColumn('v2_server', 'onenew_landing_bindings')) {
            $caddyRows = DB::table('v2_server')
                ->where('machine_id', $machineId)
                ->where('enabled', true)
                ->whereNotNull('onenew_landing_bindings')
                ->get(['onenew_landing_bindings']);
            foreach ($caddyRows as $cr) {
                $bindings = is_string($cr->onenew_landing_bindings)
                    ? json_decode($cr->onenew_landing_bindings, true)
                    : $cr->onenew_landing_bindings;
                if (!is_array($bindings)) {
                    continue;
                }
                foreach ($bindings as $b) {
                    if (!is_array($b)) {
                        continue;
                    }
                    $bLid = (int) ($b['landing_id'] ?? 0);
                    if ($bLid > 0) {
                        $ids[$bLid] = true;
                    }
                    $bBid = (int) ($b['backup_landing_id'] ?? 0);
                    if ($bBid > 0) {
                        $ids[$bBid] = true;
                    }
                }
            }
        }
        if (!$ids) {
            return [];
        }
        ksort($ids);
        $rows = DB::table(\App\Onenew\LandingLibrary\Library::TABLE)
            ->whereIn('id', array_keys($ids))
            ->where('enabled', true)
            ->orderBy('id')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $payload = \App\Onenew\LandingLibrary\Library::payload($row);
            if (\App\Onenew\LandingLibrary\TsubasaBridge::isTsubasaPayload($payload)) {
                $out[(int) $row->id] = ['row' => $row, 'payload' => $payload];
            }
        }
        return $out;
    }

    /**
     * Render a bash block that installs/updates/starts a single loopback-only
     * yamabiko SOCKS5 bridge service for a tsubasa:// landing.
     */
    public static function renderTsubasaBridgeBlock(int $landingId, array $payload): string
    {
        $port = \App\Onenew\LandingLibrary\TsubasaBridge::portForLanding($landingId);
        $toml = \App\Onenew\LandingLibrary\TsubasaBridge::renderBridgeToml($landingId, $payload);
        $ver = \App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_VERSION;
        $amd64Url = \App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_AMD64_URL;
        $amd64Sha = \App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_AMD64_SHA256;
        $arm64Url = \App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_ARM64_URL;
        $arm64Sha = \App\Onenew\LandingLibrary\TsubasaBridge::YAMABIKO_BRIDGE_ARM64_SHA256;
        $rcUnit = "tsubasa-landing-bridge-{$landingId}";
        $unit = "{$rcUnit}.service";
        $tomlPath = "/etc/tsubasa/landing-bridge-{$landingId}.toml";

        return <<<BBLK
BR_TOTAL_MB=\$(awk '/^MemTotal:/ {print int(\$2/1024)}' /proc/meminfo 2>/dev/null || echo 1024)
BR_TOTAL_MB=\${BR_TOTAL_MB:-1024}
if [ "\$BR_TOTAL_MB" -le 768 ] 2>/dev/null; then
  BR_GOMEM="128MiB"; BR_MEMMAX="192M"
elif [ "\$BR_TOTAL_MB" -le 1536 ] 2>/dev/null; then
  BR_GOMEM="192MiB"; BR_MEMMAX="256M"
else
  BR_GOMEM="256MiB"; BR_MEMMAX=""
fi
BR_CUR_VER=\$(cat /etc/tsubasa/.yamabiko-bridge-version 2>/dev/null || echo "")
BR_UPDATED=0
if [ ! -x /usr/local/bin/yamabiko-bridge ] || [ "\$BR_CUR_VER" != "{$ver}" ]; then
  echo "[bridge] Downloading yamabiko {$ver}..."
  BR_ARCH=\$(uname -m)
  case "\$BR_ARCH" in
    x86_64|amd64) BR_URL="{$amd64Url}"; BR_EXPECTED_SHA="{$amd64Sha}" ;;
    aarch64|arm64) BR_URL="{$arm64Url}"; BR_EXPECTED_SHA="{$arm64Sha}" ;;
    *) echo "ERROR: Unsupported arch for yamabiko-bridge: \$BR_ARCH" >&2; exit 1 ;;
  esac
  TMP_BR=\$(mktemp -d)
  curl -fSL --max-time 60 "\$BR_URL" -o "\$TMP_BR/yb.tar.gz"
  if command -v sha256sum >/dev/null 2>&1; then
    BR_ACTUAL_SHA=\$(sha256sum "\$TMP_BR/yb.tar.gz" | awk '{print \$1}')
    if [ "\$BR_ACTUAL_SHA" != "\$BR_EXPECTED_SHA" ]; then
      echo "ERROR: yamabiko archive SHA-256 mismatch (got \$BR_ACTUAL_SHA, want \$BR_EXPECTED_SHA)" >&2
      rm -rf "\$TMP_BR"
      exit 1
    fi
  fi
  tar -xzf "\$TMP_BR/yb.tar.gz" -C "\$TMP_BR"
  BIN_BR=\$(find "\$TMP_BR" -type f -name 'yamabiko' | head -n1 || true)
  [ -n "\$BIN_BR" ] || { echo "ERROR: yamabiko binary not found in archive" >&2; rm -rf "\$TMP_BR"; exit 1; }
  install -m 0755 "\$BIN_BR" /usr/local/bin/yamabiko-bridge.new
  mv -f /usr/local/bin/yamabiko-bridge.new /usr/local/bin/yamabiko-bridge
  mkdir -p /etc/tsubasa
  chmod 700 /etc/tsubasa
  echo "{$ver}" > /etc/tsubasa/.yamabiko-bridge-version
  rm -rf "\$TMP_BR"
  BR_UPDATED=1
fi
mkdir -p /etc/tsubasa
chmod 700 /etc/tsubasa
TMP_BR_TOML=\$(mktemp)
cat > "\$TMP_BR_TOML" <<'EOF_BR_TOML'
{$toml}
EOF_BR_TOML
chmod 600 "\$TMP_BR_TOML"
if ! /usr/local/bin/yamabiko-bridge -check -config "\$TMP_BR_TOML"; then
  echo "ERROR: yamabiko-bridge -check failed for landing {$landingId}; aborting without interrupting running bridge." >&2
  rm -f "\$TMP_BR_TOML"
  exit 1
fi
BR_CFG_CHANGED=0
if [ ! -f {$tomlPath} ] || ! cmp -s "\$TMP_BR_TOML" {$tomlPath}; then
  install -m 0600 "\$TMP_BR_TOML" {$tomlPath}
  BR_CFG_CHANGED=1
fi
rm -f "\$TMP_BR_TOML"
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_BR_UNIT=\$(mktemp)
  cat > "\$TMP_BR_UNIT" <<EOF_BR_U
[Unit]
Description=Tsubasa Landing Bridge ({$landingId})
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/yamabiko-bridge -config {$tomlPath}
Restart=always
RestartSec=3
LimitNOFILE=65536
UMask=0077

[Install]
WantedBy=multi-user.target
EOF_BR_U
  sed -i "/^RestartSec=3$/a Environment=\"GOMEMLIMIT=\${BR_GOMEM}\"" "\$TMP_BR_UNIT"
  if [ -n "\$BR_MEMMAX" ]; then
    sed -i "/^RestartSec=3$/a MemoryMax=\${BR_MEMMAX}" "\$TMP_BR_UNIT"
  fi
  BR_UNIT_CHANGED=0
  if [ ! -f /etc/systemd/system/{$unit} ] || ! cmp -s "\$TMP_BR_UNIT" /etc/systemd/system/{$unit}; then
    install -m 0600 "\$TMP_BR_UNIT" /etc/systemd/system/{$unit}
    BR_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_BR_UNIT"
  if [ "\$BR_UNIT_CHANGED" = "1" ]; then
    systemctl daemon-reload
    systemctl enable {$unit} >/dev/null 2>&1 || true
  fi
  if [ "\$BR_UPDATED" = "1" ] || [ "\$BR_CFG_CHANGED" = "1" ] || [ "\$BR_UNIT_CHANGED" = "1" ] || ! systemctl is-active --quiet {$unit}; then
    systemctl restart {$unit}
  fi
else
  TMP_RC_BR=\$(mktemp)
  cat > "\$TMP_RC_BR" <<EOF_RC_BR
#!/sbin/openrc-run
name="{$rcUnit}"
description="Tsubasa Landing Bridge ({$landingId})"
command="/usr/local/bin/yamabiko-bridge"
command_args="-config {$tomlPath}"
command_background="yes"
pidfile="/run/\\\${RC_SVCNAME}.pid"
output_log="/var/log/{$rcUnit}.log"
error_log="/var/log/{$rcUnit}.log"
depend() { need net; }
EOF_RC_BR
  sed -i "/^depend()/i export GOMEMLIMIT=\"\${BR_GOMEM}\"" "\$TMP_RC_BR"
  BR_UNIT_CHANGED=0
  if [ ! -f /etc/init.d/{$rcUnit} ] || ! cmp -s "\$TMP_RC_BR" /etc/init.d/{$rcUnit}; then
    install -m 0755 "\$TMP_RC_BR" /etc/init.d/{$rcUnit}
    BR_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_RC_BR"
  rc-update add {$rcUnit} default >/dev/null 2>&1 || true
  if [ "\$BR_UPDATED" = "1" ] || [ "\$BR_CFG_CHANGED" = "1" ] || [ "\$BR_UNIT_CHANGED" = "1" ] || ! rc-service {$rcUnit} status >/dev/null 2>&1; then
    rc-service {$rcUnit} restart
  fi
fi
echo "[bridge] {$rcUnit} active on 127.0.0.1:{$port}."
BBLK;
    }

    public static function renderTsubasaBridgeInstallScript(object $server, int $landingId, array $payload): string
    {
        $block = self::renderTsubasaBridgeBlock($landingId, $payload);
        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [ "\$(id -u)" -ne 0 ]; then echo "ERROR: Please run as root." >&2; exit 1; fi
if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  INIT_SYS=systemd
elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
  INIT_SYS=openrc
else
  echo "ERROR: Unsupported init system (need systemd or OpenRC)." >&2
  exit 1
fi
umask 0077
{$block}
BASH;
    }

    /**
     * @return array<int, array{id: int|string, channel: string, sha256: string, install_url: string}>
     */
    public static function buildServerSyncManifest(object $server, string $panelUrl, bool $includeBridges = false): array
    {
        $rows = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $server->id)
            ->whereNull('alias_of')
            ->where('enabled', true)
            ->orderBy('sort')
            ->orderBy('id')
            ->get();
        $out = [];
        foreach ($rows as $n) {
            $nid = (int) $n->id;
            $script = self::renderNodeServerInstallScript($server, $n, $panelUrl);
            $out[] = [
                'id' => $nid,
                'channel' => (string) $n->channel,
                'sha256' => hash('sha256', $script),
                'install_url' => rtrim($panelUrl, '/') . '/api/onenew/yamabiko/node/' . $nid . '/install.sh?token=' . rawurlencode((string) $server->sync_token),
            ];
        }
        if ($includeBridges) {
            $base = rtrim($panelUrl, '/');
            $sid = (int) $server->id;
            $tok = rawurlencode((string) $server->sync_token);
            foreach (self::referencedTsubasaLandingsForServer($server) as $lid => $entry) {
                $script = self::renderTsubasaBridgeInstallScript($server, $lid, $entry['payload']);
                $out[] = [
                    'id' => 'bridge-' . $lid,
                    'channel' => 'tsubasa-bridge',
                    'sha256' => hash('sha256', $script),
                    'install_url' => "{$base}/api/onenew/yamabiko/server/{$sid}/tsubasa-bridge/{$lid}/install.sh?token={$tok}",
                ];
            }
        }
        return $out;
    }

    private static function renderMasterSyncWorkerBody(object $server, string $panelUrl): string
    {
        $sid = (int) $server->id;
        $base = rtrim($panelUrl, '/');
        $tok = (string) $server->sync_token;
        $nodeBaseUrl = "{$base}/api/onenew/yamabiko/node";

        return <<<'EOF_W'
#!/usr/bin/env bash
# ymbk-server-sync-v7
set -euo pipefail
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/ymbk-server-__SID__-sync.lock
  if [ "${YMBK_SYNC_WAIT:-0}" = "1" ]; then
    flock -w 60 9 || exit 1
  else
    flock -n 9 || exit 0
  fi
fi
DIR="/etc/ymbk-server"
LOG_FILE="/var/log/ymbk-server-__SID__-sync.log"
CURL_CFG="$DIR/server-__SID__.curl"
STATE_FILE="$DIR/server-__SID__.nodes"
BRIDGE_STATE_FILE="$DIR/server-__SID__.bridges"
if [ -f "$CURL_CFG" ] && grep -q 'format=txt"' "$CURL_CFG" 2>/dev/null; then
  sed -i 's|format=txt"|format=txt\&v=2"|' "$CURL_CFG"
fi
NEW_STATE=$(mktemp)
NEW_BRIDGE_STATE=$(mktemp)
MANIFEST=$(mktemp)
trap 'rm -f "$NEW_STATE" "$NEW_BRIDGE_STATE" "$MANIFEST"' EXIT

curl -fsSL --max-time 20 -K "$CURL_CFG" -o "$MANIFEST"

# Apply new or changed nodes and tsubasa landing bridges (atomic hash update ONLY after install succeeds)
ANY_FAIL=0
while read -r NID CH HASH; do
  [ -n "${NID:-}" ] || continue
  if [ "$CH" = "tsubasa-bridge" ]; then
    LID="${NID#bridge-}"
    case "$LID" in
      ''|*[!0-9]*) continue ;;
    esac
    printf '%s\n' "$LID" >> "$NEW_BRIDGE_STATE"
    BHASH_FILE="$DIR/bridge-${LID}.sha256"
    BOLD_HASH=$(cat "$BHASH_FILE" 2>/dev/null || echo "")
    if [ "$HASH" = "$BOLD_HASH" ]; then
      continue
    fi
    BCFG=$(mktemp)
    BSCR=$(mktemp)
    BLOG=$(mktemp)
    cat > "$BCFG" <<EOF_BC
url = "__SERVER_BASE__/tsubasa-bridge/${LID}/install.sh"
header = "Authorization: Bearer __TOK__"
EOF_BC
    chmod 600 "$BCFG"
    if curl -fsSL --max-time 25 -K "$BCFG" -o "$BSCR"; then
      if YMBK_FROM_SYNC=1 bash "$BSCR" >"$BLOG" 2>&1; then
        printf '%s\n' "$HASH" > "$BHASH_FILE.tmp"
        mv -f "$BHASH_FILE.tmp" "$BHASH_FILE"
      else
        ANY_FAIL=1
        printf '[%s] [WARN] tsubasa bridge %s install failed; keeping previous hash for retry\n' "$(date -u +%FT%TZ)" "$LID" >> "$LOG_FILE"
        tail -n 20 "$BLOG" >> "$LOG_FILE" 2>/dev/null || true
      fi
    else
      ANY_FAIL=1
      printf '[%s] [WARN] tsubasa bridge %s download failed; keeping previous hash for retry\n' "$(date -u +%FT%TZ)" "$LID" >> "$LOG_FILE"
    fi
    rm -f "$BCFG" "$BSCR" "$BLOG"
    continue
  fi
  printf '%s %s\n' "$NID" "$CH" >> "$NEW_STATE"
  HASH_FILE="$DIR/node-${NID}.sha256"
  OLD_HASH=$(cat "$HASH_FILE" 2>/dev/null || echo "")
  if [ "$HASH" = "$OLD_HASH" ]; then
    continue
  fi
  NCFG=$(mktemp)
  NSCR=$(mktemp)
  NLOG=$(mktemp)
  cat > "$NCFG" <<EOF_NC
url = "__NODE_BASE__/${NID}/install.sh"
header = "Authorization: Bearer __TOK__"
EOF_NC
  chmod 600 "$NCFG"
  if curl -fsSL --max-time 25 -K "$NCFG" -o "$NSCR"; then
    if YMBK_FROM_SYNC=1 bash "$NSCR" >"$NLOG" 2>&1; then
      printf '%s\n' "$HASH" > "$HASH_FILE.tmp"
      mv -f "$HASH_FILE.tmp" "$HASH_FILE"
    else
      ANY_FAIL=1
      printf '[%s] [WARN] node %s install failed; keeping previous hash for retry\n' "$(date -u +%FT%TZ)" "$NID" >> "$LOG_FILE"
      tail -n 20 "$NLOG" >> "$LOG_FILE" 2>/dev/null || true
    fi
  else
    ANY_FAIL=1
    printf '[%s] [WARN] node %s download failed; keeping previous hash for retry\n' "$(date -u +%FT%TZ)" "$NID" >> "$LOG_FILE"
  fi
  rm -f "$NCFG" "$NSCR" "$NLOG"
done < "$MANIFEST"

# Remove nodes that were deleted or disabled in the panel
if [ -f "$STATE_FILE" ]; then
  while read -r ONID OCH; do
    [ -n "${ONID:-}" ] || continue
    if ! grep -qxE "${ONID} .+" "$NEW_STATE"; then
      for U in "kcp-over-tcp-node-${ONID}" "tsubasa-node-${ONID}" "tsubasa-landing-node-${ONID}" "ymbk-meter-node-${ONID}"; do
        if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
          systemctl disable --now "${U}.service" 2>/dev/null || true
          rm -f "/etc/systemd/system/${U}.service"
        else
          rc-service "$U" stop 2>/dev/null || true
          rc-update del "$U" default 2>/dev/null || true
          rm -f "/etc/init.d/$U"
        fi
      done
      if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
        systemctl disable --now "tsubasa-node-${ONID}-peers-sync.timer" "tsubasa-node-${ONID}-peers-sync.service" "tsubasa-node-${ONID}-traffic-report.timer" "tsubasa-node-${ONID}-traffic-report.service" 2>/dev/null || true
        rm -f "/etc/systemd/system/tsubasa-node-${ONID}-peers-sync.timer" "/etc/systemd/system/tsubasa-node-${ONID}-peers-sync.service" "/etc/systemd/system/tsubasa-node-${ONID}-traffic-report.timer" "/etc/systemd/system/tsubasa-node-${ONID}-traffic-report.service"
      else
        (crontab -l 2>/dev/null | grep -v "tsubasa-node-${ONID}-peers-sync.sh" | grep -v "tsubasa-node-${ONID}-traffic-report.sh" || true) | crontab - 2>/dev/null || true
      fi
      rm -f "/usr/local/bin/tsubasa-node-${ONID}-peers-sync.sh" "/usr/local/bin/tsubasa-node-${ONID}-traffic-report.sh" "/usr/local/bin/tsubasa-guard-node-${ONID}.sh" "/etc/tsubasa/node-${ONID}.curl" "/etc/tsubasa/traffic-node-${ONID}.curl" "/etc/tsubasa/traffic-state-node-${ONID}.json" "/etc/tsubasa/peers-node-${ONID}.toml" "$DIR/node-${ONID}.sha256" "/etc/kcp-over-tcp/node-${ONID}.yaml" "/etc/tsubasa/landing-node-${ONID}.json" "/etc/ymbk-meter/node-${ONID}-users.json" "/etc/ymbk-meter/node-${ONID}.curl" "/etc/ymbk-meter/node-${ONID}.report" "/etc/ymbk-meter/nodes.d/node-${ONID}.json"
      [ -x /usr/local/bin/ymbk-meter-rebuild-config.sh ] && /usr/local/bin/ymbk-meter-rebuild-config.sh || true
      nft delete table inet "kcp_landing_node_${ONID}" 2>/dev/null || true
      nft delete table inet "tsubasa_landing_node_${ONID}" 2>/dev/null || true
      nft delete table inet "tsubasa_guard_node_${ONID}" 2>/dev/null || true
      nft delete table inet "tsubasa_faketcp_syn_node_${ONID}" 2>/dev/null || true
      command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ] && systemctl daemon-reload || true
    fi
  done < "$STATE_FILE"
fi
mv "$NEW_STATE" "$STATE_FILE"

# Remove tsubasa landing bridges that are no longer referenced by any node on this server
if [ -f "$BRIDGE_STATE_FILE" ]; then
  while read -r OLID; do
    [ -n "${OLID:-}" ] || continue
    if ! grep -qxF "$OLID" "$NEW_BRIDGE_STATE"; then
      BU="tsubasa-landing-bridge-${OLID}"
      if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
        systemctl disable --now "${BU}.service" 2>/dev/null || true
        rm -f "/etc/systemd/system/${BU}.service"
        systemctl daemon-reload || true
      else
        rc-service "$BU" stop 2>/dev/null || true
        rc-update del "$BU" default 2>/dev/null || true
        rm -f "/etc/init.d/$BU"
      fi
      rm -f "/etc/tsubasa/landing-bridge-${OLID}.toml" "$DIR/bridge-${OLID}.sha256"
    fi
  done < "$BRIDGE_STATE_FILE"
fi
mv "$NEW_BRIDGE_STATE" "$BRIDGE_STATE_FILE"
if [ "$ANY_FAIL" -ne 0 ]; then
  exit 1
fi
EOF_W;
    }

    public static function renderServerMasterSyncScript(object $server, string $panelUrl): string
    {
        $sid = (int) $server->id;
        $base = rtrim($panelUrl, '/');
        $tok = (string) $server->sync_token;
        $manifestUrl = "{$base}/api/onenew/yamabiko/server/{$sid}/sync-manifest.json?format=txt&v=2";
        $nodeBaseUrl = "{$base}/api/onenew/yamabiko/node";
        $serverBaseUrl = "{$base}/api/onenew/yamabiko/server/{$sid}";
        $workerBody = str_replace(
            ['__SID__', '__NODE_BASE__', '__SERVER_BASE__', '__TOK__'],
            [(string) $sid, $nodeBaseUrl, $serverBaseUrl, $tok],
            self::renderMasterSyncWorkerBody($server, $panelUrl)
        );

        $amd64Url = self::DEFAULT_METER_AMD64_URL;
        $arm64Url = self::DEFAULT_METER_ARM64_URL;
        $amd64Sha = self::DEFAULT_METER_AMD64_SHA256;
        $arm64Sha = self::DEFAULT_METER_ARM64_SHA256;
        $wsDaemonBlock = self::renderServerWsDaemonBlock($sid);

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [ "\$(id -u)" -ne 0 ]; then echo "ERROR: Please run as root." >&2; exit 1; fi
if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  INIT_SYS=systemd
elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
  INIT_SYS=openrc
else
  echo "ERROR: Unsupported init system (need systemd or OpenRC)." >&2
  exit 1
fi
echo "Detected init system: \$INIT_SYS"

umask 0077
DIR="/etc/ymbk-server"
mkdir -p "\$DIR"
chmod 700 "\$DIR"
CURL_CFG="\$DIR/server-{$sid}.curl"
cat > "\$CURL_CFG" <<'EOF_MC'
url = "{$manifestUrl}"
header = "Authorization: Bearer {$tok}"
EOF_MC
chmod 600 "\$CURL_CFG"

SYNC_BIN="/usr/local/bin/ymbk-server-{$sid}-sync.sh"
cat > "\$SYNC_BIN" <<'EOF_MS'
{$workerBody}
EOF_MS
chmod 0700 "\$SYNC_BIN"

if [ "\$INIT_SYS" = "systemd" ]; then
  cat > /etc/systemd/system/ymbk-server-{$sid}-sync.service <<'EOF_SV'
[Unit]
Description=Network tunnel config sync
After=network-online.target

[Service]
Type=oneshot
UMask=0077
StandardOutput=null
StandardError=null
ExecStart=/usr/local/bin/ymbk-server-{$sid}-sync.sh
EOF_SV
  cat > /etc/systemd/system/ymbk-server-{$sid}-sync.timer <<'EOF_TM'
[Unit]
Description=Periodic tunnel config sync

[Timer]
OnBootSec=15s
OnUnitActiveSec=15s
AccuracySec=2s

[Install]
WantedBy=timers.target
EOF_TM
  systemctl daemon-reload
  systemctl enable --now ymbk-server-{$sid}-sync.timer
else
  (crontab -l 2>/dev/null | grep -v "ymbk-server-{$sid}-sync.sh"; echo "* * * * * /usr/local/bin/ymbk-server-{$sid}-sync.sh >/dev/null 2>&1") | crontab -
fi

echo "[sync] Running initial full sync for server {$sid}..."
"\$SYNC_BIN"
if ! [ -x /usr/local/bin/ymbk-meter ] || ! (/usr/local/bin/ymbk-meter -version 2>/dev/null | grep -q "1.4.1"); then
  echo "[ws-sync] Downloading ymbk-meter v1.4.1..."
  M_ARCH=\$(uname -m)
  case "\$M_ARCH" in
    x86_64|amd64) M_URL="{$amd64Url}"; M_EXPECTED_SHA="{$amd64Sha}" ;;
    aarch64|arm64) M_URL="{$arm64Url}"; M_EXPECTED_SHA="{$arm64Sha}" ;;
    *) M_URL=""; M_EXPECTED_SHA="" ;;
  esac
  if [ -n "\$M_URL" ] && curl -fsSL --max-time 30 "\$M_URL" -o /usr/local/bin/ymbk-meter.tmp && [ -s /usr/local/bin/ymbk-meter.tmp ]; then
    if ! command -v sha256sum >/dev/null 2>&1 || [ "\$(sha256sum /usr/local/bin/ymbk-meter.tmp | awk '{print \$1}')" = "\$M_EXPECTED_SHA" ]; then
      chmod 0755 /usr/local/bin/ymbk-meter.tmp
      mv -f /usr/local/bin/ymbk-meter.tmp /usr/local/bin/ymbk-meter
    else
      rm -f /usr/local/bin/ymbk-meter.tmp
    fi
  else
    rm -f /usr/local/bin/ymbk-meter.tmp
  fi
fi
{$wsDaemonBlock}
echo "Done! Server {$sid} master auto-sync active (WS instant push + 15s timer fallback on \$INIT_SYS)."
BASH;
    }

    public static function renderNodeServerInstallScript(object $server, object $node, string $panelUrl): string
    {
        $eff = self::effectiveNodeServer($server, $node);
        $nid = (int) $node->id;
        $redirPort = 12350 + ($nid % 20000);
        $meterSocksPort = 22350 + ($nid % 10000);
        $landingUnit = "tsubasa-landing-node-{$nid}.service";
        $landingJsonPath = "/etc/tsubasa/landing-node-{$nid}.json";
        $healthGroups = [];
        $clashSecret = self::landingClashSecret($server, $nid);
        $rawLookSiteForBounce = ((string) ($node->channel ?? 'yamabiko') === 'yamabiko' && (string) ($eff->look_mode ?? 'quic') === 'quic')
            ? (trim((string) ($eff->look_site ?? '')) ?: self::DEFAULT_LOOK_SITE)
            : '';
        $lookSiteForBounce = ($rawLookSiteForBounce !== '' && !self::isLoopbackLookSite($rawLookSiteForBounce))
            ? $rawLookSiteForBounce
            : '';
        $hostLiteralForMode = trim((string) ($server->host ?? ''));
        $isIpv4HostForMode = filter_var($hostLiteralForMode, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $ipPrefForMode = strtolower(trim((string) ($node->ip_prefer ?? '')));
        // Decouple entry IP family from exit IP preference:
        // - pure-IPv4 direct nodes with ip_prefer=v4 use zero-overhead RestrictAddressFamilies=~AF_INET6 on systemd
        // - IPv6/domain-entry nodes with ip_prefer=v4, or any direct node with ip_prefer=v6, route via local sing-box resolve
        $allowDirectIpPrefer = ($ipPrefForMode === 'v6') || ($ipPrefForMode === 'v4' && !$isIpv4HostForMode);
        $landingCfg = self::buildNodeLandingSingboxConfig($node, $redirPort, $meterSocksPort, $healthGroups, $clashSecret, $lookSiteForBounce, $allowDirectIpPrefer);
        $healthInstallBlock = self::renderLandingHealthInstallBlock($nid, $panelUrl, $server, $healthGroups, $clashSecret);
        $healthCleanupBlock = self::renderLandingHealthCleanupBlock($nid);
        $meterBlock = self::renderNodeMeterBlock($server, $node, $panelUrl, $landingCfg !== null ? $meterSocksPort : 0, false);
        $trafficReportUnit = "tsubasa-node-{$nid}-traffic-report";
        $trafficReportBin = "/usr/local/bin/{$trafficReportUnit}.sh";
        $trafficCurlCfg = "/etc/tsubasa/traffic-node-{$nid}.curl";
        $trafficStateFile = "/etc/tsubasa/traffic-state-node-{$nid}.json";
        $trafficUrl = rtrim($panelUrl, '/') . "/api/onenew/yamabiko/node/{$nid}/traffic";
        $trafficSyncToken = (string) $server->sync_token;
        $sbVer = ltrim(self::DEFAULT_SINGBOX_VERSION, 'v');
        $syncUnit = "yamabiko-node-{$nid}-sync";
        $nodeSyncUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/node/' . $nid
            . '/install.sh';
        $nodeSyncToken = (string) $server->sync_token;
        $hashDir = ((string) $node->channel === 'kcp') ? '/etc/kcp-over-tcp' : '/etc/tsubasa';
        $hashFile = "{$hashDir}/node-{$nid}.sha256";
        $nodeCurlCfg = "{$hashDir}/node-{$nid}.curl";
        $sid = (int) $server->id;
        $masterWorkerBody = str_replace(
            ['__SID__', '__NODE_BASE__', '__SERVER_BASE__', '__TOK__'],
            [(string) $sid, rtrim($panelUrl, '/') . '/api/onenew/yamabiko/node', rtrim($panelUrl, '/') . '/api/onenew/yamabiko/server/' . $sid, (string) $server->sync_token],
            self::renderMasterSyncWorkerBody($server, $panelUrl)
        );
        $wsDaemonBlock = self::renderServerWsDaemonBlock($sid);
        $vpsSyncBlock = <<<SBLK
if [ -f /usr/local/bin/ymbk-server-{$sid}-sync.sh ] && ! grep -q "ymbk-server-sync-v7" /usr/local/bin/ymbk-server-{$sid}-sync.sh 2>/dev/null; then
  TMP_MSU=\$(mktemp)
  cat > "\$TMP_MSU" <<'EOF_MSU'
{$masterWorkerBody}
EOF_MSU
  if bash -n "\$TMP_MSU" 2>/dev/null; then
    chmod 0700 "\$TMP_MSU"
    mv -f "\$TMP_MSU" /usr/local/bin/ymbk-server-{$sid}-sync.sh
    echo "[sync] Auto-upgraded /usr/local/bin/ymbk-server-{$sid}-sync.sh (v7: tsubasa landing bridge sync)"
  else
    rm -f "\$TMP_MSU"
  fi
fi
{$wsDaemonBlock}
if [ -f /usr/local/bin/{$syncUnit}.sh ] && ! grep -q "yamabiko-node-sync-v2" /usr/local/bin/{$syncUnit}.sh 2>/dev/null; then
  TMP_NSU=\$(mktemp)
  cat > "\$TMP_NSU" <<'EOF_NSU'
#!/usr/bin/env bash
# yamabiko-node-sync-v2
set -euo pipefail
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/{$syncUnit}.lock
  flock -n 9 || exit 0
fi
TMP=\$(mktemp)
trap 'rm -f "\$TMP"' EXIT
curl -fsSL --max-time 20 -K {$nodeCurlCfg} -o "\$TMP"
NEW_HASH=\$(sha256sum "\$TMP" | awk '{print \$1}')
OLD_HASH=\$(cat "{$hashFile}" 2>/dev/null || echo "")
if [ "\$NEW_HASH" = "\$OLD_HASH" ]; then
  exit 0
fi
if YMBK_FROM_SYNC=1 bash "\$TMP"; then
  printf '%s\n' "\$NEW_HASH" > "{$hashFile}.tmp"
  mv -f "{$hashFile}.tmp" "{$hashFile}"
else
  exit 1
fi
EOF_NSU
  if bash -n "\$TMP_NSU" 2>/dev/null; then
    chmod 0700 "\$TMP_NSU"
    mv -f "\$TMP_NSU" /usr/local/bin/{$syncUnit}.sh
  else
    rm -f "\$TMP_NSU"
  fi
fi
if [ "\${YMBK_FROM_SYNC:-0}" != "1" ]; then
  mkdir -p {$hashDir}
  chmod 0700 {$hashDir}
  cat > {$nodeCurlCfg} <<'EOF_NC'
url = "{$nodeSyncUrl}"
header = "Authorization: Bearer {$nodeSyncToken}"
EOF_NC
  chmod 0600 {$nodeCurlCfg}
  cat > /usr/local/bin/{$syncUnit}.sh <<'EOF_SY'
#!/usr/bin/env bash
# yamabiko-node-sync-v2
set -euo pipefail
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/{$syncUnit}.lock
  flock -n 9 || exit 0
fi
TMP=\$(mktemp)
trap 'rm -f "\$TMP"' EXIT
curl -fsSL --max-time 20 -K {$nodeCurlCfg} -o "\$TMP"
NEW_HASH=\$(sha256sum "\$TMP" | awk '{print \$1}')
OLD_HASH=\$(cat "{$hashFile}" 2>/dev/null || echo "")
if [ "\$NEW_HASH" = "\$OLD_HASH" ]; then
  exit 0
fi
if YMBK_FROM_SYNC=1 bash "\$TMP"; then
  printf '%s\n' "\$NEW_HASH" > "{$hashFile}.tmp"
  mv -f "{$hashFile}.tmp" "{$hashFile}"
else
  exit 1
fi
EOF_SY
  chmod 0700 /usr/local/bin/{$syncUnit}.sh
  curl -fsSL --max-time 20 -K {$nodeCurlCfg} | sha256sum | awk '{print \$1}' > "{$hashFile}" || true
  if [ "\$INIT_SYS" = "systemd" ]; then
    cat > /etc/systemd/system/{$syncUnit}.service <<'EOF_SS'
[Unit]
Description=Local Service Task
After=network-online.target

[Service]
Type=oneshot
ExecStart=/usr/local/bin/{$syncUnit}.sh
StandardOutput=null
StandardError=null
EOF_SS
    cat > /etc/systemd/system/{$syncUnit}.timer <<'EOF_ST'
[Unit]
Description=Local Service Timer

[Timer]
OnBootSec=45s
OnUnitActiveSec=60s
AccuracySec=5s

[Install]
WantedBy=timers.target
EOF_ST
    systemctl daemon-reload
    systemctl enable --now {$syncUnit}.timer
  else
    mkdir -p /etc/crontabs
    touch /etc/crontabs/root
    sed -i '/{$syncUnit}.sh/d' /etc/crontabs/root
    echo "* * * * * /usr/local/bin/{$syncUnit}.sh >/dev/null 2>&1" >> /etc/crontabs/root
    rc-update add crond default >/dev/null 2>&1 || true
    rc-service crond restart >/dev/null 2>&1 || rc-service crond start >/dev/null 2>&1 || true
  fi
fi
SBLK;

        if ((string) $node->channel !== 'kcp') {
            $tunName = "tsub{$nid}";
            $isPrimaryNode = self::isPrimaryYamabikoNode($node);
            $tunAddr = self::nodeTunAddr($server, $node);
            $udpStart = max(1, min(65535, (int) ($eff->udp_port_start ?? 15300)));
            $udpEnd = max($udpStart, min(65535, (int) ($eff->udp_port_end ?? 15331)));
            $listenSpec = $udpStart === $udpEnd ? ":{$udpStart}" : ":{$udpStart}-{$udpEnd}";
            $hostLiteral = trim((string) ($server->host ?? ''));
            $isIpv4Host = filter_var($hostLiteral, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $bindIpCheck = $isIpv4Host
                ? "if ip -4 -o addr show 2>/dev/null | grep -qF 'inet {$hostLiteral}/'; then BIND_LISTEN=\"{$hostLiteral}{$listenSpec}\"; else BIND_LISTEN=\"{$listenSpec}\"; fi"
                : "BIND_LISTEN=\"{$listenSpec}\"";
            $lookMode = (string) ($eff->look_mode ?? 'quic');
            $ymbkTr = trim((string) ($eff->ymbk_transport ?? ''));
            $lookFlags = '';
            if ($lookMode === 'quic') {
                $rawLookSite = trim((string) ($eff->look_site ?? '')) ?: self::DEFAULT_LOOK_SITE;
                $lookName = trim((string) ($eff->look_name ?? '')) ?: self::DEFAULT_LOOK_NAME;
                if ($landingCfg !== null && !self::isLoopbackLookSite($rawLookSite)) {
                    [$bounceHost] = self::parseLookSiteHostPort($rawLookSite);
                    $bounceSni = $bounceHost !== '' ? $bounceHost : $lookName;
                    $lookSite = $bounceSni . '@127.0.0.1:' . self::landingLookBouncePort($nid);
                } elseif (self::isLoopbackLookSite($rawLookSite) && !str_contains($rawLookSite, '@') && $lookName !== '' && !in_array(strtolower($lookName), ['127.0.0.1', '::1', 'localhost'], true)) {
                    $lookSite = $lookName . '@' . $rawLookSite;
                } else {
                    $lookSite = $rawLookSite;
                }
                $lookSite = preg_replace('/[^a-zA-Z0-9._:@\[\]-]/', '', $lookSite) ?: self::DEFAULT_LOOK_SITE;
                $lookFlags = " -look-site \"{$lookSite}\"";
            }
            $streamsFlag = ((bool) ($eff->streams_tcp ?? true)) ? ' -streams' : '';
            // tsubasa-tun 312.25 removed -tcp-listen (UDP fallback uses -transport faketcp / auto).
            $tcpFlag = '';
            $hopFlag = trim((string) ($eff->hop_interval ?? ''));
            $extraFlags = '';
            if ($ymbkTr === 'faketcp') {
                $extraFlags .= ' -transport faketcp';
            } elseif ($ymbkTr === 'faketcp-auto' || $ymbkTr === 'auto') {
                $extraFlags .= ' -transport auto';
            }
            $ymbkRate = trim((string) ($eff->ymbk_max_rate ?? ''));
            if ($ymbkRate !== '' && ctype_digit($ymbkRate)) {
                $ymbkRate .= 'M';
            }
            if ($ymbkRate !== '' && preg_match('/^[0-9]+[kmgKMG]$/', $ymbkRate)) {
                $extraFlags .= ' -max-rate ' . $ymbkRate;
            }
            $ymbkWin = trim((string) ($eff->ymbk_window ?? ''));
            if ($ymbkWin !== '' && preg_match('/^[a-zA-Z0-9-]+$/', $ymbkWin)) {
                $extraFlags .= ' -window ' . $ymbkWin;
            }
            if (isset($eff->ymbk_fec_target) && $eff->ymbk_fec_target !== null && (float) $eff->ymbk_fec_target > 0) {
                $extraFlags .= ' -fec-target ' . rtrim(rtrim(number_format((float) $eff->ymbk_fec_target, 4, '.', ''), '0'), '.');
            }
            if (property_exists($eff, 'ymbk_tail_repair') && $eff->ymbk_tail_repair === false) {
                $extraFlags .= ' -tail-repair=false';
            }
            $nftTable = "tsubasa_landing_node_{$nid}";
            $guardTable = "tsubasa_guard_node_{$nid}";
            $guardScript = "/usr/local/bin/tsubasa-guard-node-{$nid}.sh";
            $faketcpSynTable = "tsubasa_faketcp_syn_node_{$nid}";
            $faketcpPortExpr = ($udpStart === $udpEnd) ? (string) $udpStart : "{$udpStart}-{$udpEnd}";
            $isFakeTcp = in_array($ymbkTr, ['faketcp', 'faketcp-auto', 'auto'], true);
            $nodeUnit = "tsubasa-node-{$nid}.service";
            $rcNodeUnit = "tsubasa-node-{$nid}";
            $rcLandingUnit = "tsubasa-landing-node-{$nid}";
            $guardLandingAccept = $landingCfg !== null
                ? "    iifname \"{$tunName}\" tcp dport {$redirPort} accept\n"
                : '';
            $guardForwardFamilyReject = '';
            $guardOutputFamilyBlock = '';
            if ($ipPrefForMode === 'v4') {
                $guardForwardFamilyReject = "    iifname \"{$tunName}\" meta nfproto ipv6 reject with icmpx type no-route\n";
                $tcpSportRule = $isFakeTcp
                    ? "  nft add rule inet {$guardTable} output \${CG_EXPR} tcp sport {$faketcpPortExpr} accept || true\n"
                    : '';
                $guardOutputFamilyBlock = <<<OBLK
CG_EXPR=""
if [ -d "/sys/fs/cgroup/system.slice/{$nodeUnit}" ]; then
  CG_EXPR='socket cgroupv2 level 2 "system.slice/{$nodeUnit}"'
elif [ -d "/sys/fs/cgroup/openrc.{$rcNodeUnit}" ]; then
  CG_EXPR='socket cgroupv2 level 1 "openrc.{$rcNodeUnit}"'
fi
if [ -n "\$CG_EXPR" ]; then
  nft add chain inet {$guardTable} output '{ type filter hook output priority -150; policy accept; }' 2>/dev/null || true
  nft add rule inet {$guardTable} output meta nfproto != ipv6 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} ip6 daddr '{ ::1/128, fc00::/7, fe80::/10 }' accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} udp sport {$faketcpPortExpr} accept || true
{$tcpSportRule}  nft add rule inet {$guardTable} output \${CG_EXPR} udp dport 53 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} tcp dport 53 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} meta l4proto tcp reject with icmpx type no-route || true
  nft add rule inet {$guardTable} output \${CG_EXPR} meta l4proto udp reject with icmpx type no-route || true
fi
OBLK;
            } elseif ($ipPrefForMode === 'v6') {
                $guardForwardFamilyReject = "    iifname \"{$tunName}\" meta nfproto ipv4 reject with icmpx type no-route\n";
                $tcpSportRule = $isFakeTcp
                    ? "  nft add rule inet {$guardTable} output \${CG_EXPR} tcp sport {$faketcpPortExpr} accept || true\n"
                    : '';
                $guardOutputFamilyBlock = <<<OBLK
CG_EXPR=""
if [ -d "/sys/fs/cgroup/system.slice/{$nodeUnit}" ]; then
  CG_EXPR='socket cgroupv2 level 2 "system.slice/{$nodeUnit}"'
elif [ -d "/sys/fs/cgroup/openrc.{$rcNodeUnit}" ]; then
  CG_EXPR='socket cgroupv2 level 1 "openrc.{$rcNodeUnit}"'
fi
if [ -n "\$CG_EXPR" ]; then
  nft add chain inet {$guardTable} output '{ type filter hook output priority -150; policy accept; }' 2>/dev/null || true
  nft add rule inet {$guardTable} output meta nfproto != ipv4 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} ip daddr '{ 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16 }' accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} udp sport {$faketcpPortExpr} accept || true
{$tcpSportRule}  nft add rule inet {$guardTable} output \${CG_EXPR} udp dport 53 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} tcp dport 53 accept || true
  nft add rule inet {$guardTable} output \${CG_EXPR} meta l4proto tcp reject with icmpx type no-route || true
  nft add rule inet {$guardTable} output \${CG_EXPR} meta l4proto udp reject with icmpx type no-route || true
fi
OBLK;
            }
            $guardScriptWriteBlock = <<<GBLK
cat > {$guardScript} <<'EOF_GUARD_SH'
#!/usr/bin/env bash
set -euo pipefail
command -v nft >/dev/null 2>&1 || exit 0
nft delete table inet {$guardTable} 2>/dev/null || true
if nft -f - <<'EOF_GUARD'
table inet {$guardTable} {
  chain input {
    type filter hook input priority -5; policy accept;
    iifname "{$tunName}" ct state established,related accept
{$guardLandingAccept}    iifname "{$tunName}" drop
  }
  chain forward {
    type filter hook forward priority -5; policy accept;
    iifname "{$tunName}" oifname "tsub*" drop
    iifname "{$tunName}" ip daddr { 0.0.0.0/8, 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16, 224.0.0.0/4, 240.0.0.0/4 } drop
    iifname "{$tunName}" ip6 daddr { ::/128, ::1/128, fc00::/7, fe80::/10, ff00::/8 } drop
{$guardForwardFamilyReject}  }
}
EOF_GUARD
then
  echo "[guard] Applied TUN isolation guard ({$guardTable}) for {$tunName}."
{$guardOutputFamilyBlock}
else
  echo "[guard] WARN: failed to apply nftables TUN isolation guard ({$guardTable})." >&2
fi
EOF_GUARD_SH
chmod 0700 {$guardScript}
GBLK;
            $guardBlock = "{$guardScript} || true";
            $wantV4Only = ($landingCfg === null)
                && (strtolower(trim((string) ($node->ip_prefer ?? ''))) === 'v4')
                && $isIpv4Host;
            $v4OnlyInjectBlock = $wantV4Only
                ? "  case \"\${BIND_LISTEN}\" in {$hostLiteral}:*) sed -i '/^RestartSec=3$/a RestrictAddressFamilies=~AF_INET6' \"\$TMP_UNIT\" ;; esac"
                : '';
            if ($isFakeTcp) {
                $faketcpSynBlock = <<<FBLK
if command -v nft >/dev/null 2>&1; then
  nft delete table inet {$faketcpSynTable} 2>/dev/null || true
  if nft -f - <<'EOF_FT_SYN'
table inet {$faketcpSynTable} {
  set syn4 {
    type ipv4_addr
    flags dynamic,timeout
    timeout 1m
  }
  set syn6 {
    type ipv6_addr
    flags dynamic,timeout
    timeout 1m
  }
  chain input {
    type filter hook input priority -10; policy accept;
    tcp dport {$faketcpPortExpr} tcp flags & (fin|syn|rst|ack) == syn ip saddr != 127.0.0.0/8 add @syn4 { ip saddr limit rate over 15/second burst 30 packets } counter drop
    tcp dport {$faketcpPortExpr} tcp flags & (fin|syn|rst|ack) == syn ip6 saddr != ::1 add @syn6 { ip6 saddr limit rate over 15/second burst 30 packets } counter drop
  }
}
EOF_FT_SYN
  then
    echo "[faketcp] Applied SYN rate limit (15/s burst 30) on tcp/{$faketcpPortExpr} ({$faketcpSynTable})."
  else
    echo "[faketcp] WARN: failed to apply nftables SYN rate limit ({$faketcpSynTable})." >&2
  fi
fi
FBLK;
            } else {
                $faketcpSynBlock = "nft delete table inet {$faketcpSynTable} 2>/dev/null || true";
            }
            $tsVer = self::DEFAULT_TSUBASA_VERSION;
            $tsReleaseBase = self::DEFAULT_TSUBASA_RELEASE_BASE;
            $tsShaAmd64 = self::DEFAULT_TSUBASA_AMD64_SHA256;
            $tsShaArm64 = self::DEFAULT_TSUBASA_ARM64_SHA256;
            $ctrlPort = 19401 + (($nid > 0 ? $nid - 1 : 0) % 500);
            $peersFile = "/etc/tsubasa/peers-node-{$nid}.toml";
            $peersCurlCfg = "/etc/tsubasa/node-{$nid}.curl";
            $peersSyncBin = "/usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh";
            $peersSyncUnit = "tsubasa-node-{$nid}-peers-sync";
            $peersUrl = rtrim($panelUrl, '/')
                . '/api/onenew/yamabiko/server/' . (int) $server->id
                . '/peers.toml?node=' . $nid;
            $syncToken = (string) $server->sync_token;
            $nodeArgs = "-mode server -listen \"{$listenSpec}\" -tun \"{$tunName}\" -tun-addr \"{$tunAddr}\" -gateway -fec{$lookFlags}{$streamsFlag}{$tcpFlag}{$extraFlags} -control \"127.0.0.1:{$ctrlPort}\" -peers {$peersFile}";

            $tsubasaBridgeBlock = '';
            $nodeLandingIds = self::collectNodeReferencedLandingIds($node);
            if ($nodeLandingIds && Schema::hasTable(\App\Onenew\LandingLibrary\Library::TABLE)) {
                $bridgeRows = DB::table(\App\Onenew\LandingLibrary\Library::TABLE)
                    ->whereIn('id', $nodeLandingIds)
                    ->where('enabled', true)
                    ->orderBy('id')
                    ->get();
                $bridgeBlocks = [];
                foreach ($bridgeRows as $br) {
                    $bPayload = \App\Onenew\LandingLibrary\Library::payload($br);
                    if (\App\Onenew\LandingLibrary\TsubasaBridge::isTsubasaPayload($bPayload)) {
                        $bridgeBlocks[] = self::renderTsubasaBridgeBlock((int) $br->id, $bPayload);
                    }
                }
                $tsubasaBridgeBlock = implode("\n", $bridgeBlocks);
            }

            $landingBlock = '';
            if ($landingCfg !== null) {
                $landingJson = json_encode($landingCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $landingBlock = <<<LBLK
SB_CUR_VER=\$(/usr/local/bin/sing-box-ymbk version 2>/dev/null | head -n1 | awk '{print \$3}' || echo "")
SB_UPDATED=0
if [ ! -x /usr/local/bin/sing-box-ymbk ] || [ "\$SB_CUR_VER" != "{$sbVer}" ]; then
  echo "[landing] Downloading sing-box v{$sbVer} (current: \${SB_CUR_VER:-none})..."
  ARCH=\$(uname -m)
  case "\$ARCH" in
    x86_64|amd64) SB_ARCH=amd64 ;;
    aarch64|arm64) SB_ARCH=arm64 ;;
    *) echo "ERROR: Unsupported arch for sing-box: \$ARCH" >&2; exit 1 ;;
  esac
  TMP_SB=\$(mktemp -d)
  curl -fSL "https://github.com/SagerNet/sing-box/releases/download/v{$sbVer}/sing-box-{$sbVer}-linux-\${SB_ARCH}.tar.gz" -o "\$TMP_SB/sb.tar.gz"
  tar -xzf "\$TMP_SB/sb.tar.gz" -C "\$TMP_SB"
  install -m 0755 "\$TMP_SB/sing-box-{$sbVer}-linux-\${SB_ARCH}/sing-box" /usr/local/bin/sing-box-ymbk.new
  mv -f /usr/local/bin/sing-box-ymbk.new /usr/local/bin/sing-box-ymbk
  rm -rf "\$TMP_SB"
  SB_UPDATED=1
fi
mkdir -p /etc/tsubasa
TMP_LANDING_JSON=\$(mktemp)
cat > "\$TMP_LANDING_JSON" <<'EOF_L'
{$landingJson}
EOF_L
chmod 600 "\$TMP_LANDING_JSON"
LANDING_CFG_CHANGED=0
if [ ! -f {$landingJsonPath} ] || ! cmp -s "\$TMP_LANDING_JSON" {$landingJsonPath}; then
  install -m 0600 "\$TMP_LANDING_JSON" {$landingJsonPath}
  LANDING_CFG_CHANGED=1
fi
if [ "\$SB_UPDATED" = "1" ]; then
  LANDING_CFG_CHANGED=1
fi
rm -f "\$TMP_LANDING_JSON"
if ! command -v nft >/dev/null 2>&1; then
  echo "[landing] Installing nftables..."
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nftables
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache nftables
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y -q nftables
  elif command -v yum >/dev/null 2>&1; then
    yum install -y -q nftables
  fi
fi
NFT_APPLY='nft delete table inet {$nftTable} 2>/dev/null || true; nft add table inet {$nftTable}; nft add chain inet {$nftTable} prerouting "{ type nat hook prerouting priority dstnat; policy accept; }"; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" ip daddr { 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" meta l4proto tcp redirect to :{$redirPort}; if [ -d "/sys/fs/cgroup/openrc.{$rcNodeUnit}" ]; then nft add chain inet {$nftTable} output "{ type nat hook output priority -100; policy accept; }"; nft add rule inet {$nftTable} output socket cgroupv2 level 1 "openrc.{$rcNodeUnit}" ip daddr { 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 1 "openrc.{$rcNodeUnit}" ip6 daddr { ::1/128, fc00::/7, fe80::/10 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 1 "openrc.{$rcNodeUnit}" meta l4proto tcp redirect to :{$redirPort}; fi; nft add chain inet {$nftTable} input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet {$nftTable} input iifname != { "lo", "{$tunName}" } tcp dport {$redirPort} drop'
NFT_APPLY_SYS='nft delete table inet {$nftTable} 2>/dev/null || true; nft add table inet {$nftTable}; nft add chain inet {$nftTable} prerouting "{ type nat hook prerouting priority dstnat; policy accept; }"; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" ip daddr { 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} output "{ type nat hook output priority -100; policy accept; }"; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" ip daddr { 10.0.0.0/8, 100.64.0.0/10, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" ip6 daddr { ::1/128, fc00::/7, fe80::/10 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet {$nftTable} input iifname != { "lo", "{$tunName}" } tcp dport {$redirPort} drop'
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_SB_UNIT=\$(mktemp)
  cat > "\$TMP_SB_UNIT" <<EOF_U
[Unit]
Description=Local Forwarder Service ({$nid})
After=network-online.target {$nodeUnit}
Wants=network-online.target
PartOf={$nodeUnit}
BindsTo={$nodeUnit}

[Service]
Type=simple
ExecStart=/usr/local/bin/sing-box-ymbk run -c {$landingJsonPath}
ExecStartPost=/bin/sh -c '\${NFT_APPLY_SYS}'
ExecStopPost=/bin/sh -c 'nft delete table inet {$nftTable} 2>/dev/null || true'
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target {$nodeUnit}
EOF_U
  sed -i "/^RestartSec=3$/a Environment=\"GOMEMLIMIT=\${SB_GOMEM}\"" "\$TMP_SB_UNIT"
  if [ -n "\$SB_MEMMAX" ]; then
    sed -i "/^RestartSec=3$/a MemoryMax=\${SB_MEMMAX}" "\$TMP_SB_UNIT"
  fi
  LANDING_UNIT_CHANGED=0
  if [ ! -f /etc/systemd/system/{$landingUnit} ] || ! cmp -s "\$TMP_SB_UNIT" /etc/systemd/system/{$landingUnit}; then
    install -m 0600 "\$TMP_SB_UNIT" /etc/systemd/system/{$landingUnit}
    LANDING_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_SB_UNIT"
  if [ "\$LANDING_UNIT_CHANGED" = "1" ]; then
    systemctl daemon-reload
    systemctl enable {$landingUnit} >/dev/null 2>&1 || true
  fi
  if [ "\$LANDING_CFG_CHANGED" = "1" ] || [ "\$LANDING_UNIT_CHANGED" = "1" ] || ! systemctl is-active --quiet {$landingUnit}; then
    systemctl restart {$landingUnit}
  fi
else
  TMP_RC_L=\$(mktemp)
  cat > "\$TMP_RC_L" <<EOF_RC_L
#!/sbin/openrc-run
name="{$rcLandingUnit}"
command="/usr/local/bin/sing-box-ymbk"
command_args="run -c {$landingJsonPath}"
command_background="yes"
pidfile="/run/\\\${RC_SVCNAME}.pid"
output_log="/var/log/{$rcLandingUnit}.log"
error_log="/var/log/{$rcLandingUnit}.log"
depend() { need net; after {$rcNodeUnit}; }
start_post() { /bin/sh -c '\${NFT_APPLY}'; }
stop_post() { nft delete table inet {$nftTable} 2>/dev/null || true; }
EOF_RC_L
  sed -i "/^depend()/i export GOMEMLIMIT=\"\${SB_GOMEM}\"" "\$TMP_RC_L"
  LANDING_UNIT_CHANGED=0
  if [ ! -f /etc/init.d/{$rcLandingUnit} ] || ! cmp -s "\$TMP_RC_L" /etc/init.d/{$rcLandingUnit}; then
    install -m 0755 "\$TMP_RC_L" /etc/init.d/{$rcLandingUnit}
    LANDING_UNIT_CHANGED=1
  fi
  rm -f "\$TMP_RC_L"
  rc-update add {$rcLandingUnit} default >/dev/null 2>&1 || true
  if [ "\$LANDING_CFG_CHANGED" = "1" ] || [ "\$LANDING_UNIT_CHANGED" = "1" ] || ! rc-service {$rcLandingUnit} status >/dev/null 2>&1; then
    rc-service {$rcLandingUnit} restart
  fi
fi
echo "[landing] {$rcLandingUnit} active on :{$redirPort} for {$tunName}."
{$healthInstallBlock}
LBLK;
            } else {
                $landingBlock = <<<LBLK
{$healthCleanupBlock}
if [ "\$INIT_SYS" = "systemd" ]; then
  systemctl disable --now {$landingUnit} 2>/dev/null || true
  rm -f /etc/systemd/system/{$landingUnit}
  systemctl daemon-reload
else
  rc-service {$rcLandingUnit} stop 2>/dev/null || true
  rc-update del {$rcLandingUnit} default 2>/dev/null || true
  rm -f /etc/init.d/{$rcLandingUnit}
fi
nft delete table inet {$nftTable} 2>/dev/null || true
rm -f {$landingJsonPath}
echo "[landing] Node {$nid} set to DIRECT ({$tunName})."
LBLK;
            }

            return <<<BASH
#!/usr/bin/env bash
set -euo pipefail
if [ "\$(id -u)" -ne 0 ]; then echo "ERROR: Please run as root." >&2; exit 1; fi
if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  INIT_SYS=systemd
elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
  INIT_SYS=openrc
else
  echo "ERROR: Unsupported init system (need systemd or OpenRC)." >&2
  exit 1
fi
echo "Detected init system: \$INIT_SYS"
TOTAL_MEM_MB=\$(awk '/^MemTotal:/ {print int(\$2/1024)}' /proc/meminfo 2>/dev/null || echo 1024)
TOTAL_MEM_MB=\${TOTAL_MEM_MB:-1024}
if [ "\$TOTAL_MEM_MB" -le 768 ] 2>/dev/null; then
  TS_GOMEM="256MiB"; TS_MEMMAX="384M"
  SB_GOMEM="160MiB"; SB_MEMMAX="256M"
elif [ "\$TOTAL_MEM_MB" -le 1536 ] 2>/dev/null; then
  TS_GOMEM="448MiB"; TS_MEMMAX="640M"
  SB_GOMEM="256MiB"; SB_MEMMAX="384M"
else
  TS_GOMEM="768MiB"; TS_MEMMAX=""
  SB_GOMEM="384MiB"; SB_MEMMAX=""
fi
if [ -f /etc/sysctl.d/99-tsubasa.conf ]; then
  rm -f /etc/sysctl.d/99-tsubasa.conf 2>/dev/null || true
  sysctl --system >/dev/null 2>&1 || true
fi
if [ ! -e /dev/net/tun ]; then
  echo "ERROR: /dev/net/tun not found! This VPS/LXC container does not have TUN/TAP enabled. Yamabiko (tsubasa-tun) requires /dev/net/tun — please enable TUN/TAP in your provider panel or switch this node to kcp-over-tcp." >&2
  exit 1
fi
if ! command -v nft >/dev/null 2>&1 && ! command -v iptables >/dev/null 2>&1; then
  echo "[0/3] Neither nft nor iptables found; installing nftables..."
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nftables
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache nftables
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y nftables
  elif command -v yum >/dev/null 2>&1; then
    yum install -y nftables
  fi
  if ! command -v nft >/dev/null 2>&1 && ! command -v iptables >/dev/null 2>&1; then
    echo "ERROR: failed to install nftables (tsubasa-tun -gateway requires nft or iptables)" >&2
    exit 1
  fi
fi
CUR_TS_VER=\$(cat /etc/tsubasa/.version 2>/dev/null || echo "")
TS_UPDATED=0
if [ ! -x /usr/local/bin/tsubasa-tun ] || [ "\$CUR_TS_VER" != "{$tsVer}" ]; then
  echo "[1/3] Downloading tsubasa-tun {$tsVer}..."
  ARCH=\$(uname -m)
  case "\$ARCH" in
    x86_64|amd64) T_ARCH=amd64; TS_EXPECTED_SHA="{$tsShaAmd64}" ;;
    aarch64|arm64) T_ARCH=arm64; TS_EXPECTED_SHA="{$tsShaArm64}" ;;
    *) echo "ERROR: Unsupported arch: \$ARCH" >&2; exit 1 ;;
  esac
  TS_VER=\$(echo "{$tsVer}" | sed 's/^v//; s/-p[0-9]*$//')
  TMP_TS=\$(mktemp -d)
  curl -fSL "{$tsReleaseBase}/tsubasa-\${TS_VER}-linux-\${T_ARCH}.tar.gz" -o "\$TMP_TS/ts.tar.gz"
  if command -v sha256sum >/dev/null 2>&1; then
    ACTUAL_SHA=\$(sha256sum "\$TMP_TS/ts.tar.gz" | awk '{print \$1}')
    if [ "\$ACTUAL_SHA" != "\$TS_EXPECTED_SHA" ]; then
      echo "ERROR: tsubasa archive SHA-256 mismatch (got \$ACTUAL_SHA, want \$TS_EXPECTED_SHA)" >&2
      rm -rf "\$TMP_TS"
      exit 1
    fi
  fi
  tar -xzf "\$TMP_TS/ts.tar.gz" -C "\$TMP_TS"
  BIN_TS=\$(find "\$TMP_TS" -type f -name 'tsubasa-tun' | head -n1 || true)
  [ -n "\$BIN_TS" ] || { echo "ERROR: tsubasa-tun binary not found" >&2; rm -rf "\$TMP_TS"; exit 1; }
  install -m 0755 "\$BIN_TS" /usr/local/bin/tsubasa-tun.new
  mv -f /usr/local/bin/tsubasa-tun.new /usr/local/bin/tsubasa-tun
  mkdir -p /etc/tsubasa
  echo "{$tsVer}" > /etc/tsubasa/.version
  rm -rf "\$TMP_TS"
  TS_UPDATED=1
fi
umask 0077
mkdir -p /etc/tsubasa
chmod 700 /etc/tsubasa
cat > {$peersCurlCfg} <<'EOF_PC'
url = "{$peersUrl}"
header = "Authorization: Bearer {$syncToken}"
EOF_PC
chmod 600 {$peersCurlCfg}
echo "[2/3] Syncing {$peersFile}..."
PEERS_CHANGED=0
TMP_PEERS=\$(mktemp)
curl -fsSL --max-time 20 -K {$peersCurlCfg} -o "\$TMP_PEERS"
if [ ! -f {$peersFile} ] || ! cmp -s "\$TMP_PEERS" {$peersFile}; then
  install -m 600 "\$TMP_PEERS" {$peersFile}
  PEERS_CHANGED=1
fi
rm -f "\$TMP_PEERS"
echo "[3/3] Starting isolated Yamabiko node {$nid} ({$tunName} / {$tunAddr}, hot-reload 127.0.0.1:{$ctrlPort})..."
{$bindIpCheck}
if ! /usr/local/bin/tsubasa-tun -check -mode server -listen "\${BIND_LISTEN}" -tun "{$tunName}" -tun-addr "{$tunAddr}" -gateway -fec{$lookFlags}{$streamsFlag}{$tcpFlag}{$extraFlags} -control "127.0.0.1:{$ctrlPort}" -peers {$peersFile}; then
  echo "ERROR: tsubasa-tun -check failed for node {$nid}; aborting without interrupting running service." >&2
  exit 1
fi
{$guardScriptWriteBlock}
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_UNIT=\$(mktemp)
  cat > "\$TMP_UNIT" <<'EOF_N'
[Unit]
Description=Tsubasa VPN Node {$nid} ({$tunName})
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/tsubasa-tun {$nodeArgs}
ExecReload=/bin/kill -HUP \$MAINPID
Restart=always
RestartSec=3
LimitNOFILE=131072
TimeoutStartSec=180
ExecStartPost=-{$guardScript}
ExecStopPost=-/bin/sh -c 'nft delete table inet {$guardTable} 2>/dev/null || true'

[Install]
WantedBy=multi-user.target
EOF_N
  sed -i "s|-listen \"{$listenSpec}\"|-listen \"\${BIND_LISTEN}\"|" "\$TMP_UNIT"
  sed -i "/^RestartSec=3$/a Environment=\"GOMEMLIMIT=\${TS_GOMEM}\"" "\$TMP_UNIT"
  if [ -n "\$TS_MEMMAX" ]; then
    sed -i "/^RestartSec=3$/a MemoryMax=\${TS_MEMMAX}" "\$TMP_UNIT"
  fi
{$v4OnlyInjectBlock}
  UNIT_CHANGED=0
  if [ ! -f /etc/systemd/system/{$nodeUnit} ] || ! cmp -s "\$TMP_UNIT" /etc/systemd/system/{$nodeUnit}; then
    install -m 0600 "\$TMP_UNIT" /etc/systemd/system/{$nodeUnit}
    UNIT_CHANGED=1
  fi
  rm -f "\$TMP_UNIT"
  if [ "\$UNIT_CHANGED" = "1" ]; then
    systemctl daemon-reload
    systemctl enable {$nodeUnit} >/dev/null 2>&1 || true
  fi
  TS_STALE_EXE=0
  MAINPID=\$(systemctl show -p MainPID --value {$nodeUnit} 2>/dev/null || echo "")
  if [ -n "\$MAINPID" ] && [ "\$MAINPID" != "0" ] && readlink "/proc/\$MAINPID/exe" 2>/dev/null | grep -F "(deleted)" >/dev/null; then
    TS_STALE_EXE=1
  fi
  if [ "\$UNIT_CHANGED" = "1" ] || ! systemctl is-active --quiet {$nodeUnit}; then
    systemctl restart {$nodeUnit}
  elif [ "\$TS_UPDATED" = "1" ] || [ "\$TS_STALE_EXE" = "1" ]; then
    HANDOVER_OK=0
    echo "[3/3] Attempting zero-downtime SIGHUP handover for {$nodeUnit}..."
    systemctl reload {$nodeUnit} 2>/dev/null || systemctl kill -s HUP {$nodeUnit} 2>/dev/null || true
    for _ in 1 2 3 4 5 6; do
      sleep 0.5
      NEWPID=\$(systemctl show -p MainPID --value {$nodeUnit} 2>/dev/null || echo "")
      if systemctl is-active --quiet {$nodeUnit} && [ -n "\$NEWPID" ] && [ "\$NEWPID" != "0" ] && ! readlink "/proc/\$NEWPID/exe" 2>/dev/null | grep -F "(deleted)" >/dev/null; then
        HANDOVER_OK=1
        break
      fi
    done
    if [ "\$HANDOVER_OK" = "1" ]; then
      echo "[3/3] Zero-downtime SIGHUP handover succeeded for {$nodeUnit} (PID \$NEWPID)."
    else
      echo "[3/3] SIGHUP handover did not switch binary; falling back to restart for {$nodeUnit}."
      systemctl restart {$nodeUnit}
    fi
  elif [ "\$PEERS_CHANGED" = "1" ]; then
    curl -fsS -X POST --max-time 30 "http://127.0.0.1:{$ctrlPort}/v1/reload" >/dev/null 2>&1 || systemctl reload {$nodeUnit} 2>/dev/null || systemctl kill -s HUP {$nodeUnit} 2>/dev/null || true
  fi
else
  TMP_RC=\$(mktemp)
  cat > "\$TMP_RC" <<'EOF_RC_N'
#!/sbin/openrc-run
name="{$rcNodeUnit}"
description="Tsubasa VPN Node {$nid} ({$tunName})"
command="/usr/local/bin/tsubasa-tun"
command_args='{$nodeArgs}'
command_background="yes"
pidfile="/run/\${RC_SVCNAME}.pid"
output_log="/var/log/{$rcNodeUnit}.log"
error_log="/var/log/{$rcNodeUnit}.log"
depend() { need net; after firewall; }
start_post() { {$guardScript} || true; }
stop_post() { nft delete table inet {$guardTable} 2>/dev/null || true; }
EOF_RC_N
  sed -i "s|-listen \"{$listenSpec}\"|-listen \"\${BIND_LISTEN}\"|" "\$TMP_RC"
  sed -i "/^depend()/i export GOMEMLIMIT=\"\${TS_GOMEM}\"" "\$TMP_RC"
  RC_CHANGED=0
  if [ ! -f /etc/init.d/{$rcNodeUnit} ] || ! cmp -s "\$TMP_RC" /etc/init.d/{$rcNodeUnit}; then
    install -m 0755 "\$TMP_RC" /etc/init.d/{$rcNodeUnit}
    RC_CHANGED=1
  fi
  rm -f "\$TMP_RC"
  rc-update add {$rcNodeUnit} default >/dev/null 2>&1 || true
  TS_STALE_EXE=0
  RCPID=""
  if [ -f /run/{$rcNodeUnit}.pid ]; then
    RCPID=\$(cat /run/{$rcNodeUnit}.pid 2>/dev/null || echo "")
    if [ -n "\$RCPID" ] && readlink "/proc/\$RCPID/exe" 2>/dev/null | grep -F "(deleted)" >/dev/null; then
      TS_STALE_EXE=1
    fi
  fi
  if [ "\$RC_CHANGED" = "1" ] || ! rc-service {$rcNodeUnit} status >/dev/null 2>&1; then
    rc-service {$rcNodeUnit} restart
  elif [ "\$TS_UPDATED" = "1" ] || [ "\$TS_STALE_EXE" = "1" ]; then
    HANDOVER_OK=0
    if [ -n "\$RCPID" ]; then
      echo "[3/3] Attempting zero-downtime SIGHUP handover for {$rcNodeUnit}..."
      kill -HUP "\$RCPID" 2>/dev/null || true
      for _ in 1 2 3 4 5 6; do
        sleep 0.5
        NEWPID=\$(cat /run/{$rcNodeUnit}.pid 2>/dev/null || echo "")
        if [ -z "\$NEWPID" ] || ! kill -0 "\$NEWPID" 2>/dev/null; then
          NEWPID=\$(pgrep -f "tsubasa-tun.*-tun {$tunName} " 2>/dev/null | head -n 1 || echo "")
        fi
        if [ -n "\$NEWPID" ] && kill -0 "\$NEWPID" 2>/dev/null && ! readlink "/proc/\$NEWPID/exe" 2>/dev/null | grep -F "(deleted)" >/dev/null; then
          HANDOVER_OK=1
          break
        fi
      done
    fi
    if [ "\$HANDOVER_OK" = "1" ]; then
      echo "[3/3] Zero-downtime SIGHUP handover succeeded for {$rcNodeUnit} (PID \$NEWPID)."
    else
      echo "[3/3] SIGHUP handover did not switch binary; falling back to restart for {$rcNodeUnit}."
      rc-service {$rcNodeUnit} restart
    fi
  elif [ "\$PEERS_CHANGED" = "1" ]; then
    curl -fsS -X POST --max-time 30 "http://127.0.0.1:{$ctrlPort}/v1/reload" >/dev/null 2>&1 || ( [ -f /run/{$rcNodeUnit}.pid ] && kill -HUP "\$(cat /run/{$rcNodeUnit}.pid)" 2>/dev/null || true )
  fi
fi
{$faketcpSynBlock}
{$guardBlock}
cat > {$peersSyncBin} <<'EOF_PS'
#!/usr/bin/env bash
set -euo pipefail
umask 0077
CURL_CFG="{$peersCurlCfg}"
PEERS_FILE="{$peersFile}"
CTRL_URL="http://127.0.0.1:{$ctrlPort}/v1/reload"
TMP=\$(mktemp)
trap 'rm -f "\$TMP"' EXIT
curl -fsSL --max-time 15 -K "\$CURL_CFG" -o "\$TMP"
if [ ! -f "\$PEERS_FILE" ] || ! cmp -s "\$TMP" "\$PEERS_FILE"; then
  install -m 600 "\$TMP" "\$PEERS_FILE"
  if ! curl -fsS -X POST --max-time 30 "\$CTRL_URL" >/dev/null 2>&1; then
    if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
      if systemctl is-active --quiet {$nodeUnit}; then
        systemctl reload {$nodeUnit} 2>/dev/null || systemctl kill -s HUP {$nodeUnit} 2>/dev/null || true
      fi
    elif [ -f /run/{$rcNodeUnit}.pid ]; then
      kill -HUP "\$(cat /run/{$rcNodeUnit}.pid)" 2>/dev/null || true
    fi
  fi
fi
EOF_PS
chmod 0700 {$peersSyncBin}
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_PS=\$(mktemp)
  TMP_PT=\$(mktemp)
  cat > "\$TMP_PS" <<'EOF_PSS'
[Unit]
Description=Peers hot-reload sync ({$nid})
After=network-online.target

[Service]
Type=oneshot
UMask=0077
StandardOutput=null
StandardError=null
ExecStart={$peersSyncBin}
EOF_PSS
  cat > "\$TMP_PT" <<'EOF_PST'
[Unit]
Description=Periodic peers hot-reload sync ({$nid})

[Timer]
OnBootSec=15s
OnUnitActiveSec=15s
AccuracySec=2s

[Install]
WantedBy=timers.target
EOF_PST
  PS_CHANGED=0
  if [ ! -f /etc/systemd/system/{$peersSyncUnit}.service ] || ! cmp -s "\$TMP_PS" /etc/systemd/system/{$peersSyncUnit}.service; then
    install -m 0600 "\$TMP_PS" /etc/systemd/system/{$peersSyncUnit}.service
    PS_CHANGED=1
  fi
  if [ ! -f /etc/systemd/system/{$peersSyncUnit}.timer ] || ! cmp -s "\$TMP_PT" /etc/systemd/system/{$peersSyncUnit}.timer; then
    install -m 0600 "\$TMP_PT" /etc/systemd/system/{$peersSyncUnit}.timer
    PS_CHANGED=1
  fi
  rm -f "\$TMP_PS" "\$TMP_PT"
  if [ "\$PS_CHANGED" = "1" ]; then
    systemctl daemon-reload
  fi
  if [ "\$PS_CHANGED" = "1" ] || ! systemctl is-active --quiet {$peersSyncUnit}.timer; then
    systemctl enable --now {$peersSyncUnit}.timer >/dev/null 2>&1 || true
  fi
else
  (crontab -l 2>/dev/null | grep -v "{$peersSyncBin}" || true; echo "* * * * * {$peersSyncBin} >/dev/null 2>&1") | crontab -
fi
{$tsubasaBridgeBlock}
{$landingBlock}
{$meterBlock}
mkdir -p /etc/tsubasa
chmod 700 /etc/tsubasa
cat > {$trafficCurlCfg} <<'EOF_TC'
url = "{$trafficUrl}"
header = "Authorization: Bearer {$trafficSyncToken}"
header = "Content-Type: application/json"
EOF_TC
chmod 0600 {$trafficCurlCfg}
cat > {$trafficReportBin} <<'EOF_TR'
#!/usr/bin/env bash
set -euo pipefail
umask 077
[ -x /usr/local/bin/ymbk-meter ] || exit 0
exec /usr/local/bin/ymbk-meter -tsubasa-report \
  -ctrl-url "http://127.0.0.1:{$ctrlPort}/v1/users" \
  -state-file "{$trafficStateFile}" \
  -curl-cfg "{$trafficCurlCfg}"
EOF_TR
chmod 0700 {$trafficReportBin}
if [ "\$INIT_SYS" = "systemd" ]; then
  TMP_RS=\$(mktemp)
  TMP_RT=\$(mktemp)
  cat > "\$TMP_RS" <<'EOF_RSS'
[Unit]
Description=Tsubasa per-user traffic delta report ({$nid})
After=network-online.target

[Service]
Type=oneshot
UMask=0077
StandardOutput=null
StandardError=null
ExecStart={$trafficReportBin}
EOF_RSS
  cat > "\$TMP_RT" <<'EOF_RST'
[Unit]
Description=Periodic Tsubasa traffic report ({$nid})

[Timer]
OnBootSec=30s
OnUnitActiveSec=60s
AccuracySec=5s

[Install]
WantedBy=timers.target
EOF_RST
  RS_CHANGED=0
  if [ ! -f /etc/systemd/system/{$trafficReportUnit}.service ] || ! cmp -s "\$TMP_RS" /etc/systemd/system/{$trafficReportUnit}.service; then
    install -m 0600 "\$TMP_RS" /etc/systemd/system/{$trafficReportUnit}.service
    RS_CHANGED=1
  fi
  if [ ! -f /etc/systemd/system/{$trafficReportUnit}.timer ] || ! cmp -s "\$TMP_RT" /etc/systemd/system/{$trafficReportUnit}.timer; then
    install -m 0600 "\$TMP_RT" /etc/systemd/system/{$trafficReportUnit}.timer
    RS_CHANGED=1
  fi
  rm -f "\$TMP_RS" "\$TMP_RT"
  if [ "\$RS_CHANGED" = "1" ]; then
    systemctl daemon-reload
  fi
  if [ "\$RS_CHANGED" = "1" ] || ! systemctl is-active --quiet {$trafficReportUnit}.timer; then
    systemctl enable --now {$trafficReportUnit}.timer >/dev/null 2>&1 || true
  fi
  systemctl start --no-block {$trafficReportUnit}.service >/dev/null 2>&1 || true
else
  (crontab -l 2>/dev/null | grep -v "{$trafficReportBin}" || true; echo "* * * * * {$trafficReportBin} >/dev/null 2>&1") | crontab -
  "{$trafficReportBin}" >/dev/null 2>&1 &
fi
{$vpsSyncBlock}
# Auto-clean old kcp-over-tcp service if this node was switched from kcp to yamabiko
if [ "\$INIT_SYS" = "systemd" ]; then
  if [ -f /etc/systemd/system/kcp-over-tcp-node-{$nid}.service ]; then
    systemctl disable --now kcp-over-tcp-node-{$nid}.service 2>/dev/null || true
    rm -f /etc/systemd/system/kcp-over-tcp-node-{$nid}.service
    systemctl daemon-reload
  fi
else
  rc-service kcp-over-tcp-node-{$nid} stop 2>/dev/null || true
  rc-update del kcp-over-tcp-node-{$nid} default 2>/dev/null || true
  rm -f /etc/init.d/kcp-over-tcp-node-{$nid}
fi
nft delete table inet kcp_landing_node_{$nid} 2>/dev/null || true
rm -f /etc/kcp-over-tcp/node-{$nid}.yaml /etc/kcp-over-tcp/node-{$nid}.sha256
echo "Done! {$rcNodeUnit} ({$tunName}, {$tunAddr}) ready on \$INIT_SYS (hot-reload 127.0.0.1:{$ctrlPort})."
BASH;
        }

        return <<<'BASH'
#!/usr/bin/env bash
echo "ERROR: kcp-over-tcp channel has been removed; switch this node to yamabiko." >&2
exit 1
BASH;
    }

    public static function renderNodeClientInstallScript(object $server, object $node, string $panelUrl): string
    {
        $eff = self::effectiveNodeServer($server, $node);
        $nid = (int) $node->id;
        $localPort = max(1, min(65535, (int) $node->port));
        $displayName = trim((string) $node->name);
        $socksLink = 'socks://Og@127.0.0.1:' . $localPort . '#' . rawurlencode($displayName);

        if ((string) $node->channel !== 'kcp') {
            $url = rtrim($panelUrl, '/')
                . '/api/onenew/yamabiko/server/' . (int) $server->id
                . '/install.sh?token=' . rawurlencode((string) $server->sync_token);
            return "Write-Host 'Yamabiko 节点客户端请使用「用户管理 -> 复制订阅URL -> Yamabiko 订阅链接」获取带用户鉴权的一键安装命令。' -ForegroundColor Yellow\nWrite-Host '当前节点 SOCKS 地址: {$socksLink}' -ForegroundColor Cyan\nWrite-Host '服务端安装: curl -fsSL \"{$url}\" | bash' -ForegroundColor Gray";
        }

        return "Write-Error 'kcp-over-tcp channel has been removed; please use Yamabiko (Tsubasa) nodes.'";
    }
}
