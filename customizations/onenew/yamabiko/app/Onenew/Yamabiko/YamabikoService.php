<?php

namespace App\Onenew\Yamabiko;

use Illuminate\Support\Facades\DB;

final class YamabikoService
{
    public const DEFAULT_TSUBASA_VERSION = 'v312.25';
    public const DEFAULT_CLIENT_ZIP_URL = 'https://github.com/AFK-in-RL/yamabiko/releases/download/v312.25/yamabiko-312.25-windows-amd64.zip';
    public const DEFAULT_KCP_VERSION = 'v1.6.3';
    public const DEFAULT_KCP_LINUX_AMD64_URL = 'https://github.com/filefox/kcp-over-tcp/releases/download/v1.6.3/kcp-over-tcp-linux-amd64.tar.gz';
    public const DEFAULT_KCP_LINUX_ARM64_URL = 'https://github.com/filefox/kcp-over-tcp/releases/download/v1.6.3/kcp-over-tcp-linux-arm64.tar.gz';
    public const DEFAULT_KCP_WINDOWS_ZIP_URL = 'https://github.com/filefox/kcp-over-tcp/releases/download/v1.6.3/kcp-over-tcp-windows-amd64.zip';
    public const DEFAULT_SINGBOX_VERSION = 'v1.12.12';
    public const DEFAULT_METER_AMD64_URL = 'https://github.com/chinahch/onenew/releases/download/ymbk-meter-v1.1.1/ymbk-meter-linux-amd64';
    public const DEFAULT_METER_ARM64_URL = 'https://github.com/chinahch/onenew/releases/download/ymbk-meter-v1.1.1/ymbk-meter-linux-arm64';
    public const DEFAULT_LOOK_SITE = 'www.bing.com:443';
    public const DEFAULT_LOOK_NAME = 'www.bing.com';
    public const LOOK_SITE_PRESETS = [
        'www.bing.com',
        'www.intel.com',
        'www.dell.com',
        'www.mozilla.org',
        'cdn.jsdelivr.net',
        'www.figma.com',
    ];
    public const LANDING_REDIRECT_PORT = 12345;

    public static function meterHostForNode(object $node): string
    {
        if ((string) $node->channel === 'kcp') {
            return '127.0.0.1';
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
        $groupIds = self::parseGroupIds($node->group_ids ?? null);
        $aliasRows = DB::table('v2_onenew_yamabiko_nodes')
            ->where('alias_of', (int) $node->id)
            ->where('enabled', true)
            ->get(['group_ids']);
        foreach ($aliasRows as $ar) {
            foreach (self::parseGroupIds($ar->group_ids ?? null) as $gid) {
                $groupIds[] = $gid;
            }
        }
        $groupIds = array_values(array_unique($groupIds));
        if (empty($groupIds)) {
            return [];
        }
        $rows = DB::table('v2_user')
            ->whereIn('group_id', $groupIds)
            ->get(['id', 'token', 'uuid', 'banned', 'expired_at', 'u', 'd', 'transfer_enable']);
        $out = [];
        foreach ($rows as $u) {
            if (self::userPeerStatus($u) !== 'active') {
                continue;
            }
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
        $meterHost = self::meterHostForNode($node);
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
        $nodeCfg = [
            'id' => $nid,
            'listen' => "{$meterHost}:{$meterPort}",
            'users' => $usersPath,
            'report_interval' => 60,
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
  local _b="\$1" _h
  [ -x "\$_b" ] || return 1
  _h=\$("\$_b" -h 2>&1 || true)
  case "\$_h" in
    *-config*)
      case "\$_h" in
        *-check*) return 0 ;;
      esac
      ;;
  esac
  return 1
}
METER_BIN_UPDATED=0
if ! METER_HAS_CFG /usr/local/bin/ymbk-meter; then
  echo "[meter] Downloading ymbk-meter v1.1.1..."
  M_ARCH=\$(uname -m)
  case "\$M_ARCH" in
    x86_64|amd64) M_URL="{$amd64Url}" ;;
    aarch64|arm64) M_URL="{$arm64Url}" ;;
    *) echo "[meter] ERROR: unsupported arch \$M_ARCH" >&2; exit 1 ;;
  esac
  if ! curl -fsSL --max-time 30 "\$M_URL" -o /usr/local/bin/ymbk-meter.tmp || [ ! -s /usr/local/bin/ymbk-meter.tmp ]; then
    rm -f /usr/local/bin/ymbk-meter.tmp
    echo "[meter] ERROR: download ymbk-meter failed; keeping previous service untouched" >&2
    exit 1
  fi
  chmod 0755 /usr/local/bin/ymbk-meter.tmp
  if ! METER_HAS_CFG /usr/local/bin/ymbk-meter.tmp; then
    rm -f /usr/local/bin/ymbk-meter.tmp
    echo "[meter] ERROR: downloaded ymbk-meter missing -config/-check support" >&2
    exit 1
  fi
  mv -f /usr/local/bin/ymbk-meter.tmp /usr/local/bin/ymbk-meter
  METER_BIN_UPDATED=1
fi
if ! METER_HAS_CFG /usr/local/bin/ymbk-meter; then
  echo "[meter] ERROR: ymbk-meter v1.1.1+ not available" >&2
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
if curl -fsSL --max-time 20 -K {$curlCfgPath} -o {$usersPath}.tmp && [ -s {$usersPath}.tmp ]; then
  chmod 0600 {$usersPath}.tmp && mv -f {$usersPath}.tmp {$usersPath}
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
for CFG in /etc/ymbk-meter/node-*.curl; do
  [ -f "\$CFG" ] || continue
  BASE=\$(basename "\$CFG" .curl)
  OUT="/etc/ymbk-meter/\${BASE}-users.json"
  if curl -fsSL --max-time 15 -K "\$CFG" -o "\${OUT}.tmp" && [ -s "\${OUT}.tmp" ]; then
    chmod 0600 "\${OUT}.tmp"
    mv -f "\${OUT}.tmp" "\$OUT"
  else
    rm -f "\${OUT}.tmp"
  fi
