<?php

namespace App\Onenew\LandingLibrary;

use App\Onenew\External\ShareLink;

/**
 * Deterministic loopback SOCKS5 bridge descriptor for tsubasa:// landings.
 *
 * Neither sing-box nor Xray speaks Tsubasa natively. Each referenced tsubasa://
 * landing is served by a headless `yamabiko` process bound strictly to
 * 127.0.0.1:(31000 + id % 1000), keeping ExitProbePayload strict (socks-only).
 */
final class TsubasaBridge
{
    public const BRIDGE_PORT_BASE = 31000;
    public const BRIDGE_PORT_SPAN = 1000;

    public const YAMABIKO_BRIDGE_VERSION = 'v314.75';
    public const YAMABIKO_BRIDGE_AMD64_URL = 'https://github.com/AFK-in-RL/yamabiko/releases/download/v314.75/yamabiko-314.75-linux-amd64.tar.gz';
    public const YAMABIKO_BRIDGE_AMD64_SHA256 = 'd8d9dca0b0dc42d97d5b5f910c22bb5c7f46b682fce443cd85569e390876ccb2';
    public const YAMABIKO_BRIDGE_ARM64_URL = 'https://github.com/AFK-in-RL/yamabiko/releases/download/v314.75/yamabiko-314.75-linux-arm64.tar.gz';
    public const YAMABIKO_BRIDGE_ARM64_SHA256 = '7d96abff9ea415a8df515c95400a5de35b8632deb6e99926a8e08eec78b26280';

    private const ALLOWED_SETTINGS_KEYS = [
        'server',
        'server_port',
        'password',
        'transport',
        'obfs',
        'look',
        'sni',
        'hello',
        'also',
        'ports',
        'via',
        'ip',
        'paths',
        'hop',
        'max_rate',
        'window',
        'fec_target',
        'streams_tcp',
        'streams_udp',
    ];

    public static function portForLanding(int $landingId): int
    {
        abort_unless($landingId > 0, 422, '落地 ID 无效');
        return self::BRIDGE_PORT_BASE + ($landingId % self::BRIDGE_PORT_SPAN);
    }

    public static function isTsubasaPayload(array $payload): bool
    {
        foreach ($payload['variants'] ?? [] as $variant) {
            if (is_array($variant) && ($variant['protocol'] ?? null) === 'tsubasa') {
                return true;
            }
        }
        $link = $payload['link'] ?? '';
        return is_string($link) && str_starts_with(strtolower(trim($link)), 'tsubasa://');
    }

    public static function validateVariant(string $core, array $out, array $parsed): void
    {
        abort_unless(in_array($core, ['singbox', 'xray', 'xray-caddy'], true), 422, '不支持的目标内核');
        abort_if(strlen(json_encode($out, JSON_THROW_ON_ERROR)) > 32768, 422, 'Tsubasa 配置过大');
        abort_if(array_diff(array_keys($out), ['tag', 'protocol', 'settings']), 422, 'Tsubasa 配置含未支持字段');
        abort_unless(($out['protocol'] ?? null) === 'tsubasa', 422, '内核协议与原链接不一致');
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,80}$/D', (string) ($out['tag'] ?? '')), 422, 'Tsubasa 出口名称无效');
        $s = $out['settings'] ?? null;
        abort_unless(is_array($s), 422, 'Tsubasa settings 必须为对象');
        abort_if(array_diff(array_keys($s), self::ALLOWED_SETTINGS_KEYS), 422, 'Tsubasa settings 含未支持参数');

        foreach ($s as $k => $v) {
            if (is_string($v) && preg_match('/[\x00-\x1f\x7f]/', $v)) {
                abort(422, "Tsubasa 参数 {$k} 包含非法控制字符");
            }
        }