done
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

    public static function buildBoundPeerObject(object $server, object $user, ?object $node = null): object
    {
        $socksPort = $node !== null ? max(1, min(65535, (int) $node->port)) : 1084;
        $ctrlPort = ($socksPort >= 1000 && $socksPort <= 60000) ? ($socksPort + 8220) : 9304;
        return (object) [
            'id' => (int) $user->id,
            'name' => self::userPeerName($user),
            'label' => $node !== null ? (string) $node->name : trim((string) $server->name),
            'password' => self::userPeerPassword($server, $user),
            'tunnel_ip' => self::userTunnelIp($server, (int) $user->id),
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
        $gid = (int) ($user->group_id ?? 0);
        if ($gid <= 0) {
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
        $matched = [];
        foreach ($rows as $row) {
            if (!((bool) ($row->enabled ?? false))) {
                continue;
            }
            if (!in_array($gid, self::parseGroupIds($row->group_ids ?? null), true)) {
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
    public static function renderTsubasaUri(object $server, object $peer, ?string $label = null, bool $tcpFallback = false): ?string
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

        $userInfo = implode(':', array_map('rawurlencode', explode(':', $password, 2)));
        $addr = self::formatHostPort($host, $port);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return 'tsubasa://' . $userInfo . '@' . $addr . ($qs !== '' ? '?' . $qs : '') . '#' . rawurlencode($displayName);
    }

    public static function renderUserTsubasaSubscription(object $user, bool $asBase64 = false): string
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
        foreach ($nodes as $n) {
            $srv = $serverMap[(int) $n->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $eff = self::effectiveNodeServer($srv, $n);
            $peer = self::buildBoundPeerObject($eff, $user, $n);
            $uri = self::renderTsubasaUri($eff, $peer, (string) $n->name, false);
            if ($uri !== null) {
                $links[] = $uri;
            }
        }
        if (!empty($links)) {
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
     * @return array{toml: string, active_count: int}
     */
    public static function renderPeersToml(object $server, ?int $now = null): array
    {
        $now ??= time();
        $peers = DB::table('v2_onenew_yamabiko_peers')
            ->where('server_id', (int) $server->id)
            ->orderBy('id')
            ->get();

        $blocks = [];
        $activeCount = 0;
        $seenNames = [];
        $seenIps = [];

        foreach ($peers as $peer) {
            if (!self::isPeerActive($peer, $now)) {
                continue;
            }
            $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
            $seenNames[$name] = true;
            $activeCount++;
            $password = self::escapeTomlString((string) $peer->password);
            $tunnelIp = self::escapeTomlString((string) $peer->tunnel_ip);
            if ($tunnelIp !== '') {
                $seenIps[$tunnelIp] = true;
            }
            $blocks[] = '';
            $blocks[] = "[{$name}]";
            $blocks[] = "password = \"{$password}\"";
            $blocks[] = "ips = [\"{$tunnelIp}\"]";
        }

        // Collect all permission groups attached via Yamabiko SOCKS nodes on this server
        $nodeRows = DB::table('v2_onenew_yamabiko_nodes')
            ->where('server_id', (int) $server->id)
            ->where('channel', 'yamabiko')
            ->where('enabled', true)
            ->get(['group_ids']);
        $groupIds = [];
        foreach ($nodeRows as $nr) {
            foreach (self::parseGroupIds($nr->group_ids ?? null) as $gid) {
                $groupIds[$gid] = true;
            }
        }
        if (!empty($groupIds)) {
            $users = DB::table('v2_user')
                ->whereIn('group_id', array_keys($groupIds))
                ->orderBy('id')
                ->get(['id', 'email', 'token', 'banned', 'expired_at', 'u', 'd', 'transfer_enable']);
            $tunBase = explode('/', trim((string) ($server->tun_addr ?: '10.9.0.1/24')))[0] ?? '10.9.0.1';
            $tunSegs = explode('.', $tunBase);
            $ipA = (count($tunSegs) === 4 && ctype_digit($tunSegs[0])) ? (int) $tunSegs[0] : 10;
            $ipB = (count($tunSegs) === 4 && ctype_digit($tunSegs[1])) ? (int) $tunSegs[1] : 9;
            $ipC = (count($tunSegs) === 4 && ctype_digit($tunSegs[2])) ? (int) $tunSegs[2] : 0;
            $serverHost = (count($tunSegs) === 4 && ctype_digit($tunSegs[3])) ? (int) $tunSegs[3] : 1;
            if ($serverHost > 0) {
                $seenIps["{$ipA}.{$ipB}.{$ipC}.{$serverHost}/32"] = true;
            }
            $nextOct3 = $ipC;
            $nextOct4 = 2;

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
                $password = self::escapeTomlString(self::userPeerPassword($server, $user));
                $rawTunnelIp = self::userTunnelIp($server, (int) $user->id);
                // Ensure unique tunnel_ip per peer: modulo assignment collides when user_id wraps past 150.
                while (isset($seenIps[$rawTunnelIp])) {
                    if ($nextOct4 > 254) {
                        $nextOct4 = 2;
                        $nextOct3 = ($nextOct3 + 1) % 255;
                    }
                    $rawTunnelIp = "{$ipA}.{$ipB}.{$nextOct3}.{$nextOct4}/32";
                    $nextOct4++;
                }
                $seenIps[$rawTunnelIp] = true;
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
        // yamabiko 312.25 supports paths > 1 across udp, faketcp, and faketcp-auto.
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
        $outbound = $variant['settings'];
        if (empty($outbound['type']) && !empty($variant['protocol'])) {
            $outbound['type'] = (string) $variant['protocol'];
        }
        $outbound['tag'] = 'landing';
        $prefVal = strtolower(trim((string) ($node->ip_prefer ?? '')));
        if ($prefVal === 'v4') {
            $outbound['domain_strategy'] = 'prefer_ipv4';
        } elseif ($prefVal === 'v6') {
            $outbound['domain_strategy'] = 'prefer_ipv6';
        }

        return [
            'log' => ['level' => 'warn', 'timestamp' => true],
            'inbounds' => [
                [
                    'type' => 'redirect',
                    'tag' => 'ymbk-redirect',
                    'listen' => '::',
                    'listen_port' => self::LANDING_REDIRECT_PORT,
                ],
            ],
            'outbounds' => [
                $outbound,
                ['type' => 'direct', 'tag' => 'direct'],
            ],
            'route' => [
                'rules' => [
                    ['inbound' => ['ymbk-redirect'], 'action' => 'sniff'],
                    ['ip_is_private' => true, 'outbound' => 'direct'],
                ],
                'final' => 'landing',
            ],
        ];
    }

    public static function renderServerUninstallCommand(): string
    {
        return 'for u in $(ls -1 /etc/systemd/system/ 2>/dev/null | grep -E "^(tsubasa|ymbk|yamabiko|kcp-over-tcp).*\\.(service|timer)$" || true); do systemctl disable --now "$u" 2>/dev/null || true; rm -f "/etc/systemd/system/$u"; done; for t in $(nft list tables 2>/dev/null | awk "{print \$2\":\"\$3}" | grep -E ":(tsubasa|kcp_landing)" || true); do nft delete table "${t%%:*}" "${t#*:}" 2>/dev/null || true; done; (crontab -l 2>/dev/null | grep -vE "tsubasa|ymbk-meter|ymbk-server|yamabiko-node|kcp-over-tcp" || true) | crontab - 2>/dev/null || true; rm -f /usr/local/bin/tsubasa-tun /usr/local/bin/tsubasa-sync.sh /usr/local/bin/tsubasa-node-* /usr/local/bin/ymbk-* /usr/local/bin/yamabiko-* /usr/local/bin/sing-box-ymbk /usr/local/bin/kcp-over-tcp; rm -rf /etc/tsubasa /etc/ymbk-meter /etc/kcp-over-tcp /var/lib/ymbk-* /var/lib/tsubasa*; systemctl daemon-reload 2>/dev/null || true; echo "tsubasa, ymbk-meter, landing, and kcp-over-tcp uninstalled."';
    }

    public static function renderClientUninstallCommand(object $peer): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $peer->name) ?: ('peer' . $peer->id);
        return "\$n='{$safeName}'; Unregister-ScheduledTask -TaskName \"YamabikoAutoStart_\$n\",\"YamabikoCleanup_\$n\" -Confirm:\$false -ErrorAction SilentlyContinue; \$d=\"\$env:LOCALAPPDATA\\Yamabiko\\\$n\"; Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like \"\$d*\" } | Stop-Process -Force; Remove-Item -Recurse -Force \$d -ErrorAction SilentlyContinue; Write-Host \"Yamabiko (\$n) uninstalled.\" -ForegroundColor Green";
    }

    public static function renderServerInstallScript(object $server, string $panelUrl): string
    {
        $version = self::DEFAULT_TSUBASA_VERSION;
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
if [ ! -x /usr/local/bin/sing-box-ymbk ]; then
  SB_URL="https://github.com/SagerNet/sing-box/releases/download/{$sbVer}/sing-box-{$sbVerNoV}-linux-\${T_ARCH}.tar.gz"
  curl -fsSL "\$SB_URL" -o "\$TMP_DIR/sing-box.tar.gz"
  tar -xzf "\$TMP_DIR/sing-box.tar.gz" -C "\$TMP_DIR"
  SB_BIN="\$(find "\$TMP_DIR" -type f -name 'sing-box' | head -n 1)"
  install -m 755 "\$SB_BIN" /usr/local/bin/sing-box-ymbk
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
  x86_64|amd64) T_ARCH="amd64" ;;
  aarch64|arm64) T_ARCH="arm64" ;;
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
  VER_NO_V="\${VERSION#v}"
  URL="https://github.com/AFK-in-RL/tsubasa/releases/download/\${VERSION}/tsubasa-\${VER_NO_V}-linux-\${T_ARCH}.tar.gz"
  curl -fsSL "\$URL" -o "\$TMP_DIR/tsubasa.tar.gz"
  tar -xzf "\$TMP_DIR/tsubasa.tar.gz" -C "\$TMP_DIR"
  BIN="\$(find "\$TMP_DIR" -type f -name 'tsubasa-tun' | head -n 1)"
  if [ -z "\$BIN" ]; then
    echo "tsubasa-tun binary not found in archive" >&2
    exit 1
  fi
  install -m 755 "\$BIN" /usr/local/bin/tsubasa-tun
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

echo "[5/5] Installing kcp-over-tcp server..."
KCP_INSTALL_SCRIPT="\$(curl -fsSL -H "Authorization: Bearer {$token}" "{$panelUrl}/api/onenew/yamabiko/server/{$server->id}/kcp-install.sh" || true)"
if [ -n "\$KCP_INSTALL_SCRIPT" ]; then
  printf '%s\n' "\$KCP_INSTALL_SCRIPT" | bash || echo "Warning: kcp-over-tcp install step failed (check IPv4 / network)." >&2
fi
{$landingBlock}
echo "Done! Both Tsubasa (Yamabiko) and kcp-over-tcp are installed."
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

    public static function kcpListenHost(object $server): string
    {
        $override = trim((string) ($server->kcp_ipv4 ?? ''));
        if ($override !== '') {
            return $override;
        }
        $host = trim((string) ($server->host ?? ''), " []\t\n\r");
        return $host;
    }

    public static function kcpPort(object $server): int
    {
        $p = (int) ($server->kcp_port ?? 40443);
        return ($p >= 1 && $p <= 65535) ? $p : 40443;
    }

    public static function kcpPsk(object $server): string
    {
        $psk = trim((string) ($server->kcp_psk ?? ''));
        if ($psk !== '') {
            return $psk;
        }
        $generated = bin2hex(random_bytes(24));
        DB::table('v2_onenew_yamabiko_servers')->where('id', (int) $server->id)->update(['kcp_psk' => $generated]);
        return $generated;
    }

    public static function renderKcpServerInstallCommand(object $server, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/kcp-install.sh?token=' . rawurlencode((string) $server->sync_token);
        return 'unset HISTFILE; curl -fsSL "' . $url . '" | bash';
    }

    public static function renderKcpClientInstallCommand(object $server, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/kcp-install.ps1?token=' . rawurlencode((string) $server->sync_token);
        return 'irm "' . $url . '" | iex';
    }

    private static function renderKcpSectionYaml(object $cfg, bool $includeAutoTune = true, string $defaultMaxLoss = '0.25'): string
    {
        $rawBw = $cfg->kcp_bandwidth_mbps ?? null;
        $bw = ($rawBw !== null && (int) $rawBw > 0) ? max(1, min(10000, (int) $rawBw)) : null;
        $autoFec = ((bool) ($cfg->kcp_auto_fec ?? false)) ? 'true' : 'false';
        if ($bw === null) {
            return <<<KCP
kcp:
  mode: fast3
  mtu: 1280
  sndwnd: 4096
  rcvwnd: 4096
  data_shards: 10
  parity_shards: 3
  auto_fec: {$autoFec}
KCP;
        }
        $autoTune = ((bool) ($cfg->kcp_auto_tune ?? false)) ? 'true' : 'false';
        $maxLoss = number_format(max(0.05, min(0.90, (float) ($cfg->kcp_brutal_max_loss ?? (float) $defaultMaxLoss))), 2, '.', '');
        $tuneLine = $includeAutoTune ? "\n  auto_tune: {$autoTune}" : '';
        return <<<KCP
kcp:
  mode: brutal
  mtu: 1280
  sndwnd: 4096
  rcvwnd: 4096
  data_shards: 10
  parity_shards: 3
  auto_fec: {$autoFec}
  bandwidth_mbps: {$bw}{$tuneLine}
  brutal_max_loss: {$maxLoss}
  brutal_burst_kb: 48
KCP;
    }

    public static function renderKcpClientYaml(object $server): string
    {
        $host = trim(self::kcpListenHost($server), " []\t\n\r");
        $port = self::kcpPort($server);
        $serverAddr = self::formatHostPort($host, $port);
        $psk = self::escapeTomlString(self::kcpPsk($server));
        $sni = self::escapeTomlString(trim((string) ($server->kcp_sni ?? '')) ?: 'www.microsoft.com');
        $localPort = max(1, min(65535, (int) ($server->kcp_local_port ?? 1083)));
        $kcpSection = self::renderKcpSectionYaml($server, true, '0.25');

        return <<<YAML
mode: client
psk: "{$psk}"
cipher: aes-256-gcm
server_addr: "{$serverAddr}"
verify_checksum: true
keepalive_interval: 20s
conn_num: 1
stripe_conns: auto
tls:
  enabled: true
  sni: "{$sni}"
  alpn: ["h2", "http/1.1"]
  fingerprint: chrome
{$kcpSection}
socks5:
  listen: "127.0.0.1:{$localPort}"
  username: ""
  password: ""
YAML . "\n";
    }

    public static function renderKcpServerInstallScript(object $server): string
    {
        $version = self::DEFAULT_KCP_VERSION;
        $host = self::kcpListenHost($server);
        $port = self::kcpPort($server);
        $psk = self::escapeTomlString(self::kcpPsk($server));
        $sni = self::escapeTomlString(trim((string) ($server->kcp_sni ?? '')) ?: 'www.microsoft.com');
        $kcpSection = self::renderKcpSectionYaml($server, false, '0.50');

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

VERSION="{$version}"
LISTEN_HOST="{$host}"
LISTEN_PORT="{$port}"

if [ "$(id -u)" -ne 0 ]; then
  echo "Please run as root." >&2
  exit 1
fi

# kcp-over-tcp v1.6+ supports IPv4, IPv6 ([addr]:port), and dual-stack [::]:port
if [ -z "\$LISTEN_HOST" ]; then
  LISTEN_ADDR="[::]:\${LISTEN_PORT}"
elif printf '%s' "\$LISTEN_HOST" | grep -Eq '^[0-9]{1,3}(\.[0-9]{1,3}){3}$'; then
  LISTEN_ADDR="\${LISTEN_HOST}:\${LISTEN_PORT}"
elif [[ "\$LISTEN_HOST" == *:* ]]; then
  BARE_V6="\${LISTEN_HOST#[}"
  BARE_V6="\${BARE_V6%]}"
  LISTEN_ADDR="[\${BARE_V6}]:\${LISTEN_PORT}"
else
  # Domain entry: listen dual-stack on the server
  LISTEN_ADDR="[::]:\${LISTEN_PORT}"
fi

ARCH="$(uname -m)"
case "\$ARCH" in
  x86_64|amd64) K_ARCH="amd64" ;;
  aarch64|arm64) K_ARCH="arm64" ;;
  *) echo "Unsupported arch: \$ARCH" >&2; exit 1 ;;
esac

if ! command -v curl >/dev/null 2>&1 || ! command -v nft >/dev/null 2>&1; then
  if command -v apt-get >/dev/null 2>&1; then
    apt-get update -y && apt-get install -y curl tar nftables ca-certificates
  fi
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "\$TMP_DIR"' EXIT

CUR_KCP_VER=\$(cat /etc/kcp-over-tcp/.version 2>/dev/null || echo "")
if [ ! -x /usr/local/bin/kcp-over-tcp ] || [ "\$CUR_KCP_VER" != "\${VERSION}" ]; then
  echo "[1/3] Downloading kcp-over-tcp \${VERSION} (\${K_ARCH})..."
  URL="https://github.com/filefox/kcp-over-tcp/releases/download/\${VERSION}/kcp-over-tcp-linux-\${K_ARCH}.tar.gz"
  curl -fsSL "\$URL" -o "\$TMP_DIR/kcp.tar.gz"
  tar -xzf "\$TMP_DIR/kcp.tar.gz" -C "\$TMP_DIR"
  BIN="\$(find "\$TMP_DIR" -type f -name 'kcp-over-tcp-static' | head -n 1 || true)"
  if [ -z "\$BIN" ]; then
    BIN="\$(find "\$TMP_DIR" -type f -name 'kcp-over-tcp' | head -n 1 || true)"
  fi
  if [ -z "\$BIN" ]; then
    echo "kcp-over-tcp binary not found in archive" >&2
    exit 1
  fi
  install -m 755 "\$BIN" /usr/local/bin/kcp-over-tcp
  mkdir -p /etc/kcp-over-tcp
  echo "\${VERSION}" > /etc/kcp-over-tcp/.version
else
  echo "[1/3] kcp-over-tcp \${VERSION} already installed, skipping download."
fi

echo "[2/3] Writing /etc/kcp-over-tcp/server.yaml..."
mkdir -p /etc/kcp-over-tcp
chmod 700 /etc/kcp-over-tcp
cat > /etc/kcp-over-tcp/server.yaml <<EOF
mode: server
psk: "{$psk}"
cipher: aes-256-gcm
listen_addr: "\${LISTEN_ADDR}"
share_port: false
verify_checksum: true
pending_limit: 4096
pending_timeout: 5s
session_timeout: 120s
tls:
  enabled: true
  server_names:
    - "{$sni}"
{$kcpSection}
EOF
chmod 600 /etc/kcp-over-tcp/server.yaml

echo "[3/3] Starting kcp-over-tcp-server.service..."
cat > /etc/systemd/system/kcp-over-tcp-server.service <<'EOF'
[Unit]
Description=KCP-over-FakeTCP TLS Proxy Server
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/kcp-over-tcp server -c /etc/kcp-over-tcp/server.yaml --auto-firewall --firewall-backend nftables --stats-interval 60s
Restart=always
RestartSec=3
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now kcp-over-tcp-server.service
systemctl restart kcp-over-tcp-server.service
systemctl --no-pager --full status kcp-over-tcp-server.service | head -n 12 || true
echo "Done! kcp-over-tcp listening via Fake-TCP on \${LISTEN_ADDR}."
BASH;
    }

    public static function renderKcpClientInstallScript(object $server, string $panelUrl): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $server->name) ?: ('server' . $server->id);
        $zipUrl = self::DEFAULT_KCP_WINDOWS_ZIP_URL;
        $yamlUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/server/' . (int) $server->id
            . '/kcp-client.yaml?token=' . rawurlencode((string) $server->sync_token);
        $localPort = max(1, min(65535, (int) ($server->kcp_local_port ?? 1083)));
        $displayName = trim((string) $server->name) . '-KCP';
        $socksLink = 'socks://Og@127.0.0.1:' . $localPort . '#' . rawurlencode($displayName);

        return <<<PS