        $server = $s['server'] ?? null;
        $port = $s['server_port'] ?? null;
        $password = $s['password'] ?? null;
        abort_unless(is_string($server) && $server !== '' && strlen($server) <= 253, 422, 'Tsubasa 服务器地址无效');
        abort_unless(is_int($port) && $port >= 1 && $port <= 65535, 422, 'Tsubasa 端口无效');
        abort_unless(is_string($password) && $password !== '', 422, 'Tsubasa 密码不能为空');
        abort_unless(strtolower(trim($server, '[]')) === strtolower(trim((string) $parsed['host'], '[]')), 422, '内核协议、地址或端口与原链接不一致');
        abort_unless($port === (int) $parsed['port'], 422, '内核协议、地址或端口与原链接不一致');
        abort_unless($password === (string) $parsed['username'], 422, 'Tsubasa 密码与原链接不一致');

        $transport = strtolower((string) ($s['transport'] ?? 'udp'));
        if ($transport === '' || $transport === 'tcp') {
            $transport = 'udp';
        } elseif ($transport === 'auto') {
            $transport = 'faketcp-auto';
        }
        abort_unless(in_array($transport, ['udp', 'faketcp', 'faketcp-auto'], true), 422, 'Tsubasa transport 无效');

        $obfs = strtolower((string) ($s['obfs'] ?? ''));
        abort_unless(in_array($obfs, ['', 'none', 'tls'], true), 422, 'Tsubasa obfs 无效');

        $look = strtolower((string) ($s['look'] ?? ''));
        abort_unless(in_array($look, ['', 'quic', 'tls'], true), 422, 'Tsubasa look 无效');

        if ($look !== '') {
            abort_if($obfs === 'tls', 422, 'Tsubasa look 与 obfs=tls 不能同时启用');
            if ($look === 'quic') {
                abort_unless(in_array($transport, ['udp', 'faketcp-auto'], true), 422, 'Tsubasa look=quic 仅适用于 udp/faketcp-auto');
            } else {
                abort_unless($transport === 'faketcp', 422, 'Tsubasa look=tls 仅适用于 faketcp');
            }
        }

        if (array_key_exists('sni', $s) && $s['sni'] !== null) {
            abort_unless(is_string($s['sni']) && strlen($s['sni']) <= 253, 422, 'Tsubasa sni 无效');
        }

        $hello = strtolower((string) ($s['hello'] ?? ''));
        abort_unless(in_array($hello, ['', 'browser'], true), 422, 'Tsubasa hello 无效');

        $via = (string) ($s['via'] ?? '');
        abort_unless(!array_key_exists('via', $s) || $s['via'] === null || is_string($s['via']), 422, 'Tsubasa via 无效');

        foreach (['also', 'ports'] as $multiKey) {
            if (!empty($s[$multiKey])) {
                abort_unless(is_string($s[$multiKey]) && strlen($s[$multiKey]) <= 512, 422, "Tsubasa {$multiKey} 无效");
                abort_unless(in_array($transport, ['udp', 'faketcp-auto'], true) && $via === '', 422, "Tsubasa {$multiKey} 仅适用于无 via 的 udp/faketcp-auto");
            }
        }

        if (!empty($s['ports'])) {
            foreach (explode(',', (string) $s['ports']) as $pStr) {
                $pStr = trim($pStr);
                abort_unless(ctype_digit($pStr) && (int) $pStr >= 1 && (int) $pStr <= 65535, 422, 'Tsubasa ports 含无效端口');
            }
        }

        if (array_key_exists('ip', $s) && $s['ip'] !== null && $s['ip'] !== '') {
            abort_unless(is_string($s['ip']) && strlen($s['ip']) <= 64, 422, 'Tsubasa ip 无效');
        }

        if (array_key_exists('paths', $s) && $s['paths'] !== null) {
            abort_unless(is_int($s['paths']) && $s['paths'] >= 1 && $s['paths'] <= 8, 422, 'Tsubasa paths 必须为 1–8 的整数');
        }

        if (array_key_exists('hop', $s) && $s['hop'] !== null && $s['hop'] !== '') {
            abort_unless(is_string($s['hop']) && preg_match('/^\d+(?:ms|s|m|h)$/D', $s['hop']), 422, 'Tsubasa hop 格式无效');
        }

        if (array_key_exists('max_rate', $s) && $s['max_rate'] !== null && $s['max_rate'] !== '') {
            abort_unless(is_string($s['max_rate']) && preg_match('/^\d+[kKmMgG]?$/D', $s['max_rate']), 422, 'Tsubasa max_rate 格式无效');
        }