\$ErrorActionPreference = 'Stop'
\$isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not \$isAdmin) {
  Write-Host "请以管理员身份打开 PowerShell 后再运行此命令 (Npcap 抓包与防火墙规则需要管理员权限)。" -ForegroundColor Red
  exit 1
}

\$dir = Join-Path \$env:LOCALAPPDATA "kcp-over-tcp\\{$safeName}"
New-Item -ItemType Directory -Force -Path \$dir | Out-Null
\$exe = Join-Path \$dir "kcp-over-tcp.exe"
\$cfg = Join-Path \$dir "client.yaml"

if (-not (Test-Path \$exe)) {
  Write-Host "[1/4] 正在下载 kcp-over-tcp Windows 客户端..." -ForegroundColor Cyan
  \$zip = Join-Path \$dir "kcp.zip"
  Invoke-WebRequest -Uri "{$zipUrl}" -OutFile \$zip -UseBasicParsing
  Expand-Archive -Path \$zip -DestinationPath \$dir -Force
  Remove-Item \$zip -Force -ErrorAction SilentlyContinue
  \$found = Get-ChildItem -Path \$dir -Recurse -Filter "kcp-over-tcp.exe" | Select-Object -First 1
  if (-not \$found) { throw "压缩包中未找到 kcp-over-tcp.exe" }
  if (\$found.FullName -ne \$exe) { Copy-Item \$found.FullName \$exe -Force }
} else {
  Write-Host "[1/4] 已检测到 kcp-over-tcp.exe，跳过下载。" -ForegroundColor Green
}

Write-Host "[2/4] 正在写入 client.yaml..." -ForegroundColor Cyan
Invoke-WebRequest -Uri "{$yamlUrl}" -OutFile \$cfg -UseBasicParsing

Write-Host "[3/4] 正在注册开机自启任务 (无黑框后台运行 / 最高权限)..." -ForegroundColor Cyan
\$vbs = Join-Path \$dir "run-hidden.vbs"
\$vbsContent = "CreateObject(""WScript.Shell"").Run """"""\$exe"""" client -c """"\$cfg"""" --auto-firewall"", 0, False"
Set-Content -Path \$vbs -Value \$vbsContent -Encoding ASCII
\$autoTask = "KcpOverTcpAutoStart_{$safeName}"
\$action = New-ScheduledTaskAction -Execute "wscript.exe" -Argument ('//B //NoLogo "{0}"' -f \$vbs) -WorkingDirectory \$dir
\$trigger = New-ScheduledTaskTrigger -AtLogOn
\$principal = New-ScheduledTaskPrincipal -UserId \$env:USERNAME -LogonType Interactive -RunLevel Highest
\$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
Register-ScheduledTask -TaskName \$autoTask -Action \$action -Trigger \$trigger -Principal \$principal -Settings \$settings -Force | Out-Null

Write-Host "[4/4] 正在启动 kcp-over-tcp..." -ForegroundColor Cyan
Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
Start-ScheduledTask -TaskName \$autoTask
Write-Host "启动完成！SOCKS5 入站: 127.0.0.1:{$localPort}" -ForegroundColor Green
Write-Host "v2rayN 导入链接: {$socksLink}" -ForegroundColor Cyan

\$npcapSvc = Get-Service -Name npcap -ErrorAction SilentlyContinue
\$npcapDll = (Test-Path "\$env:SystemRoot\\System32\\Npcap\\wpcap.dll") -or (Test-Path "\$env:SystemRoot\\System32\\wpcap.dll")
if (\$npcapSvc -and \$npcapSvc.Status -eq 'Running' -and \$npcapDll) {
  Write-Host "Npcap 检测: 已安装并运行中 ✓" -ForegroundColor Green
} elseif (\$npcapSvc -and \$npcapDll) {
  Write-Host "Npcap 检测: 已安装但未运行，正在尝试启动..." -ForegroundColor Yellow
  try { Start-Service -Name npcap -ErrorAction Stop; Write-Host "Npcap 已启动 ✓" -ForegroundColor Green } catch { Write-Host "Npcap 启动失败，请手动检查服务或重装 Npcap。" -ForegroundColor Red }
} else {
  Write-Host "Npcap 检测: 未安装！kcp-over-tcp 无法抓包，请前往 https://npcap.com/ 安装 (勾选 WinPcap API-compatible Mode)。" -ForegroundColor Red
}
PS;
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
        return [
            'vps' => "systemctl disable --now tsubasa-node-{$nid}.service {$landingUnit} {$syncUnit}.timer {$syncUnit}.service tsubasa-node-{$nid}-peers-sync.timer tsubasa-node-{$nid}-peers-sync.service tsubasa-node-{$nid}-traffic-report.timer tsubasa-node-{$nid}-traffic-report.service ymbk-meter-node-{$nid}.service ymbk-meter-node-{$nid}-sync.timer ymbk-meter-node-{$nid}-sync.service 2>/dev/null || true; rc-service tsubasa-node-{$nid} stop 2>/dev/null || true; rc-service tsubasa-landing-node-{$nid} stop 2>/dev/null || true; rc-service ymbk-meter-node-{$nid} stop 2>/dev/null || true; rc-update del tsubasa-node-{$nid} default 2>/dev/null || true; rc-update del tsubasa-landing-node-{$nid} default 2>/dev/null || true; rc-update del ymbk-meter-node-{$nid} default 2>/dev/null || true; (crontab -l 2>/dev/null | grep -vE '({$syncUnit}\\.sh|tsubasa-node-{$nid}-peers-sync\\.sh|tsubasa-node-{$nid}-traffic-report\\.sh|ymbk-meter-node-{$nid}-sync\\.sh)' || true) | crontab - 2>/dev/null || true; nft delete table inet {$nftTable} 2>/dev/null || true; rm -f /etc/systemd/system/tsubasa-node-{$nid}.service /etc/systemd/system/{$landingUnit} /etc/systemd/system/{$syncUnit}.timer /etc/systemd/system/{$syncUnit}.service /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.timer /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.service /etc/systemd/system/tsubasa-node-{$nid}-traffic-report.timer /etc/systemd/system/tsubasa-node-{$nid}-traffic-report.service /etc/systemd/system/ymbk-meter-node-{$nid}.service /etc/systemd/system/ymbk-meter-node-{$nid}-sync.timer /etc/systemd/system/ymbk-meter-node-{$nid}-sync.service /etc/init.d/tsubasa-node-{$nid} /etc/init.d/tsubasa-landing-node-{$nid} /etc/init.d/ymbk-meter-node-{$nid} /usr/local/bin/{$syncUnit}.sh /usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh /usr/local/bin/tsubasa-node-{$nid}-traffic-report.sh /usr/local/bin/ymbk-meter-node-{$nid}-sync.sh /etc/tsubasa/landing-node-{$nid}.json /etc/tsubasa/node-{$nid}.sha256 /etc/tsubasa/node-{$nid}.curl /etc/tsubasa/peers-node-{$nid}.toml /etc/tsubasa/traffic-node-{$nid}.curl /etc/tsubasa/traffic-state-node-{$nid}.json /etc/ymbk-meter/node-{$nid}-users.json /etc/ymbk-meter/node-{$nid}.curl /etc/ymbk-meter/node-{$nid}.report /etc/ymbk-meter/nodes.d/node-{$nid}.json; [ -x /usr/local/bin/ymbk-meter-rebuild-config.sh ] && /usr/local/bin/ymbk-meter-rebuild-config.sh || true; command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload || true; echo \"tsubasa-node-{$nid} uninstalled.\"",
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
    public static function buildNodeLandingSingboxConfig(object $node, int $redirPort, int $meterSocksPort = 0, ?array &$healthGroups = null, string $clashSecret = '', string $lookSite = ''): ?array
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
        $rules[] = ['ip_is_private' => true, 'outbound' => 'direct'];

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

        if (!$hasGlobal && !$hasRules) {
            $healthGroups = [];
            return null;
        }

        $healthGroups = $groups;
        $outbounds = array_merge($selectors, $outbounds, [['type' => 'direct', 'tag' => 'direct']]);

        $inbounds = [
            [
                'type' => 'redirect',
                'tag' => 'ymbk-node-redirect',
                'listen' => '::',
                'listen_port' => $redirPort,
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
        $resolveRules = [];
        if ($prefVal === 'v4') {
            $resolveRules[] = ['inbound' => $sniffInbounds, 'action' => 'resolve', 'strategy' => 'ipv4_only'];
        } elseif ($prefVal === 'v6') {
            $resolveRules[] = ['inbound' => $sniffInbounds, 'action' => 'resolve', 'strategy' => 'ipv6_only'];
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
cat > {$clashCurl} <<'EOF_HC'
header = "Authorization: Bearer {$clashSecret}"
EOF_HC
chmod 600 {$clashCurl}
cat > {$reportCurl} <<'EOF_HR'
url = "{$reportUrl}"
header = "Authorization: Bearer {$syncToken}"
header = "Content-Type: application/json"
EOF_HR
chmod 600 {$reportCurl}
cat > {$scriptPath} <<'EOF_HS'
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
chmod 0700 {$scriptPath}
if [ "\$INIT_SYS" = "systemd" ]; then
  cat > /etc/systemd/system/{$unit}.service <<'EOF_HUS'
[Unit]
Description=Landing Health Probe ({$nid})
After=network-online.target tsubasa-landing-node-{$nid}.service

[Service]
Type=oneshot
ExecStart={$scriptPath}
EOF_HUS
  cat > /etc/systemd/system/{$unit}.timer <<'EOF_HUT'
[Unit]
Description=Landing Health Probe Timer ({$nid})

[Timer]
OnBootSec=20s
OnUnitActiveSec=30s
AccuracySec=2s

[Install]
WantedBy=timers.target
EOF_HUT
  systemctl daemon-reload
  systemctl enable --now {$unit}.timer
  systemctl start {$unit}.service >/dev/null 2>&1 || true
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
     * @return array<int, array{id: int, channel: string, sha256: string, install_url: string}>
     */
    public static function buildServerSyncManifest(object $server, string $panelUrl): array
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
# ymbk-server-sync-v4
set -euo pipefail
umask 077
if command -v flock >/dev/null 2>&1; then
  exec 9>/run/ymbk-server-__SID__-sync.lock
  flock -n 9 || exit 0
fi
DIR="/etc/ymbk-server"
LOG_FILE="/var/log/ymbk-server-__SID__-sync.log"
CURL_CFG="$DIR/server-__SID__.curl"
STATE_FILE="$DIR/server-__SID__.nodes"
NEW_STATE=$(mktemp)
MANIFEST=$(mktemp)
trap 'rm -f "$NEW_STATE" "$MANIFEST"' EXIT

curl -fsSL --max-time 20 -K "$CURL_CFG" -o "$MANIFEST"

# Apply new or changed nodes (atomic hash update ONLY after install succeeds)
ANY_FAIL=0
while read -r NID CH HASH; do
  [ -n "${NID:-}" ] || continue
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
      rm -f "/usr/local/bin/tsubasa-node-${ONID}-peers-sync.sh" "/usr/local/bin/tsubasa-node-${ONID}-traffic-report.sh" "/etc/tsubasa/node-${ONID}.curl" "/etc/tsubasa/traffic-node-${ONID}.curl" "/etc/tsubasa/traffic-state-node-${ONID}.json" "/etc/tsubasa/peers-node-${ONID}.toml" "$DIR/node-${ONID}.sha256" "/etc/kcp-over-tcp/node-${ONID}.yaml" "/etc/tsubasa/landing-node-${ONID}.json" "/etc/ymbk-meter/node-${ONID}-users.json" "/etc/ymbk-meter/node-${ONID}.curl" "/etc/ymbk-meter/node-${ONID}.report" "/etc/ymbk-meter/nodes.d/node-${ONID}.json"
      [ -x /usr/local/bin/ymbk-meter-rebuild-config.sh ] && /usr/local/bin/ymbk-meter-rebuild-config.sh || true
      nft delete table inet "kcp_landing_node_${ONID}" 2>/dev/null || true
      nft delete table inet "tsubasa_landing_node_${ONID}" 2>/dev/null || true
      command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ] && systemctl daemon-reload || true
    fi
  done < "$STATE_FILE"
fi
mv "$NEW_STATE" "$STATE_FILE"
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
        $manifestUrl = "{$base}/api/onenew/yamabiko/server/{$sid}/sync-manifest.json?format=txt";
        $nodeBaseUrl = "{$base}/api/onenew/yamabiko/node";
        $workerBody = str_replace(
            ['__SID__', '__NODE_BASE__', '__TOK__'],
            [(string) $sid, $nodeBaseUrl, $tok],
            self::renderMasterSyncWorkerBody($server, $panelUrl)
        );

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
echo "Done! Server {$sid} master auto-sync active (every 1m on \$INIT_SYS). New/edited/deleted nodes apply automatically."
BASH;
    }

    public static function renderNodeKcpClientYaml(object $server, object $node): string
    {
        $eff = self::effectiveNodeServer($server, $node);
        return self::renderKcpClientYaml($eff);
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
        $lookSiteForBounce = ((string) ($node->channel ?? 'yamabiko') === 'yamabiko' && (string) ($eff->look_mode ?? 'quic') === 'quic')
            ? (trim((string) ($eff->look_site ?? '')) ?: self::DEFAULT_LOOK_SITE)
            : '';
        $landingCfg = self::buildNodeLandingSingboxConfig($node, $redirPort, $meterSocksPort, $healthGroups, $clashSecret, $lookSiteForBounce);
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
            ['__SID__', '__NODE_BASE__', '__TOK__'],
            [(string) $sid, rtrim($panelUrl, '/') . '/api/onenew/yamabiko/node', (string) $server->sync_token],
            self::renderMasterSyncWorkerBody($server, $panelUrl)
        );
        $vpsSyncBlock = <<<SBLK
if [ -f /usr/local/bin/ymbk-server-{$sid}-sync.sh ] && ! grep -q "ymbk-server-sync-v4" /usr/local/bin/ymbk-server-{$sid}-sync.sh 2>/dev/null; then
  TMP_MSU=\$(mktemp)
  cat > "\$TMP_MSU" <<'EOF_MSU'
{$masterWorkerBody}
EOF_MSU
  if bash -n "\$TMP_MSU" 2>/dev/null; then
    chmod 0700 "\$TMP_MSU"
    mv -f "\$TMP_MSU" /usr/local/bin/ymbk-server-{$sid}-sync.sh
    echo "[sync] Auto-upgraded /usr/local/bin/ymbk-server-{$sid}-sync.sh (v4: shared ymbk-meter cleanup)"
  else
    rm -f "\$TMP_MSU"
  fi
fi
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
            $octet = 9 + ($nid % 200);
            $tunAddr = "10.{$octet}.0.1/24";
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
                $lookSite = ($landingCfg !== null)
                    ? ('127.0.0.1:' . self::landingLookBouncePort($nid))
                    : (trim((string) ($eff->look_site ?? '')) ?: self::DEFAULT_LOOK_SITE);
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
            if (!empty($eff->ymbk_tail_repair)) {
                $extraFlags .= ' -tail-repair';
            }
            $nftTable = "tsubasa_landing_node_{$nid}";
            $nodeUnit = "tsubasa-node-{$nid}.service";
            $rcNodeUnit = "tsubasa-node-{$nid}";
            $rcLandingUnit = "tsubasa-landing-node-{$nid}";
            $tsVer = self::DEFAULT_TSUBASA_VERSION;
            $ctrlPort = 19401 + (($nid > 0 ? $nid - 1 : 0) % 500);
            $peersFile = "/etc/tsubasa/peers-node-{$nid}.toml";
            $peersCurlCfg = "/etc/tsubasa/node-{$nid}.curl";
            $peersSyncBin = "/usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh";
            $peersSyncUnit = "tsubasa-node-{$nid}-peers-sync";
            $peersUrl = rtrim($panelUrl, '/')
                . '/api/onenew/yamabiko/server/' . (int) $server->id
                . '/peers.toml';
            $syncToken = (string) $server->sync_token;
            $nodeArgs = "-mode server -listen \"{$listenSpec}\" -tun \"{$tunName}\" -tun-addr \"{$tunAddr}\" -gateway -fec{$lookFlags}{$streamsFlag}{$tcpFlag}{$extraFlags} -control \"127.0.0.1:{$ctrlPort}\" -peers {$peersFile}";

            $landingBlock = '';
            if ($landingCfg !== null) {
                $landingJson = json_encode($landingCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $landingBlock = <<<LBLK
if [ ! -x /usr/local/bin/sing-box-ymbk ]; then
  echo "[landing] Downloading sing-box v{$sbVer}..."
  ARCH=\$(uname -m)
  case "\$ARCH" in
    x86_64|amd64) SB_ARCH=amd64 ;;
    aarch64|arm64) SB_ARCH=arm64 ;;
    *) echo "ERROR: Unsupported arch for sing-box: \$ARCH" >&2; exit 1 ;;
  esac
  TMP_SB=\$(mktemp -d)
  curl -fSL "https://github.com/SagerNet/sing-box/releases/download/v{$sbVer}/sing-box-{$sbVer}-linux-\${SB_ARCH}.tar.gz" -o "\$TMP_SB/sb.tar.gz"
  tar -xzf "\$TMP_SB/sb.tar.gz" -C "\$TMP_SB"
  install -m 0755 "\$TMP_SB/sing-box-{$sbVer}-linux-\${SB_ARCH}/sing-box" /usr/local/bin/sing-box-ymbk
  rm -rf "\$TMP_SB"
fi
mkdir -p /etc/tsubasa
cat > {$landingJsonPath} <<'EOF_L'
{$landingJson}
EOF_L
chmod 600 {$landingJsonPath}
NFT_APPLY='nft delete table inet {$nftTable} 2>/dev/null || true; nft add table inet {$nftTable}; nft add chain inet {$nftTable} prerouting "{ type nat hook prerouting priority dstnat; policy accept; }"; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet {$nftTable} input iifname != { "lo", "{$tunName}" } tcp dport {$redirPort} drop'
NFT_APPLY_SYS='nft delete table inet {$nftTable} 2>/dev/null || true; nft add table inet {$nftTable}; nft add chain inet {$nftTable} prerouting "{ type nat hook prerouting priority dstnat; policy accept; }"; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} prerouting iifname "{$tunName}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} output "{ type nat hook output priority -100; policy accept; }"; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" ip6 daddr { ::1/128, fc00::/7, fe80::/10 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$nodeUnit}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet {$nftTable} input iifname != { "lo", "{$tunName}" } tcp dport {$redirPort} drop'
if [ "\$INIT_SYS" = "systemd" ]; then
  cat > /etc/systemd/system/{$landingUnit} <<EOF_U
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
  systemctl daemon-reload
  systemctl enable --now {$landingUnit}
  systemctl restart {$landingUnit}
else
  cat > /etc/init.d/{$rcLandingUnit} <<EOF_RC_L
#!/sbin/openrc-run
name="{$rcLandingUnit}"
command="/usr/local/bin/sing-box-ymbk"
command_args="run -c {$landingJsonPath}"
command_background="yes"
pidfile="/run/\${RC_SVCNAME}.pid"
output_log="/var/log/{$rcLandingUnit}.log"
error_log="/var/log/{$rcLandingUnit}.log"
depend() { need net; after {$rcNodeUnit}; }
start_post() { /bin/sh -c '\${NFT_APPLY}'; }
stop_post() { nft delete table inet {$nftTable} 2>/dev/null || true; }
EOF_RC_L
  chmod +x /etc/init.d/{$rcLandingUnit}
  rc-update add {$rcLandingUnit} default >/dev/null 2>&1 || true
  rc-service {$rcLandingUnit} restart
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
    x86_64|amd64) T_ARCH=amd64 ;;
    aarch64|arm64) T_ARCH=arm64 ;;
    *) echo "ERROR: Unsupported arch: \$ARCH" >&2; exit 1 ;;
  esac
  TS_VER=\$(echo "{$tsVer}" | sed 's/^v//')
  TMP_TS=\$(mktemp -d)
  curl -fSL "https://github.com/AFK-in-RL/tsubasa/releases/download/{$tsVer}/tsubasa-\${TS_VER}-linux-\${T_ARCH}.tar.gz" -o "\$TMP_TS/ts.tar.gz"
  tar -xzf "\$TMP_TS/ts.tar.gz" -C "\$TMP_TS"
  BIN_TS=\$(find "\$TMP_TS" -type f -name 'tsubasa-tun' | head -n1 || true)
  [ -n "\$BIN_TS" ] || { echo "ERROR: tsubasa-tun binary not found" >&2; exit 1; }
  install -m 0755 "\$BIN_TS" /usr/local/bin/tsubasa-tun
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