        if (array_key_exists('window', $s) && $s['window'] !== null && $s['window'] !== '') {
            abort_unless(is_string($s['window']) && preg_match('/^[a-zA-Z0-9-]+$/D', $s['window']), 422, 'Tsubasa window 格式无效');
        }

        if (array_key_exists('fec_target', $s) && $s['fec_target'] !== null) {
            abort_unless((is_int($s['fec_target']) || is_float($s['fec_target'])) && is_finite((float) $s['fec_target']) && (float) $s['fec_target'] > 0 && (float) $s['fec_target'] <= 0.5, 422, 'Tsubasa fec_target 必须大于 0 且不超过 0.5');
        }

        foreach (['streams_tcp', 'streams_udp'] as $bKey) {
            if (array_key_exists($bKey, $s) && $s[$bKey] !== null) {
                abort_unless(is_bool($s[$bKey]), 422, "Tsubasa {$bKey} 必须为布尔值");
            }
        }
    }

    public static function compiledOutbound(int $landingId, string $core, string $tag = 'landing'): array
    {
        $port = self::portForLanding($landingId);
        if ($core === 'singbox') {
            return [
                'tag' => $tag,
                'protocol' => 'socks',
                'settings' => [
                    'server' => '127.0.0.1',
                    'server_port' => $port,
                    'version' => '5',
                ],
            ];
        }
        if ($core === 'xray') {
            return [
                'tag' => $tag,
                'protocol' => 'socks',
                'settings' => [
                    'servers' => [['address' => '127.0.0.1', 'port' => $port]],
                ],
            ];
        }
        if ($core === 'xray-caddy') {
            return [
                'tag' => $tag,
                'protocol' => 'socks',
                'settings' => [
                    'servers' => [['address' => '127.0.0.1', 'port' => $port]],
                ],
                'stream_settings' => [
                    'network' => 'tcp',
                    'security' => 'none',
                ],
            ];
        }
        abort(422, '节点内核未知');
    }

    public static function compiledVariants(int $landingId): array
    {
        return [
            'singbox' => self::compiledOutbound($landingId, 'singbox', 'landing'),
            'xray' => self::compiledOutbound($landingId, 'xray', 'landing'),
            'xray-caddy' => self::compiledOutbound($landingId, 'xray-caddy', 'landing'),
        ];
    }

    public static function singboxOutbound(int $landingId, string $tag): array
    {
        return [
            'type' => 'socks',
            'tag' => $tag,
            'server' => '127.0.0.1',
            'server_port' => self::portForLanding($landingId),
            'version' => '5',
        ];
    }

    public static function extractSettings(array $payload): array
    {
        foreach (['singbox', 'xray', 'xray-caddy'] as $core) {
            $v = $payload['variants'][$core] ?? null;
            if (is_array($v) && ($v['protocol'] ?? null) === 'tsubasa' && is_array($v['settings'] ?? null)) {
                return $v['settings'];
            }
        }
        $link = (string) ($payload['link'] ?? '');
        $parsed = ShareLink::parse($link);
        $p = $parsed['params'];
        $settings = [
            'server' => $parsed['host'],
            'server_port' => (int) $parsed['port'],
            'password' => $parsed['username'],
            'transport' => $p['transport'] ?? 'udp',
        ];
        foreach (['obfs', 'look', 'sni', 'hello', 'also', 'ports', 'via', 'ip', 'hop', 'window'] as $k) {
            if (isset($p[$k]) && $p[$k] !== '') {
                $settings[$k] = $p[$k];
            }
        }
        if (isset($p['max-rate']) && $p['max-rate'] !== '') {
            $settings['max_rate'] = $p['max-rate'];
        }
        if (isset($p['paths']) && ctype_digit((string) $p['paths'])) {
            $settings['paths'] = (int) $p['paths'];
        }
        if (isset($p['fec-target']) && is_numeric($p['fec-target'])) {
            $settings['fec_target'] = (float) $p['fec-target'];
        }
        if (isset($p['streams'])) {
            $settings['streams_tcp'] = in_array(strtolower((string) $p['streams']), ['1', 'true'], true);
        }
        if (isset($p['udp'])) {
            $settings['streams_udp'] = in_array(strtolower((string) $p['udp']), ['1', 'true'], true);
        }
        return $settings;
    }

    /**
     * Build a strictly official tsubasa:// URI for `nodes = [...]` in yamabiko TOML.
     * Extended tuning params (paths, hop, max-rate, window, fec-target, streams, udp)
     * are emitted as top-level TOML keys instead of query params.
     */
    public static function buildOfficialUri(array $settings, int $landingId): string
    {
        $host = trim((string) ($settings['server'] ?? ''), '[]');
        $port = (int) ($settings['server_port'] ?? 0);
        $password = (string) ($settings['password'] ?? '');
        abort_unless($host !== '' && $port >= 1 && $port <= 65535 && $password !== '', 422, 'Tsubasa 落地参数不完整');

        $hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $transport = strtolower(trim((string) ($settings['transport'] ?? 'udp')));
        if ($transport === '' || $transport === 'tcp') {
            $transport = 'udp';
        } elseif ($transport === 'auto') {
            $transport = 'faketcp-auto';
        }
        $look = strtolower(trim((string) ($settings['look'] ?? '')));
        $obfs = strtolower(trim((string) ($settings['obfs'] ?? '')));

        $query = [];
        if ($transport !== 'udp') {
            $query['transport'] = $transport;
        }
        if ($look !== '') {
            $query['look'] = $look;
            $sni = trim((string) ($settings['sni'] ?? ''));
            if ($sni !== '') {
                $query['sni'] = $sni;
            }
        } elseif ($obfs === 'tls') {
            $query['obfs'] = 'tls';
        } elseif ($obfs === 'none') {
            $query['obfs'] = 'none';
        }
        foreach (['hello', 'also', 'ports', 'via', 'ip'] as $k) {
            $v = trim((string) ($settings[$k] ?? ''));
            if ($v !== '') {
                $query[$k] = $v;
            }
        }

        $qs = $query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        return 'tsubasa://' . rawurlencode($password) . '@' . $hostPart . ':' . $port . $qs . '#landing-' . $landingId;
    }

    public static function renderBridgeToml(int $landingId, array $payload): string
    {
        $port = self::portForLanding($landingId);
        $s = self::extractSettings($payload);
        $host = trim((string) ($s['server'] ?? ''), '[]');
        $srvPort = (int) ($s['server_port'] ?? 0);
        $password = (string) ($s['password'] ?? '');
        abort_unless($host !== '' && $srvPort >= 1 && $srvPort <= 65535 && $password !== '', 422, 'Tsubasa 落地参数不完整');
        $hostPart = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $exitSpec = 'landing-' . $landingId . '=' . $hostPart . ':' . $srvPort;

        $transport = strtolower(trim((string) ($s['transport'] ?? 'udp')));
        if ($transport === '' || $transport === 'tcp') {
            $transport = 'udp';
        } elseif ($transport === 'auto') {
            $transport = 'faketcp-auto';
        }
        $look = strtolower(trim((string) ($s['look'] ?? '')));
        $obfs = strtolower(trim((string) ($s['obfs'] ?? '')));
        $sni = trim((string) ($s['sni'] ?? ''));

        $paths = isset($s['paths']) ? max(1, min(8, (int) $s['paths'])) : 4;
        $hop = trim((string) ($s['hop'] ?? ''));
        $maxRate = trim((string) ($s['max_rate'] ?? ''));
        if ($maxRate !== '' && ctype_digit($maxRate)) {
            $maxRate .= 'M';
        }
        $window = trim((string) ($s['window'] ?? ''));
        $fecTarget = (isset($s['fec_target']) && is_numeric($s['fec_target']) && (float) $s['fec_target'] > 0)
            ? (float) $s['fec_target']
            : null;
        $streamsTcp = array_key_exists('streams_tcp', $s) && $s['streams_tcp'] !== null ? (bool) $s['streams_tcp'] : true;
        $streamsUdp = array_key_exists('streams_udp', $s) && $s['streams_udp'] !== null ? (bool) $s['streams_udp'] : true;

        // yamabiko v314.67 runSocksMode() only accepts legacy `password` + `exits`, not `nodes = [...]`.
        $lines = [
            'password = "' . self::escapeTomlString($password) . '"',
            'exits = ["' . self::escapeTomlString($exitSpec) . '"]',
            'transport = "' . self::escapeTomlString($transport) . '"',
            'socks-listen = "127.0.0.1:' . $port . '"',
            'paths = ' . $paths,
            'reorder = true',
        ];
        $tunAddr = self::normalizeTunAddr((string) ($s['ip'] ?? ''));
        if ($tunAddr !== null) {
            $lines[] = 'tun-addr = "' . self::escapeTomlString($tunAddr) . '"';
        }
        $portsRaw = trim((string) ($s['ports'] ?? ''));
        if ($portsRaw !== '') {
            $portItems = [];
            foreach (explode(',', $portsRaw) as $pStr) {
                $pStr = trim($pStr);
                if (ctype_digit($pStr) && (int) $pStr >= 1 && (int) $pStr <= 65535) {
                    $portItems[] = '"' . $pStr . '"';
                }
            }
            if ($portItems) {
                $lines[] = 'server-ports = [' . implode(', ', $portItems) . ']';
            }
        }
        if ($hop !== '') {
            $lines[] = 'hop = "' . self::escapeTomlString($hop) . '"';
        }
        if ($maxRate !== '') {
            $lines[] = 'max-rate = "' . self::escapeTomlString($maxRate) . '"';
        }
        if ($window !== '') {
            $lines[] = 'window = "' . self::escapeTomlString($window) . '"';
        }
        if ($look !== '') {
            $lines[] = 'look = "' . self::escapeTomlString($look) . '"';
            if ($sni !== '') {
                $lines[] = 'look-name = "' . self::escapeTomlString($sni) . '"';
            }
        }
        $lines[] = '';
        $lines[] = '[fec]';
        $lines[] = 'enabled = true';
        if ($fecTarget !== null) {
            $lines[] = 'target = ' . rtrim(rtrim(number_format($fecTarget, 4, '.', ''), '0'), '.');
        }
        $lines[] = '';
        $lines[] = '[obfs]';
        if ($look === '' && $obfs === 'tls') {
            $lines[] = 'enabled = true';
            $lines[] = 'prefix = "tls"';
        } else {
            $lines[] = 'enabled = false';
        }
        $lines[] = '';
        $lines[] = '[streams]';
        $lines[] = 'tcp = ' . ($streamsTcp ? 'true' : 'false');
        $lines[] = 'udp = ' . ($streamsUdp ? 'true' : 'false');

        return implode("\n", $lines) . "\n";
    }

    private static function normalizeTunAddr(string $raw): ?string
    {
        $first = trim(explode(',', $raw, 2)[0]);
        if ($first === '' || !preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})\/(\d{1,2})$/D', $first, $m)) {
            return null;
        }
        $ipLong = ip2long($m[1]);
        $bits = (int) $m[2];
        if ($ipLong === false || $bits < 1 || $bits > 30) {
            return null;
        }
        $ip = $ipLong & 0xFFFFFFFF;
        $firstOctet = ($ip >> 24) & 0xFF;
        // Reject unspecified (0/8), loopback (127/8), multicast (224/4+), broadcast.
        if ($firstOctet === 0 || $firstOctet === 127 || $firstOctet >= 224 || $ip === 0xFFFFFFFF) {
            return null;
        }
        $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
        $network = $ip & $mask;
        $broadcast = $network | ((~$mask) & 0xFFFFFFFF);
        if ($ip === $broadcast) {
            return null;
        }
        if ($ip === $network) {
            $candidate = $network + 2;
            if ($candidate >= $broadcast) {
                $candidate = $network + 1;
            }
            if ($candidate >= $broadcast) {
                return null;
            }
            return long2ip($candidate) . '/' . $bits;
        }
        return long2ip($ip) . '/' . $bits;
    }

    private static function escapeTomlString(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
            abort(422, 'Tsubasa 配置字符串包含非法控制字符');
        }
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}