[Install]
WantedBy=multi-user.target
EOF_N
  sed -i "s|-listen \"{$listenSpec}\"|-listen \"\${BIND_LISTEN}\"|" "\$TMP_UNIT"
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
  if [ "\$UNIT_CHANGED" = "1" ] || [ "\$TS_UPDATED" = "1" ] || ! systemctl is-active --quiet {$nodeUnit}; then
    systemctl restart {$nodeUnit}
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
EOF_RC_N
  sed -i "s|-listen \"{$listenSpec}\"|-listen \"\${BIND_LISTEN}\"|" "\$TMP_RC"
  RC_CHANGED=0
  if [ ! -f /etc/init.d/{$rcNodeUnit} ] || ! cmp -s "\$TMP_RC" /etc/init.d/{$rcNodeUnit}; then
    install -m 0755 "\$TMP_RC" /etc/init.d/{$rcNodeUnit}
    RC_CHANGED=1
  fi
  rm -f "\$TMP_RC"
  rc-update add {$rcNodeUnit} default >/dev/null 2>&1 || true
  if [ "\$RC_CHANGED" = "1" ] || [ "\$TS_UPDATED" = "1" ] || ! rc-service {$rcNodeUnit} status >/dev/null 2>&1; then
    rc-service {$rcNodeUnit} restart
  elif [ "\$PEERS_CHANGED" = "1" ]; then
    curl -fsS -X POST --max-time 30 "http://127.0.0.1:{$ctrlPort}/v1/reload" >/dev/null 2>&1 || ( [ -f /run/{$rcNodeUnit}.pid ] && kill -HUP "\$(cat /run/{$rcNodeUnit}.pid)" 2>/dev/null || true )
  fi
fi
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
command -v python3 >/dev/null 2>&1 || exit 0
python3 - <<'PY_TR'
import json, os, re, subprocess, sys, urllib.request, uuid
CTRL_URL = "http://127.0.0.1:{$ctrlPort}/v1/users"
STATE_FILE = "{$trafficStateFile}"
CURL_CFG = "{$trafficCurlCfg}"

def save_state(obj):
    tmp = STATE_FILE + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(obj, f)
    os.replace(tmp, STATE_FILE)

def post_batch(batch_id, deltas):
    payload = json.dumps({"batch_id": batch_id, "users": deltas})
    res = subprocess.run(
        ["curl", "-fsS", "--max-time", "15", "-K", CURL_CFG, "-X", "POST", "--data-binary", "@-"],
        input=payload.encode("utf-8"),
        capture_output=True,
    )
    if res.returncode != 0:
        return False
    try:
        ack = json.loads(res.stdout.decode("utf-8", "replace"))
    except Exception:
        return False
    return ack.get("ok") is True

raw_state = {}
if os.path.exists(STATE_FILE):
    try:
        with open(STATE_FILE, "r", encoding="utf-8") as f:
            raw_state = json.load(f) or {}
    except Exception:
        raw_state = {}

if isinstance(raw_state, dict) and raw_state.get("version") == 3:
    watermark = raw_state.get("watermark") if isinstance(raw_state.get("watermark"), dict) else {}
    backlog = raw_state.get("backlog") if isinstance(raw_state.get("backlog"), dict) else {}
    pending = raw_state.get("pending") if isinstance(raw_state.get("pending"), dict) else None
elif isinstance(raw_state, dict) and raw_state.get("version") == 2:
    watermark = raw_state.get("watermark") if isinstance(raw_state.get("watermark"), dict) else {}
    backlog = {}
    pending = raw_state.get("pending") if isinstance(raw_state.get("pending"), dict) else None
else:
    watermark = raw_state if isinstance(raw_state, dict) else {}
    backlog = {}
    pending = None

MAX_CHUNK = 100 * 1024 * 1024 * 1024

def add_backlog(uid, du, dd):
    if uid <= 0 or (du <= 0 and dd <= 0):
        return
    key = str(uid)
    cur_b = backlog.get(key) if isinstance(backlog.get(key), dict) else {"u": 0, "d": 0}
    backlog[key] = {"u": max(0, int(cur_b.get("u") or 0)) + du, "d": max(0, int(cur_b.get("d") or 0)) + dd}

def persist_v3():
    save_state({"version": 3, "watermark": watermark, "backlog": backlog, "pending": pending})

# Migrate legacy v2 state to v3 BEFORE sampling so sampling NEVER skips a tick while retrying.
if pending and pending.get("batch_id") and isinstance(pending.get("users"), list):
    oversized = any(
        int(x.get("u") or 0) > MAX_CHUNK or int(x.get("d") or 0) > MAX_CHUNK
        for x in pending["users"] if isinstance(x, dict)
    )
    if oversized:
        for x in pending["users"]:
            if not isinstance(x, dict):
                continue
            add_backlog(int(x.get("user_id") or 0), max(0, int(x.get("u") or 0)), max(0, int(x.get("d") or 0)))
        if isinstance(pending.get("next_watermark"), dict):
            watermark = dict(pending["next_watermark"])
        pending = None
        persist_v3()
    elif isinstance(raw_state, dict) and raw_state.get("version") == 2:
        if isinstance(pending.get("next_watermark"), dict):
            watermark = dict(pending["next_watermark"])
        pending = {"batch_id": pending["batch_id"], "users": pending["users"]}
        persist_v3()

# ALWAYS sample /v1/users and fold newly accrued deltas into durable backlog (even while retrying pending),
# so a lost ACK followed by growth and a session counter reset never drops a byte.
try:
    with urllib.request.urlopen(CTRL_URL, timeout=5) as r:
        cur = json.loads(r.read().decode("utf-8"))
except Exception:
    cur = None

if isinstance(cur, list):
    next_watermark = dict(watermark)
    for item in cur:
        if not isinstance(item, dict):
            continue
        name = str(item.get("name", ""))
        m = re.fullmatch(r"u(\d+)", name)
        if not m:
            continue
        uid = int(m.group(1))
        since = str(item.get("since", ""))
        bu = max(0, int(item.get("bytes_from_client") or 0))
        bd = max(0, int(item.get("bytes_to_client") or 0))
        p = watermark.get(name) if isinstance(watermark.get(name), dict) else None
        if p and p.get("since") == since and bu >= int(p.get("u", 0)) and bd >= int(p.get("d", 0)):
            base_u = int(p.get("u", 0))
            base_d = int(p.get("d", 0))
        else:
            base_u = 0
            base_d = 0
        add_backlog(uid, bu - base_u, bd - base_d)
        next_watermark[name] = {"since": since, "u": bu, "d": bd}
    watermark = next_watermark
    persist_v3()

# If an unconfirmed batch is already in flight, retry it with the exact same batch_id & users.
if pending and pending.get("batch_id") and isinstance(pending.get("users"), list):
    if post_batch(pending["batch_id"], pending["users"]):
        pending = None
        persist_v3()
    sys.exit(0)

# Slice at most MAX_CHUNK per user from backlog into a single stable pending batch.
deltas = []
for key in sorted(list(backlog.keys()), key=lambda k: int(k) if k.isdigit() else 0):
    entry = backlog.get(key)
    if not isinstance(entry, dict) or not key.isdigit():
        backlog.pop(key, None)
        continue
    bu = max(0, int(entry.get("u") or 0))
    bd = max(0, int(entry.get("d") or 0))
    if bu == 0 and bd == 0:
        backlog.pop(key, None)
        continue
    su = min(bu, MAX_CHUNK)
    sd = min(bd, MAX_CHUNK)
    rem_u = bu - su
    rem_d = bd - sd
    if rem_u > 0 or rem_d > 0:
        backlog[key] = {"u": rem_u, "d": rem_d}
    else:
        backlog.pop(key, None)
    deltas.append({"user_id": int(key), "u": su, "d": sd})

if not deltas:
    persist_v3()
    sys.exit(0)

batch_id = uuid.uuid4().hex
pending = {"batch_id": batch_id, "users": deltas}
# Persist watermark + remaining backlog + pending chunk atomically BEFORE sending HTTP POST.
persist_v3()
if post_batch(batch_id, deltas):
    pending = None
    persist_v3()
PY_TR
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
else
  (crontab -l 2>/dev/null | grep -v "{$trafficReportBin}" || true; echo "* * * * * {$trafficReportBin} >/dev/null 2>&1") | crontab -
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

        $port = max(1, min(65535, (int) ($eff->kcp_listen_port ?? $eff->kcp_port ?? $node->port)));
        $unit = "kcp-over-tcp-node-{$nid}.service";
        $rcUnit = "kcp-over-tcp-node-{$nid}";
        $rcLandingUnit = "tsubasa-landing-node-{$nid}";
        $cfgFile = "/etc/kcp-over-tcp/node-{$nid}.yaml";
        $nftTable = "kcp_landing_node_{$nid}";
        $baseHost = trim((string) ($eff->kcp_ipv4 ?? '')) ?: trim((string) ($server->host ?? ''));
        $psk = self::escapeTomlString(self::kcpPsk($eff));
        $sni = self::escapeTomlString(trim((string) ($eff->kcp_sni ?? '')) ?: 'www.microsoft.com');
        $kcpSection = self::renderKcpSectionYaml($eff, true, '0.25');
        $kcpVer = self::DEFAULT_KCP_VERSION;
        $kcpAmd64Url = self::DEFAULT_KCP_LINUX_AMD64_URL;
        $kcpArm64Url = self::DEFAULT_KCP_LINUX_ARM64_URL;

        if ($landingCfg !== null) {
            $landingJson = json_encode($landingCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $kcpLandingBlock = <<<KBLK
if [ ! -x /usr/local/bin/sing-box-ymbk ]; then
  echo "[landing] Downloading sing-box v{$sbVer}..."
  ARCH=\$(uname -m)
  case "\$ARCH" in
    x86_64|amd64) SB_ARCH=amd64 ;;
    aarch64|arm64) SB_ARCH=arm64 ;;
    *) echo "ERROR: Unsupported arch for sing-box: \$ARCH" >&2; exit 1 ;;
  esac
  TMP_SB=\$(mktemp -d)
  curl -fSL "https://github.com/SagerNet/sing-box/releases/download/v{$sbVer}/sing-box-{$sbVer}-linux-\${SB_ARCH}.tar.gz" -o "\$TMP_SB/sb.tar.gz"
  tar -xzf "\$TMP_SB/sb.tar.gz" -C "\$TMP_SB"
  install -m 0755 "\$TMP_SB/sing-box-{$sbVer}-linux-\${SB_ARCH}/sing-box" /usr/local/bin/sing-box-ymbk
  rm -rf "\$TMP_SB"
fi
mkdir -p /etc/tsubasa
cat > {$landingJsonPath} <<'EOF_KL'
{$landingJson}
EOF_KL
chmod 600 {$landingJsonPath}
if [ "\$INIT_SYS" = "systemd" ]; then
  cat > /etc/systemd/system/{$landingUnit} <<'EOF_KU'
[Unit]
Description=Local Forwarder Service ({$nid})
After=network-online.target {$unit}
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/sing-box-ymbk run -c {$landingJsonPath}
ExecStartPost=/bin/sh -c 'nft delete table inet {$nftTable} 2>/dev/null || true; nft add table inet {$nftTable}; nft add chain inet {$nftTable} output "{ type nat hook output priority -100; policy accept; }"; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$unit}" ip daddr { 10.0.0.0/8, 127.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$unit}" ip6 daddr { ::1/128, fc00::/7, fe80::/10 } return; nft add rule inet {$nftTable} output socket cgroupv2 level 2 "system.slice/{$unit}" meta l4proto tcp redirect to :{$redirPort}; nft add chain inet {$nftTable} input "{ type filter hook input priority 0; policy accept; }"; nft add rule inet {$nftTable} input iifname != "lo" tcp dport {$redirPort} drop'
ExecStopPost=/bin/sh -c 'nft delete table inet {$nftTable} 2>/dev/null || true'
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF_KU
  systemctl daemon-reload
  systemctl enable --now {$landingUnit}
  systemctl restart {$landingUnit}
  echo "[landing] {$landingUnit} active on :{$redirPort} for {$unit}."
{$healthInstallBlock}
else
  echo "[landing] WARN: KCP-TCP per-node landing forwarder requires systemd cgroupv2; skipping on \$INIT_SYS." >&2
fi
KBLK;
        } else {
            $kcpLandingBlock = <<<KBLK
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
echo "[landing] Node {$nid} set to DIRECT."
KBLK;
        }

        return <<<BASH
#!/usr/bin/env bash
set -euo pipefail

if [ "\$(id -u)" -ne 0 ]; then
  echo "ERROR: Please run as root." >&2
  exit 1
fi

if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
  INIT_SYS=systemd
elif command -v rc-service >/dev/null 2>&1 && [ -d /etc/init.d ]; then
  INIT_SYS=openrc
else
  echo "ERROR: Unsupported init system (need systemd or OpenRC)." >&2
  exit 1
fi
echo "Detected init system: \$INIT_SYS"

if command -v apk >/dev/null 2>&1; then
  apk add --no-cache gcompat libpcap nftables >/dev/null 2>&1 || true
  if [ ! -e /usr/lib/libpcap.so.0.8 ] && [ -e /usr/lib/libpcap.so.1 ]; then
    ln -sf /usr/lib/libpcap.so.1 /usr/lib/libpcap.so.0.8
  fi
fi

ARCH=\$(uname -m)
case "\$ARCH" in
  x86_64|amd64) KCP_URL="{$kcpAmd64Url}" ;;
  aarch64|arm64) KCP_URL="{$kcpArm64Url}" ;;
  *) echo "ERROR: Unsupported architecture: \$ARCH" >&2; exit 1 ;;
esac

CUR_KCP_VER=\$(cat /etc/kcp-over-tcp/.version 2>/dev/null || echo "")
NEED_KCP_DL=0
if [ ! -x /usr/local/bin/kcp-over-tcp ] || [ "\$CUR_KCP_VER" != "{$kcpVer}" ]; then
  NEED_KCP_DL=1
else
  KCP_CHECK_OUT=\$(/usr/local/bin/kcp-over-tcp 2>&1 || true)
  if printf '%s' "\$KCP_CHECK_OUT" | grep -q 'error while loading shared libraries'; then
    NEED_KCP_DL=1
  fi
fi
if [ "\$NEED_KCP_DL" = "1" ]; then
  echo "[1/3] Downloading kcp-over-tcp {$kcpVer} (prefer static)..."
  TMP=\$(mktemp -d)
  trap 'rm -rf "\$TMP"' EXIT
  curl -fSL "\$KCP_URL" -o "\$TMP/kcp.tar.gz"
  tar -xzf "\$TMP/kcp.tar.gz" -C "\$TMP"
  BIN=\$(find "\$TMP" -type f -name 'kcp-over-tcp-static' | head -n1 || true)
  [ -n "\$BIN" ] || BIN=\$(find "\$TMP" -type f -name 'kcp-over-tcp' | head -n1 || true)
  [ -n "\$BIN" ] || { echo "ERROR: kcp-over-tcp binary not found in archive" >&2; exit 1; }
  install -m 0755 "\$BIN" /usr/local/bin/kcp-over-tcp
  mkdir -p /etc/kcp-over-tcp
  echo "{$kcpVer}" > /etc/kcp-over-tcp/.version
else
  echo "[1/3] kcp-over-tcp {$kcpVer} already installed, skipping download."
fi

LISTEN_HOST="{$baseHost}"
# kcp-over-tcp v1.6+ supports literal IPv4, literal IPv6 ([addr]:port), and dual-stack [::]:port.
if [ -z "\$LISTEN_HOST" ]; then
  LISTEN_ADDR="[::]:{$port}"
elif printf '%s' "\$LISTEN_HOST" | grep -Eq '^[0-9]{1,3}(\.[0-9]{1,3}){3}$'; then
  LISTEN_ADDR="\${LISTEN_HOST}:{$port}"
elif [[ "\$LISTEN_HOST" == *:* ]]; then
  BARE_V6="\${LISTEN_HOST#[}"
  BARE_V6="\${BARE_V6%]}"
  LISTEN_ADDR="[\${BARE_V6}]:{$port}"
else
  # Domain entry: listen dual-stack on the server
  echo "[info] listen_host '\$LISTEN_HOST' is a domain; binding dual-stack [::]:{$port}."
  LISTEN_ADDR="[::]:{$port}"
fi

echo "[2/3] Writing {$cfgFile} (listen \$LISTEN_ADDR)..."
mkdir -p /etc/kcp-over-tcp
chmod 700 /etc/kcp-over-tcp
cat > {$cfgFile} <<EOF
mode: server
psk: "{$psk}"
cipher: aes-256-gcm
listen_addr: "\${LISTEN_ADDR}"
share_port: false
verify_checksum: true
keepalive_interval: 20s
conn_num: 1
stripe_conns: auto
tls:
  enabled: true
  sni: "{$sni}"
  alpn: ["h2", "http/1.1"]
  fingerprint: chrome
{$kcpSection}
EOF
chmod 600 {$cfgFile}

echo "[3/3] Starting {$rcUnit} on \$INIT_SYS..."
if [ "\$INIT_SYS" = "systemd" ]; then
  cat > /etc/systemd/system/{$unit} <<'EOF'
[Unit]
Description=KCP-over-FakeTCP Server (Node {$nid} / Port {$port})
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/kcp-over-tcp server -c {$cfgFile} --auto-firewall --firewall-backend nftables --stats-interval 60s
Restart=always
RestartSec=3
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  systemctl reset-failed {$unit} 2>/dev/null || true
  systemctl enable --now {$unit}
  systemctl restart {$unit}
else
  cat > /etc/init.d/{$rcUnit} <<'EOF_RC_K'
#!/sbin/openrc-run
name="{$rcUnit}"
description="KCP-over-FakeTCP Server (Node {$nid} / Port {$port})"
command="/usr/local/bin/kcp-over-tcp"
command_args="server -c {$cfgFile} --auto-firewall --firewall-backend nftables --stats-interval 60s"
command_background="yes"
pidfile="/run/\${RC_SVCNAME}.pid"
output_log="/var/log/{$rcUnit}.log"
error_log="/var/log/{$rcUnit}.log"
depend() { need net; after firewall; }
EOF_RC_K
  chmod +x /etc/init.d/{$rcUnit}
  rc-update add {$rcUnit} default >/dev/null 2>&1 || true
  rc-service {$rcUnit} restart
fi
{$kcpLandingBlock}
{$meterBlock}
{$vpsSyncBlock}
# Auto-clean old tsubasa-tun service if this node was switched from yamabiko to kcp
if [ "\$INIT_SYS" = "systemd" ]; then
  systemctl disable --now tsubasa-node-{$nid}.service tsubasa-node-{$nid}-peers-sync.timer tsubasa-node-{$nid}-peers-sync.service 2>/dev/null || true
  rm -f /etc/systemd/system/tsubasa-node-{$nid}.service /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.timer /etc/systemd/system/tsubasa-node-{$nid}-peers-sync.service
  systemctl daemon-reload
else
  rc-service tsubasa-node-{$nid} stop 2>/dev/null || true
  rc-update del tsubasa-node-{$nid} default 2>/dev/null || true
  rm -f /etc/init.d/tsubasa-node-{$nid}
  (crontab -l 2>/dev/null | grep -v "/usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh" || true) | crontab - 2>/dev/null || true
fi
nft delete table inet tsubasa_landing_node_{$nid} 2>/dev/null || true
rm -f /usr/local/bin/tsubasa-node-{$nid}-peers-sync.sh /etc/tsubasa/node-{$nid}.curl /etc/tsubasa/peers-node-{$nid}.toml /etc/tsubasa/node-{$nid}.sha256
echo "Done! {$rcUnit} listening on \${LISTEN_ADDR} via \$INIT_SYS (auto-sync every 1m)."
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

        $zipUrl = self::DEFAULT_KCP_WINDOWS_ZIP_URL;
        $yamlUrl = rtrim($panelUrl, '/')
            . '/api/onenew/yamabiko/node/' . $nid
            . '/kcp-client.yaml?token=' . rawurlencode((string) $server->sync_token);

        return <<<PS
\$ErrorActionPreference = 'Stop'
\$isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not \$isAdmin) {
  Write-Host "请以管理员身份打开 PowerShell 后再运行此命令 (Npcap 抓包与防火墙规则需要管理员权限)。" -ForegroundColor Red
  exit 1
}

\$dir = Join-Path \$env:LOCALAPPDATA "kcp-over-tcp\\node-{$nid}"
New-Item -ItemType Directory -Force -Path \$dir | Out-Null
\$exe = Join-Path \$dir "kcp-over-tcp.exe"
\$cfg = Join-Path \$dir "client.yaml"

if (-not (Test-Path \$exe)) {
  Write-Host "[1/4] 正在下载 kcp-over-tcp Windows 客户端..." -ForegroundColor Cyan
  \$zip = Join-Path \$dir "kcp.zip"
  Invoke-WebRequest -Uri "{$zipUrl}" -OutFile \$zip -UseBasicParsing
  Expand-Archive -Path \$zip -DestinationPath \$dir -Force
  Remove-Item \$zip -Force -ErrorAction SilentlyContinue
  \$found = Get-ChildItem -Path \$dir -Recurse -Filter "kcp-over-tcp.exe" | Select-Object -First 1
  if (-not \$found) { throw "压缩包中未找到 kcp-over-tcp.exe" }
  if (\$found.FullName -ne \$exe) { Copy-Item \$found.FullName \$exe -Force }
} else {
  Write-Host "[1/4] 已检测到 kcp-over-tcp.exe，跳过下载。" -ForegroundColor Green
}

Write-Host "[2/4] 正在写入 client.yaml (端口 {$localPort})..." -ForegroundColor Cyan
Invoke-WebRequest -Uri "{$yamlUrl}" -OutFile \$cfg -UseBasicParsing

Write-Host "[3/4] 正在注册开机自启任务 (无黑框后台运行 / 最高权限)..." -ForegroundColor Cyan
\$vbs = Join-Path \$dir "run-hidden.vbs"
\$vbsContent = "CreateObject(""WScript.Shell"").Run """"""\$exe"""" client -c """"\$cfg"""" --auto-firewall"", 0, False"
Set-Content -Path \$vbs -Value \$vbsContent -Encoding ASCII
\$autoTask = "KcpOverTcpAutoStart_node{$nid}"
\$action = New-ScheduledTaskAction -Execute "wscript.exe" -Argument ('//B //NoLogo "{0}"' -f \$vbs) -WorkingDirectory \$dir
\$trigger = New-ScheduledTaskTrigger -AtLogOn
\$principal = New-ScheduledTaskPrincipal -UserId \$env:USERNAME -LogonType Interactive -RunLevel Highest
\$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
Register-ScheduledTask -TaskName \$autoTask -Action \$action -Trigger \$trigger -Principal \$principal -Settings \$settings -Force | Out-Null

Write-Host "[4/4] 正在启动 kcp-over-tcp (node-{$nid})..." -ForegroundColor Cyan
Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
Start-ScheduledTask -TaskName \$autoTask
Write-Host "启动完成！SOCKS5 入站: 127.0.0.1:{$localPort}" -ForegroundColor Green
Write-Host "v2rayN 导入链接: {$socksLink}" -ForegroundColor Cyan

\$npcapSvc = Get-Service -Name npcap -ErrorAction SilentlyContinue
\$npcapDll = (Test-Path "\$env:SystemRoot\\System32\\Npcap\\wpcap.dll") -or (Test-Path "\$env:SystemRoot\\System32\\wpcap.dll")
if (\$npcapSvc -and \$npcapSvc.Status -eq 'Running' -and \$npcapDll) {
  Write-Host "Npcap 检测: 已安装并运行中 ✓" -ForegroundColor Green
} elseif (\$npcapSvc -and \$npcapDll) {
  Write-Host "Npcap 检测: 已安装但未运行，正在尝试启动..." -ForegroundColor Yellow
  try { Start-Service -Name npcap -ErrorAction Stop; Write-Host "Npcap 已启动 ✓" -ForegroundColor Green } catch { Write-Host "Npcap 启动失败，请手动检查服务或重装 Npcap。" -ForegroundColor Red }
} else {
  Write-Host "Npcap 检测: 未安装！kcp-over-tcp 无法抓包，请前往 https://npcap.com/ 安装 (勾选 WinPcap API-compatible Mode)。" -ForegroundColor Red
}
PS;
    }

    public static function renderUserKcpSyncCommand(object $user, string $panelUrl): string
    {
        $url = rtrim($panelUrl, '/') . '/api/onenew/yamabiko/sub/' . rawurlencode((string) $user->token) . '/kcp-sync.ps1';
        return 'irm "' . $url . '" | iex';
    }

    /**
     * @return array{ok: bool, status: string, nodes: array<int, array<string, mixed>>, yamabiko_nodes: array<int, array<string, mixed>>}
     */
    public static function buildUserKcpManifest(object $user): array
    {
        $status = self::userPeerStatus($user);
        $account = [
            'expired_at' => ($user->expired_at !== null && (int) $user->expired_at > 0) ? (int) $user->expired_at : null,
            'used_bytes' => max(0, (int) ($user->u ?? 0) + (int) ($user->d ?? 0)),
            'total_bytes' => max(0, (int) ($user->transfer_enable ?? 0)),
        ];
        if ($status !== 'active') {
            return ['ok' => false, 'status' => $status, 'account' => $account, 'nodes' => [], 'yamabiko_nodes' => []];
        }
        $nodes = self::nodesForUser($user);
        if (empty($nodes)) {
            return ['ok' => true, 'status' => $status, 'account' => $account, 'nodes' => [], 'yamabiko_nodes' => []];
        }
        $serverIds = array_values(array_unique(array_map(fn ($n) => (int) $n->server_id, $nodes)));
        $serverMap = DB::table('v2_onenew_yamabiko_servers')
            ->whereIn('id', $serverIds)
            ->where('enabled', true)
            ->get()
            ->keyBy('id')
            ->all();

        $kcpItems = [];
        $ymbkItems = [];
        $seenEffIds = [];
        $targetNodeIds = array_values(array_unique(array_filter(array_map(
            fn ($n) => !empty($n->alias_of) ? (int) $n->alias_of : 0,
            $nodes
        ))));
        $targetNodeMap = empty($targetNodeIds)
            ? []
            : DB::table('v2_onenew_yamabiko_nodes')->whereIn('id', $targetNodeIds)->get()->keyBy('id')->all();
        foreach ($nodes as $n) {
            // Deduplicate runtime client instances by underlying target node ID (aliases share 1 task & meter).
            $effId = !empty($n->alias_of) ? (int) $n->alias_of : (int) $n->id;
            if (isset($seenEffIds[$effId])) {
                continue;
            }
            $seenEffIds[$effId] = true;
            $effNode = (!empty($n->alias_of) && isset($targetNodeMap[$effId])) ? $targetNodeMap[$effId] : $n;
            $srv = $serverMap[(int) $effNode->server_id] ?? null;
            if (!$srv) {
                continue;
            }
            $port = max(1, min(65535, (int) $effNode->port));
            $meterInfo = [
                'vps_host' => self::meterHostForNode($effNode),
                'vps_port' => self::meterPortForNode($effId),
                'username' => 'u' . (int) $user->id,
                'password' => self::meterPasswordForUser($effNode, $user),
            ];
            if ((string) $effNode->channel === 'kcp') {
                $yaml = self::renderNodeKcpClientYaml($srv, $effNode);
                $kcpItems[] = [
                    'id' => $effId,
                    'name' => (string) $effNode->name,
                    'port' => $port,
                    'sha256' => hash('sha256', $yaml),
                    'socks_link' => self::nodeSocksLink($effNode),
                    'yaml' => $yaml,
                    'meter' => $meterInfo,
                ];
            } else {
                $eff = self::effectiveNodeServer($srv, $effNode);
                $peer = self::buildBoundPeerObject($eff, $user, $effNode);
                $peer->local_socks_port = $port;
                $peer->local_control_port = 19300 + ($effId % 500);
                $toml = self::renderClientToml($eff, $peer);
                $ymbkItems[] = [
                    'id' => $effId,
                    'name' => (string) $effNode->name,
                    'port' => $port,
                    'sha256' => hash('sha256', $toml),
                    'socks_link' => self::nodeSocksLink($effNode),
                    'toml' => $toml,
                    'meter' => $meterInfo,
                ];
            }
        }
        return ['ok' => true, 'status' => $status, 'account' => $account, 'nodes' => $kcpItems, 'yamabiko_nodes' => $ymbkItems];
    }

    public static function renderUserKcpSyncScript(object $user, string $panelUrl): string
    {
        $token = rawurlencode((string) $user->token);
        $manifestUrl = rtrim($panelUrl, '/') . '/api/onenew/yamabiko/sub/' . $token . '/kcp-manifest.json';
        $zipUrl = self::DEFAULT_KCP_WINDOWS_ZIP_URL;
        $ymbkZipUrl = trim((string) admin_setting('onenew_yamabiko_client_url', '')) ?: self::DEFAULT_CLIENT_ZIP_URL;

        return <<<PS
\$ErrorActionPreference = 'Stop'
\$isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not \$isAdmin) {
  Write-Host "请以管理员身份打开 PowerShell 后再运行此命令 (Npcap 抓包与防火墙规则需要管理员权限)。" -ForegroundColor Red
  exit 1
}

\$rootDir = Join-Path \$env:LOCALAPPDATA "kcp-over-tcp"
New-Item -ItemType Directory -Force -Path \$rootDir | Out-Null
\$syncPs1 = Join-Path \$rootDir "sync-all.ps1"
\$syncVbs = Join-Path \$rootDir "sync-hidden.vbs"
\$syncLog = Join-Path \$rootDir "sync.log"

\$workerCode = @'
\$ErrorActionPreference = 'Continue'
\$rootDir = Join-Path \$env:LOCALAPPDATA "kcp-over-tcp"
\$sharedExe = Join-Path \$rootDir "kcp-over-tcp.exe"
\$logFile = Join-Path \$rootDir "sync.log"
\$manifestUrl = "{$manifestUrl}"
\$zipUrl = "{$zipUrl}"
\$ymbkZipUrl = "{$ymbkZipUrl}"
\$ymbkRoot = Join-Path \$env:LOCALAPPDATA "Yamabiko"
\$ymbkSharedExe = Join-Path \$ymbkRoot "yamabiko.exe"

function Log-Msg([string]\$msg) {
  \$line = "{0} {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), \$msg
  Add-Content -Path \$logFile -Value \$line -ErrorAction SilentlyContinue
  Write-Host \$msg
}

New-Item -ItemType Directory -Force -Path \$rootDir | Out-Null
try {
  \$resp = Invoke-RestMethod -Uri \$manifestUrl -UseBasicParsing -TimeoutSec 20
} catch {
  Log-Msg "[WARN] 无法拉取 KCP 节点列表: \$(\$_.Exception.Message)"
  exit 0
}

if (-not \$resp -or \$resp.PSObject.Properties.Match('ok').Count -eq 0 -or -not (\$resp.ok -is [bool]) -or -not \$resp.ok) {
  Log-Msg "[WARN] 清单响应无效，保留现有节点任务状态"
  exit 0
}
\$hasNodesProp = (\$resp.PSObject.Properties.Match('nodes').Count -gt 0) -and (\$resp.nodes -is [System.Collections.IList])
\$hasYmbkProp = (\$resp.PSObject.Properties.Match('yamabiko_nodes').Count -gt 0) -and (\$resp.yamabiko_nodes -is [System.Collections.IList])
if (-not \$hasNodesProp -or -not \$hasYmbkProp) {
  Log-Msg "[WARN] 清单缺少有效的 nodes 或 yamabiko_nodes 数组，保留现有节点任务状态"
  exit 0
}

function Test-PositiveIntId(\$v) {
  return (\$null -ne \$v) -and ((\$v -is [int]) -or (\$v -is [long])) -and ([long]\$v -gt 0)
}

\$nodes = @(\$resp.nodes)
\$ymbkNodes = @(\$resp.yamabiko_nodes)
foreach (\$el in \$nodes) {
  if (\$null -eq \$el -or \$el.PSObject.Properties.Match('id').Count -eq 0 -or -not (Test-PositiveIntId \$el.id)) {
    Log-Msg "[WARN] 清单 nodes 项缺少有效正整数 id，保留现有节点任务状态"
    exit 0
  }
}
foreach (\$el in \$ymbkNodes) {
  if (\$null -eq \$el -or \$el.PSObject.Properties.Match('id').Count -eq 0 -or -not (Test-PositiveIntId \$el.id)) {
    Log-Msg "[WARN] 清单 yamabiko_nodes 项缺少有效正整数 id，保留现有节点任务状态"
    exit 0
  }
}
\$activeIds = @(\$nodes | ForEach-Object { [long]\$_.id })
\$activeYmbkIds = @(\$ymbkNodes | ForEach-Object { [long]\$_.id })

# Remove stale KCP node-* tasks/folders no longer allowed
Get-ChildItem -Path \$rootDir -Directory -Filter "node-*" -ErrorAction SilentlyContinue | ForEach-Object {
  if (\$_.Name -match '^node-(\\d+)\$') {
    \$oldId = [int]\$Matches[1]
    if (\$activeIds -notcontains \$oldId) {
      Log-Msg "[-] 移除已下线/无权限节点 node-\$oldId..."
      Unregister-ScheduledTask -TaskName "KcpOverTcpAutoStart_node\$oldId" -Confirm:\$false -ErrorAction SilentlyContinue
      \$oldDir = \$_.FullName
      Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$oldDir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
      Remove-Item -Recurse -Force \$oldDir -ErrorAction SilentlyContinue
    }
  }
}

# Remove stale Yamabiko node-* tasks/folders even when the new manifest is legally empty
if (Test-Path \$ymbkRoot) {
  Get-ChildItem -Path \$ymbkRoot -Directory -Filter "node-*" -ErrorAction SilentlyContinue | ForEach-Object {
    if (\$_.Name -match '^node-(\\d+)\$') {
      \$oldId = [int]\$Matches[1]
      if (\$activeYmbkIds -notcontains \$oldId) {
        Log-Msg "[-] 移除已下线/无权限 Yamabiko node-\$oldId..."
        Unregister-ScheduledTask -TaskName "YamabikoAutoStart_node\$oldId" -Confirm:\$false -ErrorAction SilentlyContinue
        \$oldDir = \$_.FullName
        Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$oldDir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
        Remove-Item -Recurse -Force \$oldDir -ErrorAction SilentlyContinue
      }
    }
  }
}

if (\$nodes.Count -eq 0 -and \$ymbkNodes.Count -eq 0) {
  Log-Msg "[INFO] 当前账号无可用 KCP/Yamabiko 节点 (status=\$(\$resp.status))。"
  exit 0
}

if (\$nodes.Count -gt 0 -and -not (Test-Path \$sharedExe)) {
  Log-Msg "[1/3] 正在下载 kcp-over-tcp Windows 客户端..."
  \$zip = Join-Path \$rootDir "kcp.zip"
  Invoke-WebRequest -Uri \$zipUrl -OutFile \$zip -UseBasicParsing
  \$tmp = Join-Path \$rootDir "_extract"
  Remove-Item -Recurse -Force \$tmp -ErrorAction SilentlyContinue
  Expand-Archive -Path \$zip -DestinationPath \$tmp -Force
  \$found = Get-ChildItem -Path \$tmp -Recurse -Filter "kcp-over-tcp.exe" | Select-Object -First 1
  if (-not \$found) { throw "压缩包中未找到 kcp-over-tcp.exe" }
  Copy-Item \$found.FullName \$sharedExe -Force
  Remove-Item -Recurse -Force \$tmp, \$zip -ErrorAction SilentlyContinue
}

foreach (\$n in \$nodes) {
  \$nid = [int]\$n.id
  \$port = [int]\$n.port
  \$dir = Join-Path \$rootDir "node-\$nid"
  New-Item -ItemType Directory -Force -Path \$dir | Out-Null
  \$exe = Join-Path \$dir "kcp-over-tcp.exe"
  \$cfg = Join-Path \$dir "client.yaml"
  \$hashFile = Join-Path \$dir "config.sha256"
  \$vbs = Join-Path \$dir "run-hidden.vbs"
  \$taskName = "KcpOverTcpAutoStart_node\$nid"

  if (-not (Test-Path \$exe) -and (Test-Path \$sharedExe)) {
    Copy-Item \$sharedExe \$exe -Force
  }

  \$newHash = [string]\$n.sha256
  \$oldHash = if (Test-Path \$hashFile) { (Get-Content -Path \$hashFile -Raw -ErrorAction SilentlyContinue).Trim() } else { "" }
  \$cfgChanged = (\$newHash -ne \$oldHash) -or (-not (Test-Path \$cfg))

  if (\$cfgChanged) {
    [System.IO.File]::WriteAllText(\$cfg, [string]\$n.yaml, (New-Object System.Text.UTF8Encoding(\$false)))
    Set-Content -Path \$hashFile -Value \$newHash -Encoding ASCII -NoNewline
  }

  \$vbsContent = "CreateObject(""WScript.Shell"").Run """"""\$exe"""" client -c """"\$cfg"""" --auto-firewall"", 0, False"
  Set-Content -Path \$vbs -Value \$vbsContent -Encoding ASCII

  \$action = New-ScheduledTaskAction -Execute "wscript.exe" -Argument ('//B //NoLogo "{0}"' -f \$vbs) -WorkingDirectory \$dir
  \$trigger = New-ScheduledTaskTrigger -AtLogOn
  \$principal = New-ScheduledTaskPrincipal -UserId \$env:USERNAME -LogonType Interactive -RunLevel Highest
  \$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
  Register-ScheduledTask -TaskName \$taskName -Action \$action -Trigger \$trigger -Principal \$principal -Settings \$settings -Force | Out-Null

  \$running = Get-CimInstance Win32_Process -Filter "Name='kcp-over-tcp.exe'" -ErrorAction SilentlyContinue | Where-Object { \$_.CommandLine -like "*node-\$nid*" }
  if (\$cfgChanged -or -not \$running) {
    Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 300
    Start-ScheduledTask -TaskName \$taskName
    Set-Content -Path (Join-Path \$dir "fail.count") -Value "0" -Encoding ASCII -NoNewline
    Log-Msg "[✓] 已安装/更新: \$(\$n.name) (127.0.0.1:\$port) -> \$(\$n.socks_link)"
  } else {
    \$failFile = Join-Path \$dir "fail.count"
    \$code = (& curl.exe -s -o NUL --proxy "socks5h://127.0.0.1:\$port" --max-time 4 -w "%{http_code}" "http://www.gstatic.com/generate_204" 2>\$null)
    if (\$code -eq "204" -or \$code -eq "200") {
      if (Test-Path \$failFile) { Set-Content -Path \$failFile -Value "0" -Encoding ASCII -NoNewline }
      Log-Msg "[=] 配置未变化，保持运行: \$(\$n.name) (127.0.0.1:\$port)"
    } else {
      \$fails = 0
      if (Test-Path \$failFile) { [int]::TryParse((Get-Content -Path \$failFile -Raw -ErrorAction SilentlyContinue).Trim(), [ref]\$fails) | Out-Null }
      \$fails++
      if (\$fails -ge 2) {
        Get-Process kcp-over-tcp -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
        Start-Sleep -Milliseconds 300
        Start-ScheduledTask -TaskName \$taskName
        Set-Content -Path \$failFile -Value "0" -Encoding ASCII -NoNewline
        Log-Msg "[HEAL] 连续 \$fails 次探活失败 (HTTP=\$code)，已自动重启: \$(\$n.name) (127.0.0.1:\$port)"
      } else {
        Set-Content -Path \$failFile -Value ([string]\$fails) -Encoding ASCII -NoNewline
        Log-Msg "[WARN] 探活失败 (\$fails/2, HTTP=\$code): \$(\$n.name) (127.0.0.1:\$port)"
      }
    }
  }
}

# --- Sync Yamabiko nodes ---
if (\$ymbkNodes.Count -gt 0) {
  New-Item -ItemType Directory -Force -Path \$ymbkRoot | Out-Null
  if (-not (Test-Path \$ymbkSharedExe)) {
    Log-Msg "[Yamabiko] 正在下载 yamabiko Windows 客户端..."
    \$yZip = Join-Path \$ymbkRoot "yamabiko.zip"
    Invoke-WebRequest -Uri \$ymbkZipUrl -OutFile \$yZip -UseBasicParsing
    \$yTmp = Join-Path \$ymbkRoot "_extract"
    Remove-Item -Recurse -Force \$yTmp -ErrorAction SilentlyContinue
    Expand-Archive -Path \$yZip -DestinationPath \$yTmp -Force
    \$yFound = Get-ChildItem -Path \$yTmp -Recurse -Filter "yamabiko.exe" | Select-Object -First 1
    if (-not \$yFound) { Log-Msg "[ERR] 压缩包中未找到 yamabiko.exe" } else {
      Copy-Item \$yFound.FullName \$ymbkSharedExe -Force
    }
    Remove-Item -Recurse -Force \$yTmp, \$yZip -ErrorAction SilentlyContinue
  }
}

foreach (\$n in \$ymbkNodes) {
  \$nid = [int]\$n.id
  \$port = [int]\$n.port
  \$dir = Join-Path \$ymbkRoot "node-\$nid"
  New-Item -ItemType Directory -Force -Path \$dir | Out-Null
  \$exe = Join-Path \$dir "yamabiko.exe"
  \$cfg = Join-Path \$dir "yamabiko.toml"
  \$hashFile = Join-Path \$dir "config.sha256"
  \$vbs = Join-Path \$dir "run-hidden.vbs"
  \$taskName = "YamabikoAutoStart_node\$nid"

  if (-not (Test-Path \$exe) -and (Test-Path \$ymbkSharedExe)) {
    Copy-Item \$ymbkSharedExe \$exe -Force
  }

  \$newHash = [string]\$n.sha256
  \$oldHash = if (Test-Path \$hashFile) { (Get-Content -Path \$hashFile -Raw -ErrorAction SilentlyContinue).Trim() } else { "" }
  \$cfgChanged = (\$newHash -ne \$oldHash) -or (-not (Test-Path \$cfg))

  if (\$cfgChanged) {
    [System.IO.File]::WriteAllText(\$cfg, [string]\$n.toml, (New-Object System.Text.UTF8Encoding(\$false)))
    Set-Content -Path \$hashFile -Value \$newHash -Encoding ASCII -NoNewline
  }

  \$vbsContent = "CreateObject(""WScript.Shell"").Run """"""\$exe"""" -config """"\$cfg"""""", 0, False"
  Set-Content -Path \$vbs -Value \$vbsContent -Encoding ASCII

  \$action = New-ScheduledTaskAction -Execute "wscript.exe" -Argument ('//B //NoLogo "{0}"' -f \$vbs) -WorkingDirectory \$dir
  \$trigger = New-ScheduledTaskTrigger -AtLogOn
  \$principal = New-ScheduledTaskPrincipal -UserId \$env:USERNAME -LogonType Interactive -RunLevel Highest
  \$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
  Register-ScheduledTask -TaskName \$taskName -Action \$action -Trigger \$trigger -Principal \$principal -Settings \$settings -Force | Out-Null

  \$running = Get-CimInstance Win32_Process -Filter "Name='yamabiko.exe'" -ErrorAction SilentlyContinue | Where-Object { \$_.CommandLine -like "*Yamabiko\\node-\$nid*" }
  if (\$cfgChanged -or -not \$running) {
    Get-Process yamabiko -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force -ErrorAction SilentlyContinue
    Start-Sleep -Milliseconds 300
    Start-ScheduledTask -TaskName \$taskName
    Log-Msg "[✓] Yamabiko 已安装/更新: \$(\$n.name) (127.0.0.1:\$port) -> \$(\$n.socks_link)"
  } else {
    Log-Msg "[=] Yamabiko 配置未变化，保持运行: \$(\$n.name) (127.0.0.1:\$port)"
  }
}

\$npcapSvc = Get-Service -Name npcap -ErrorAction SilentlyContinue
\$npcapDll = (Test-Path "\$env:SystemRoot\\System32\\Npcap\\wpcap.dll") -or (Test-Path "\$env:SystemRoot\\System32\\wpcap.dll")
if (\$npcapSvc -and \$npcapSvc.Status -eq 'Running' -and \$npcapDll) {
  Log-Msg "Npcap 检测: 已安装并运行中 ✓"
} elseif (\$npcapSvc -and \$npcapDll) {
  try { Start-Service -Name npcap -ErrorAction Stop; Log-Msg "Npcap 已启动 ✓" } catch { Log-Msg "[WARN] Npcap 启动失败，请手动检查服务。" }
} else {
  Log-Msg "[WARN] 未检测到 Npcap！请前往 https://npcap.com/ 安装 (勾选 WinPcap API-compatible Mode)。"
}
'@

Set-Content -Path \$syncPs1 -Value \$workerCode -Encoding UTF8
\$syncVbsContent = "CreateObject(""WScript.Shell"").Run ""powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File """"\$syncPs1"""""", 0, False"
Set-Content -Path \$syncVbs -Value \$syncVbsContent -Encoding ASCII

Write-Host "[1/2] 正在注册每 1 分钟自动同步任务 (KcpOverTcpSyncAll)..." -ForegroundColor Cyan
\$tLogon = New-ScheduledTaskTrigger -AtLogOn
\$tRepeat = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
\$syncAction = New-ScheduledTaskAction -Execute "wscript.exe" -Argument ('//B //NoLogo "{0}"' -f \$syncVbs) -WorkingDirectory \$rootDir
\$syncPrincipal = New-ScheduledTaskPrincipal -UserId \$env:USERNAME -LogonType Interactive -RunLevel Highest
\$syncSettings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
Register-ScheduledTask -TaskName "KcpOverTcpSyncAll" -Action \$syncAction -Trigger @(\$tLogon, \$tRepeat) -Principal \$syncPrincipal -Settings \$syncSettings -Force | Out-Null

Write-Host "[2/2] 正在立即同步全部 KCP 节点..." -ForegroundColor Cyan
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File \$syncPs1
Write-Host ""
Write-Host "完成！已开启开机 + 每 1 分钟后台静默自动同步（新增/修改/下线节点无需再手动跑命令）。" -ForegroundColor Green
Write-Host "同步日志: \$syncLog" -ForegroundColor Gray
PS;
    }
}
