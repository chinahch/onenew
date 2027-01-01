import { formatDateTimeInput, parseDateTimeInput } from './datetime-input.mjs';
import { serviceLabels } from './rules.mjs';
import catalog from './catalog.json' with { type: 'json' };
import { toggleLandingService } from './landing-library.mjs';

import { openUserNodeScopeModal, onUserNodeScopeSaved } from './user-node-scope.mjs';

const API = '/api/onenew/admin/yamabiko';

function formatRelativeOrTime(epochSec) {
  if (!epochSec) return '从未同步';
  return formatDateTimeInput(epochSec) || '未知';
}

function peerStatus(peer) {
  if (!peer.enabled) return { label: '已禁用', tone: 'muted' };
  if (peer.is_expired) return { label: '已过期', tone: 'err' };
  if (!peer.expires_at) return { label: '永久', tone: 'ok' };
  const leftSec = peer.expires_at - Math.floor(Date.now() / 1000);
  if (leftSec <= 3 * 86400) return { label: '即将到期', tone: 'warn' };
  return { label: '正常', tone: 'ok' };
}

function userBadge(u) {
  if (u.status === 'banned') return { label: '已封禁', tone: 'err' };
  if (u.status === 'expired') return { label: '已过期', tone: 'err' };
  if (u.status === 'over_quota') return { label: '流量用尽', tone: 'warn' };
  if (!u.expires_at) return { label: '永久', tone: 'ok' };
  const leftSec = u.expires_at - Math.floor(Date.now() / 1000);
  if (leftSec <= 3 * 86400) return { label: '即将到期', tone: 'warn' };
  return { label: '正常', tone: 'ok' };
}

const subModalListeners = new Set();
export function openUserSubscribeModal(user) {
  for (const fn of subModalListeners) fn(user);
}

export function UserSubscribeModalHost({ react: React, get, toast }) {
  const h = React.createElement;
  const [target, setTarget] = React.useState(null);
  const [info, setInfo] = React.useState(null);
  const [loading, setLoading] = React.useState(false);
  const [err, setErr] = React.useState('');

  const fetchLinks = React.useCallback(user => {
    setTarget(user);
    setInfo(null);
    setErr('');
    setLoading(true);
    get(`${API}/user/${Number(user.id)}/links`, { baseURL: '/' })
      .then(res => setInfo(res))
      .catch(e => setErr(e?.message || '获取链接失败'))
      .finally(() => setLoading(false));
  }, [get]);

  React.useEffect(() => {
    subModalListeners.add(fetchLinks);
    return () => subModalListeners.delete(fetchLinks);
  }, [fetchLinks]);

  React.useEffect(() => {
    return onUserNodeScopeSaved(savedUserId => {
      if (target && Number(target.id) === Number(savedUserId)) {
        fetchLinks(target);
      }
    });
  }, [target, fetchLinks]);

  if (!target) return null;

  const copy = async (text, label) => {
    try {
      await copyText(text);
      toast?.success?.(`已复制${label}`);
    } catch {
      toast?.error?.('复制失败');
    }
  };

  const formalUrl = target.subscribe_url || info?.user?.subscribe_url || '';
  const ymbkSubUrl = info?.user?.yamabiko_sub_url || '';
  const tsubasaSubUrl = info?.user?.tsubasa_sub_url || (ymbkSubUrl ? `${ymbkSubUrl}?format=tsubasa` : '');
  const mihomoSubUrl = info?.user?.mihomo_sub_url || (ymbkSubUrl ? `${ymbkSubUrl}?format=mihomo` : '');
  const nodes = info?.nodes || [];
  const uStatus = info?.user ? userBadge(info.user) : null;

  return h('div', backdropClose(() => setTarget(null)),
    h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
      h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
        h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
          h('h3', { style: { margin: 0 } }, `复制订阅链接 · ${target.email}`),
          uStatus && h('span', { className: `onenew-ymbk-badge ${uStatus.tone}` }, uStatus.label),
          info?.user?.node_scope?.enabled && h('span', { className: 'onenew-ymbk-badge warn' },
            `🎯 指定节点隔离 (${info.user.node_scope.caddy_count} Caddy / ${info.user.node_scope.yamabiko_count} Yamabiko)`)
        ),
        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => openUserNodeScopeModal(target) }, '🎯 指定节点')
      ),
      h('div', { className: 'onenew-ymbk-field' },
        h('strong', null, '1. 正式项目订阅链接（原 Xboard 节点）'),
        h('pre', { className: 'onenew-ymbk-code' }, formalUrl || '暂无'),
        h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', disabled: !formalUrl, onClick: () => copy(formalUrl, '正式订阅链接') }, '复制正式订阅链接')
        )
      ),
      h('div', { className: 'onenew-ymbk-field', style: { borderTop: '1px solid rgba(148,163,184,0.28)', paddingTop: '10px' } },
        h('strong', null, '2. Yamabiko (Tsubasa) 订阅链接'),
        loading
          ? h('div', { className: 'onenew-ymbk-note' }, '加载中...')
          : err
            ? h('p', { className: 'onenew-ymbk-err' }, err)
            : h('div', { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
                h('pre', { className: 'onenew-ymbk-code' }, ymbkSubUrl || '暂无'),
                h('div', { className: 'onenew-ymbk-actions' },
                  h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', disabled: !ymbkSubUrl, onClick: () => copy(ymbkSubUrl, 'Yamabiko 订阅链接') }, '复制 Yamabiko 订阅链接'),
                  h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: !tsubasaSubUrl, onClick: () => copy(tsubasaSubUrl, 'tsubasa:// 订阅链接') }, '复制 tsubasa:// 订阅'),
                  h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: !mihomoSubUrl, onClick: () => copy(mihomoSubUrl, 'Mihomo Alpha 订阅链接') }, '复制 Mihomo 订阅')
                ),
                !nodes.length
                  ? h('div', { className: 'onenew-ymbk-note' }, '该用户权限组暂无启用的 SOCKS 节点，请前往左侧「Yamabiko」→ 新建 SOCKS 节点并勾选该权限组。')
                  : nodes.map(n =>
                      h('div', { key: n.id, className: 'onenew-ymbk-card', style: { padding: '10px', display: 'flex', flexDirection: 'column', gap: '6px' } },
                        h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px' } },
                          h('strong', { style: { fontSize: '13px' } }, n.name),
                          h('span', { className: `onenew-ymbk-badge ${n.channel === 'kcp' ? 'warn' : 'ok'}` }, n.channel === 'kcp' ? 'kcp-over-tcp' : 'Yamabiko')
                        ),
                        h('div', { className: 'onenew-ymbk-meta' }, `${n.host}:${n.port} · 绑定服务器: ${n.server_name}`),
                        h('div', { className: 'onenew-ymbk-actions' },
                          h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => copy(n.install_command, `${n.name} 安装命令`) }, '复制客户端安装命令'),
                          h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(n.socks_link, `${n.name} SOCKS 链接`) }, '复制 SOCKS 链接'),
                          n.tsubasa_link && h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(n.tsubasa_link, `${n.name} tsubasa:// 链接`) }, '复制 tsubasa://'),
                          h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(n.config_content, `${n.name} 配置`) }, '复制配置')
                        )
                      )
                    )
              )
      ),
      h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
        h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setTarget(null) }, '关闭')
      )
    )
  );
}

const backdropClose = close => ({
  className: 'onenew-ymbk-modal-mask',
  onMouseDown: e => {
    e.currentTarget.dataset.ymbkBackdropDown = e.target === e.currentTarget ? '1' : '';
  },
  onClick: e => {
    if (e.target === e.currentTarget && e.currentTarget.dataset.ymbkBackdropDown === '1') close();
    e.currentTarget.dataset.ymbkBackdropDown = '';
  },
});

async function copyText(text) {
  if (navigator?.clipboard?.writeText) {
    await navigator.clipboard.writeText(text);
    return;
  }
  const ta = document.createElement('textarea');
  ta.value = text;
  document.body.appendChild(ta);
  ta.select();
  document.execCommand('copy');
  ta.remove();
}

function downloadText(filename, content) {
  const blob = new Blob([content], { type: 'text/plain;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

const DEFAULT_LOOK_NAME = 'www.dell.com';
const DEFAULT_LOOK_SITE = `${DEFAULT_LOOK_NAME}:443`;
const LOOK_SITE_PRESETS = [
  'www.dell.com',
  'www.maersk.com',
  'www.swarovski.com',
  'www.trivago.com',
  'www.bing.com',
  'www.intel.com',
];

const emptyServer = () => ({
  id: null,
  name: '',
  host: '',
  udp_port_start: 15300,
  udp_port_end: 15331,
  tcp_listen_port: 443,
  look_mode: 'quic',
  look_site: DEFAULT_LOOK_SITE,
  look_name: DEFAULT_LOOK_NAME,
  tun_addr: '10.9.0.1/24',
  hop_interval: '10m',
  paths: 4,
  streams_tcp: true,
  kcp_port: 40443,
  kcp_ipv4: '',
  kcp_sni: 'www.microsoft.com',
  kcp_local_port: 1083,
  kcp_bandwidth_mbps: 60,
  kcp_auto_fec: true,
  kcp_auto_tune: false,
  kcp_brutal_max_loss: 0.25,
  landing_enabled: false,
  landing_id: '',
  enabled: true,
  remarks: '',
});

const nextAvailablePort = (nodes) => {
  const used = new Set((nodes || []).map(n => Number(n.port)).filter(p => p > 0 && p < 65536));
  let p = 1083;
  while (used.has(p) && p < 65535) p += 1;
  return p;
};

const emptyNode = (serverId, channel = 'yamabiko', port = 1083, defaultRouteIds = []) => ({
  id: null,
  name: '',
  channel,
  server_id: serverId || '',
  group_ids: [],
  route_ids: [...(Array.isArray(defaultRouteIds) ? defaultRouteIds : [])],
  host: '127.0.0.1',
  port: port || 1083,
  kcp_public_port: '',
  kcp_ipv4: '',
  kcp_sni: 'www.microsoft.com',
  kcp_bandwidth_mbps: '',
  kcp_auto_fec: true,
  kcp_auto_tune: false,
  kcp_brutal_max_loss: 0.25,
  udp_port_start: '',
  udp_port_end: '',
  tcp_listen_port: 8443,
  look_mode: 'quic',
  look_site: DEFAULT_LOOK_SITE,
  look_name: DEFAULT_LOOK_NAME,
  hop_interval: '3m',
  paths: 4,
  streams_tcp: true,
  ymbk_transport: 'udp',
  ymbk_max_rate: '',
  ymbk_window: '',
  ymbk_fec_target: '',
  ymbk_tail_repair: true,
  landing_enabled: false,
  landing_id: '',
  landing_backup_id: '',
  landing_rules: [],
  ip_prefer: '',
  sort: 0,
  enabled: true,
  remarks: '',
});

const emptyPeer = serverId => ({
  id: null,
  server_id: serverId,
  name: '',
  label: '',
  tunnel_ip: '',
  local_socks_port: 1080,
  local_control_port: 9301,
  expires_text: '',
  enabled: true,
  remarks: '',
});

export function YamabikoPage({ react: React, get, post }) {
  const h = React.createElement;
  const [data, setData] = React.useState({ servers: [], peers: [], settings: {} });
  const [loading, setLoading] = React.useState(true);
  const [error, setError] = React.useState('');
  const [notice, setNotice] = React.useState('');
  const [selectedServerId, setSelectedServerId] = React.useState(null);
  const [dragNodeIdx, setDragNodeIdx] = React.useState(null);
  const [dropNodeIdx, setDropNodeIdx] = React.useState(null);

  const [serverModal, setServerModal] = React.useState(null);
  const [nodeModal, setNodeModal] = React.useState(null);
  const [nodeLinkModal, setNodeLinkModal] = React.useState(null);
  const [nodeCmdModal, setNodeCmdModal] = React.useState(null);
  const [peerModal, setPeerModal] = React.useState(null);
  const [cmdModal, setCmdModal] = React.useState(null);
  const [exportModal, setExportModal] = React.useState(null);
  const [showSettings, setShowSettings] = React.useState(false);
  const [clientUrlDraft, setClientUrlDraft] = React.useState('');
  const [busy, setBusy] = React.useState(false);

  const load = React.useCallback(async ({ silent = false } = {}) => {
    if (!silent) {
      setLoading(true);
      setError('');
    }
    try {
      const res = await get(`${API}/overview`, { baseURL: '/' });
      setData(res || { servers: [], peers: [], settings: {} });
      if (!silent) {
        setClientUrlDraft(res?.settings?.client_download_url || '');
      }
      const list = res?.servers || [];
      setSelectedServerId(prev => {
        if (prev && list.some(s => s.id === prev)) return prev;
        return list.length ? list[0].id : null;
      });
    } catch (e) {
      if (!silent) setError(e?.message || '加载 Yamabiko 数据失败');
    } finally {
      if (!silent) setLoading(false);
    }
  }, [get]);

  React.useEffect(() => {
    load();
  }, [load]);

  const flash = msg => {
    setNotice(msg);
    setTimeout(() => setNotice(cur => (cur === msg ? '' : cur)), 2500);
  };

  const pendingSyncNodes = (data.nodes || []).filter(n => {
    if (!n.enabled || n.alias_of) return false;
    if (n.server_ws_online && Number(n.server_wanted_rev || 0) > 0) {
      return Number(n.server_applied_rev || 0) < Number(n.server_wanted_rev || 0);
    }
    const last = Number(n.server_last_sync_at || 0);
    const upd = Number(n.updated_ts || 0);
    return last > 0 && (Math.floor(Date.now() / 1000) - last <= 180) && upd > 0 && last < upd;
  });
  const hasPendingSync = pendingSyncNodes.length > 0;
  const prevPendingRef = React.useRef(false);
  const pollStartedRef = React.useRef(0);

  React.useEffect(() => {
    if (prevPendingRef.current && !hasPendingSync) {
      const msVals = (data.servers || [])
        .filter(s => s.ws_online && Number(s.last_sync_ms) > 0)
        .map(s => Number(s.last_sync_ms));
      const latestMs = msVals.length ? Math.min(...msVals) : null;
      flash(latestMs ? `节点配置已热下发并生效（${latestMs}ms）` : '节点配置已热下发并生效');
    }
    prevPendingRef.current = hasPendingSync;
    if (!hasPendingSync) {
      pollStartedRef.current = 0;
      return undefined;
    }
    if (!pollStartedRef.current) {
      pollStartedRef.current = Date.now();
    }
    const timer = setInterval(() => {
      if (Date.now() - pollStartedRef.current > 20000) {
        clearInterval(timer);
        return;
      }
      load({ silent: true });
    }, 1000);
    return () => clearInterval(timer);
  }, [hasPendingSync, load]);

  const handleCopy = async (text, label) => {
    try {
      await copyText(text);
      flash(`已复制${label}`);
    } catch {
      setError('复制失败，请手动选中复制');
    }
  };

  const selectedServer = (data.servers || []).find(s => s.id === selectedServerId) || null;
  const serverPeers = selectedServer
    ? (data.peers || []).filter(p => p.server_id === selectedServer.id)
    : [];
  const allGroups = data.groups || [];
  const allRoutes = data.routes || [];
  const defaultRouteIds = Array.isArray(data.default_route_ids) ? data.default_route_ids : [];
  const allNodes = data.nodes || [];
  const allLandings = data.landings || [];
  const selfStealSites = Array.isArray(data.self_steal_sites) ? data.self_steal_sites : [];
  const groupNameMap = Object.fromEntries(allGroups.map(g => [g.id, g.name]));
  const routeNameMap = Object.fromEntries(allRoutes.map(r => [r.id, r.remarks]));
  const serverNameMap = Object.fromEntries((data.servers || []).map(s => [s.id, s.name]));
  const landingNameMap = Object.fromEntries(allLandings.map(l => [l.id, l.name]));

  const saveSettings = async () => {
    setBusy(true);
    setError('');
    try {
      await post(`${API}/settings`, { client_download_url: clientUrlDraft.trim() }, { baseURL: '/' });
      flash('客户端直链设置已保存');
      await load();
    } catch (e) {
      setError(e?.message || '保存设置失败');
    } finally {
      setBusy(false);
    }
  };

  const submitServer = async e => {
    e.preventDefault();
    if (!serverModal) return;
    setBusy(true);
    setError('');
    try {
      const res = await post(`${API}/servers/save`, {
        ...serverModal,
        udp_port_start: Number(serverModal.udp_port_start),
        udp_port_end: Number(serverModal.udp_port_end),
        tcp_listen_port: serverModal.tcp_listen_port === '' || serverModal.tcp_listen_port === null
          ? null
          : Number(serverModal.tcp_listen_port),
        paths: Number(serverModal.paths || 4),
      }, { baseURL: '/' });
      setServerModal(null);
      await load();
      if (res?.id) setSelectedServerId(res.id);
      flash('节点已保存');
    } catch (err) {
      setError(err?.message || '保存节点失败');
    } finally {
      setBusy(false);
    }
  };

  const deleteServer = async server => {
    if (!window.confirm(`确定删除节点「${server.name}」及其下全部子账号吗？`)) return;
    setBusy(true);
    try {
      await post(`${API}/servers/delete`, { id: server.id }, { baseURL: '/' });
      await load();
      flash('节点已删除');
    } catch (err) {
      setError(err?.message || '删除节点失败');
    } finally {
      setBusy(false);
    }
  };

  const rotateServerToken = async server => {
    if (!window.confirm(`轮换「${server.name}」的同步 Token 后，需要在 VPS 重新执行接入命令。继续？`)) return;
    setBusy(true);
    try {
      await post(`${API}/servers/rotate-token`, { id: server.id }, { baseURL: '/' });
      await load();
      flash('同步 Token 已轮换');
    } catch (err) {
      setError(err?.message || '轮换失败');
    } finally {
      setBusy(false);
    }
  };

  const openServerInstall = async server => {
    try {
      const res = await get(`${API}/servers/${server.id}/install-command`, { baseURL: '/' });
      setCmdModal({ name: server.name, command: res.command, uninstallCommand: res.uninstall_command, syncUrl: res.sync_url });
    } catch (err) {
      setError(err?.message || '获取接入命令失败');
    }
  };

  const submitNode = async e => {
    e.preventDefault();
    if (!nodeModal) return;
    if (!nodeModal.server_id) {
      setError('请选择绑定的服务器');
      return;
    }
    setBusy(true);
    setError('');
    try {
      const base = {
        id: nodeModal.id || undefined,
        alias_of: nodeModal.alias_of ? Number(nodeModal.alias_of) : null,
        name: nodeModal.name,
        channel: nodeModal.channel,
        server_id: Number(nodeModal.server_id),
        group_ids: nodeModal.group_ids || [],
        route_ids: Array.isArray(nodeModal.route_ids) ? nodeModal.route_ids.map(Number).filter(n => n > 0) : [],
        host: nodeModal.host,
        port: Number(nodeModal.port),
        landing_enabled: !!(nodeModal.landing_enabled && nodeModal.landing_id),
        landing_id: (nodeModal.landing_enabled && nodeModal.landing_id) ? Number(nodeModal.landing_id) : null,
        landing_backup_id: (nodeModal.landing_enabled && nodeModal.landing_id && nodeModal.landing_backup_id && Number(nodeModal.landing_backup_id) !== Number(nodeModal.landing_id)) ? Number(nodeModal.landing_backup_id) : null,
        landing_rules: (Array.isArray(nodeModal.landing_rules) ? nodeModal.landing_rules : [])
          .map(r => {
            const lid = Number(r?.landing_id || 0);
            const bid = r?.backup_landing_id ? Number(r.backup_landing_id) : 0;
            const out = {
              landing_id: lid,
              domains: [...new Set((Array.isArray(r?.domains) ? r.domains : String(r?.domains || '').split(/[\s,，]+/)).map(x => String(x).trim().toLowerCase()).filter(Boolean))],
            };
            if (bid > 0 && bid !== lid) out.backup_landing_id = bid;
            return out;
          })
          .filter(r => r.landing_id > 0 && r.domains.length > 0),
        ip_prefer: nodeModal.ip_prefer || '',
        sort: Number(nodeModal.sort || 0),
        enabled: !!nodeModal.enabled,
        remarks: nodeModal.remarks || '',
      };
      const payload = nodeModal.channel === 'kcp'
        ? {
            ...base,
            kcp_public_port: nodeModal.kcp_public_port ? Number(nodeModal.kcp_public_port) : null,
            kcp_ipv4: (nodeModal.kcp_ipv4 || '').trim(),
            kcp_sni: (nodeModal.kcp_sni || '').trim() || 'www.microsoft.com',
            kcp_bandwidth_mbps: (nodeModal.kcp_bandwidth_mbps !== '' && nodeModal.kcp_bandwidth_mbps !== null && Number(nodeModal.kcp_bandwidth_mbps) > 0) ? Number(nodeModal.kcp_bandwidth_mbps) : null,
            kcp_auto_fec: !!nodeModal.kcp_auto_fec,
            kcp_auto_tune: !!nodeModal.kcp_auto_tune,
            kcp_brutal_max_loss: Number(nodeModal.kcp_brutal_max_loss ?? 0.25),
          }
        : {
            ...base,
            udp_port_start: nodeModal.udp_port_start ? Number(nodeModal.udp_port_start) : null,
            udp_port_end: nodeModal.udp_port_end ? Number(nodeModal.udp_port_end) : null,
            tcp_listen_port: nodeModal.tcp_listen_port ? Number(nodeModal.tcp_listen_port) : null,
            look_mode: nodeModal.look_mode || 'quic',
            look_site: (nodeModal.look_site || '').trim() || DEFAULT_LOOK_SITE,
            look_name: (nodeModal.look_name || '').trim() || DEFAULT_LOOK_NAME,
            hop_interval: (nodeModal.hop_interval || '').trim() || '3m',
            paths: Number(nodeModal.paths || 4),
            streams_tcp: !!nodeModal.streams_tcp,
            ymbk_transport: nodeModal.ymbk_transport || 'udp',
            ymbk_max_rate: (nodeModal.ymbk_max_rate || '').trim(),
            ymbk_window: (nodeModal.ymbk_window || '').trim(),
            ymbk_fec_target: nodeModal.ymbk_fec_target !== '' && nodeModal.ymbk_fec_target !== null ? Number(nodeModal.ymbk_fec_target) : null,
            ymbk_tail_repair: !!nodeModal.ymbk_tail_repair,
          };
      await post(`${API}/nodes/save`, payload, { baseURL: '/' });
      setNodeModal(null);
      await load();
      flash('SOCKS 节点已保存');
    } catch (err) {
      setError(err?.message || '保存 SOCKS 节点失败');
    } finally {
      setBusy(false);
    }
  };

  const openNodeCmd = async node => {
    setBusy(true);
    setError('');
    try {
      const res = await get(`${API}/nodes/${node.id}/install-command`, { baseURL: '/' });
      setNodeCmdModal(res);
    } catch (err) {
      setError(err?.message || '获取节点安装命令失败');
    } finally {
      setBusy(false);
    }
  };

  const toggleNode = async node => {
    setBusy(true);
    try {
      await post(`${API}/nodes/toggle`, { id: node.id, enabled: !node.enabled }, { baseURL: '/' });
      await load();
      flash(!node.enabled ? '节点已启用' : '节点已停用');
    } catch (err) {
      setError(err?.message || '切换节点状态失败');
    } finally {
      setBusy(false);
    }
  };

  const reorderNodes = async (fromIdx, toIdx) => {
    if (fromIdx === null || toIdx === null || fromIdx === toIdx) return;
    if (fromIdx < 0 || fromIdx >= allNodes.length || toIdx < 0 || toIdx >= allNodes.length) return;
    const nextNodes = [...allNodes];
    const [moved] = nextNodes.splice(fromIdx, 1);
    nextNodes.splice(toIdx, 0, moved);
    const ids = nextNodes.map(n => n.id);
    setData(prev => ({ ...prev, nodes: nextNodes }));
    setBusy(true);
    try {
      await post(`${API}/nodes/reorder`, { ids }, { baseURL: '/' });
      flash('节点顺序已更新');
    } catch (err) {
      setError(err?.message || '调整节点顺序失败');
      await load();
    } finally {
      setBusy(false);
    }
  };

  const deleteNode = async node => {
    if (!window.confirm(`确定删除 SOCKS 节点「${node.name}」吗？`)) return;
    setBusy(true);
    try {
      await post(`${API}/nodes/delete`, { id: node.id }, { baseURL: '/' });
      await load();
      flash('SOCKS 节点已删除');
    } catch (err) {
      setError(err?.message || '删除节点失败');
    } finally {
      setBusy(false);
    }
  };

  const submitPeer = async e => {
    e.preventDefault();
    if (!peerModal) return;
    let expiresAt = null;
    const rawExp = String(peerModal.expires_text || '').trim();
    if (rawExp) {
      expiresAt = parseDateTimeInput(rawExp);
      if (expiresAt === null) {
        setError('到期时间格式无效，示例：2027-01-20 23:59:59（留空表示永久）');
        return;
      }
    }
    setBusy(true);
    setError('');
    try {
      await post(`${API}/peers/save`, {
        id: peerModal.id,
        server_id: Number(peerModal.server_id),
        name: peerModal.name.trim(),
        label: peerModal.label.trim(),
        tunnel_ip: peerModal.tunnel_ip.trim() || null,
        local_socks_port: Number(peerModal.local_socks_port || 1080),
        local_control_port: Number(peerModal.local_control_port || 9301),
        expires_at: expiresAt,
        enabled: !!peerModal.enabled,
        remarks: peerModal.remarks.trim(),
      }, { baseURL: '/' });
      setPeerModal(null);
      await load();
      flash('子账号已保存，将秒级热下发到 VPS');
    } catch (err) {
      setError(err?.message || '保存子账号失败');
    } finally {
      setBusy(false);
    }
  };

  const togglePeer = async peer => {
    setBusy(true);
    try {
      await post(`${API}/peers/toggle`, { id: peer.id, enabled: !peer.enabled }, { baseURL: '/' });
      await load();
      flash(!peer.enabled ? '已启用' : '已禁用（VPS 下次同步时踢出）');
    } catch (err) {
      setError(err?.message || '切换状态失败');
    } finally {
      setBusy(false);
    }
  };

  const renewPeer = async (peer, days) => {
    setBusy(true);
    try {
      await post(`${API}/peers/renew`, { id: peer.id, days }, { baseURL: '/' });
      await load();
      flash(`已为 ${peer.name} 续期 ${days} 天`);
    } catch (err) {
      setError(err?.message || '续期失败');
    } finally {
      setBusy(false);
    }
  };

  const rotatePeer = async peer => {
    if (!window.confirm(`重置「${peer.name}」的密码和安装链接后，旧配置将失效。继续？`)) return;
    setBusy(true);
    try {
      await post(`${API}/peers/rotate-credentials`, { id: peer.id }, { baseURL: '/' });
      await load();
      flash('已重置密码与安装链接');
    } catch (err) {
      setError(err?.message || '重置失败');
    } finally {
      setBusy(false);
    }
  };

  const deletePeer = async peer => {
    if (!window.confirm(`确定删除子账号「${peer.name}」吗？`)) return;
    setBusy(true);
    try {
      await post(`${API}/peers/delete`, { id: peer.id }, { baseURL: '/' });
      await load();
      flash('子账号已删除');
    } catch (err) {
      setError(err?.message || '删除失败');
    } finally {
      setBusy(false);
    }
  };

  const openExport = async peer => {
    try {
      const res = await get(`${API}/peers/${peer.id}/export`, { baseURL: '/' });
      setExportModal(res);
    } catch (err) {
      setError(err?.message || '导出配置失败');
    }
  };

  return h('div', { className: 'onenew-ymbk' },
    h('div', { className: 'onenew-ymbk-header' },
      h('div', null,
        h('h1', { className: 'onenew-ymbk-title' }, 'Yamabiko 隧道管理'),
        h('p', { className: 'onenew-ymbk-sub' }, '自用 Tsubasa / Yamabiko 多用户到期同步管理，独立于普通机场订阅。')
      ),
      h('div', { className: 'onenew-ymbk-actions' },
        h('a', {
          href: 'https://github.com/chinahch/onenew/releases/download/yamabiko-client-v1.0.7/YamabikoClient.exe',
          target: '_blank',
          rel: 'noopener noreferrer',
          className: 'onenew-ymbk-btn',
          style: { textDecoration: 'none' },
        }, '下载客户端'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setShowSettings(v => !v) }, '客户端直链设置'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: load, disabled: loading }, '刷新'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn primary', onClick: () => setServerModal(emptyServer()) }, '新建节点')
      )
    ),

    error && h('p', { className: 'onenew-ymbk-err', role: 'alert' }, error),
    notice && h('div', { className: 'onenew-ymbk-badge ok', style: { alignSelf: 'flex-start', padding: '5px 14px', width: 'fit-content' } }, notice),

    showSettings && h('div', { className: 'onenew-ymbk-card' },
      h('div', { className: 'onenew-ymbk-field' },
        h('label', null, 'Windows 客户端直链地址（可选，填你自己的镜像/网盘直链，国内用户可免梯子执行 PowerShell 一键安装）'),
        h('div', { style: { display: 'flex', gap: '8px', marginTop: '6px' } },
          h('input', {
            type: 'url',
            value: clientUrlDraft,
            onChange: e => setClientUrlDraft(e.target.value),
            placeholder: data?.settings?.default_client_download_url || 'https://github.com/.../yamabiko_windows_amd64.zip',
          }),
          h('button', { type: 'button', className: 'onenew-ymbk-btn primary', onClick: saveSettings, disabled: busy }, '保存')
        )
      )
    ),

    h('div', { className: 'onenew-ymbk-card' },
      loading && !(data.servers || []).length
        ? h('div', { className: 'onenew-ymbk-note' }, '加载中...')
        : !(data.servers || []).length
          ? h('div', { className: 'onenew-ymbk-note' }, '还没有服务器。点击右上角「新建节点」登记一台 VPS，再在下方「新建 SOCKS 节点」按通道单独安装。')
          : h('div', { className: 'onenew-ymbk-servers' },
              (data.servers || []).map(server => {
                const boundCount = allNodes.filter(n => n.server_id === server.id).length;
                return h('div', {
                  key: server.id,
                  className: `onenew-ymbk-server${server.id === selectedServerId ? ' is-active' : ''}`,
                  onClick: () => setSelectedServerId(server.id),
                },
                  h('div', { className: 'onenew-ymbk-server-top' },
                    h('span', { className: 'onenew-ymbk-server-name' },
                      h('span', { className: 'onenew-ymbk-badge muted', style: { marginRight: '6px', fontSize: '11px', fontFamily: 'monospace' } }, `#${server.id}`),
                      server.name),
                    (() => {
                      if (!server.enabled) return h('span', { className: 'onenew-ymbk-badge muted' }, '已停用');
                      if (server.ws_online) {
                        const ms = server.last_sync_ms;
                        const title = ms !== null && ms !== undefined && Number(ms) >= 0
                          ? `WS 长连接在线 · 最近热下发 ${ms}ms`
                          : 'WS 长连接实时在线';
                        return h('span', { className: 'onenew-ymbk-badge ok', title }, '实时在线');
                      }
                      const ts = Number(server.last_sync_at || 0);
                      if (!ts) return h('span', { className: 'onenew-ymbk-badge muted' }, '未对接');
                      const age = Math.floor(Date.now() / 1000) - ts;
                      return age <= 180
                        ? h('span', { className: 'onenew-ymbk-badge ok' }, '在线')
                        : h('span', { className: 'onenew-ymbk-badge warn' }, '离线');
                    })()
                  ),
                  h('div', { className: 'onenew-ymbk-meta' }, server.host),
                  h('div', { className: 'onenew-ymbk-note' }, (() => {
                    const ts = Number(server.last_sync_at || 0);
                    if (!ts) return `已绑定 ${boundCount} 个 SOCKS 节点 · 尚未收到心跳`;
                    const age = Math.max(0, Math.floor(Date.now() / 1000) - ts);
                    const ago = age < 60 ? `${age} 秒前` : age < 3600 ? `${Math.floor(age / 60)} 分钟前` : `${Math.floor(age / 3600)} 小时前`;
                    return `已绑定 ${boundCount} 个 SOCKS 节点 · 心跳 ${ago}`;
                  })()),
                  h('div', { className: 'onenew-ymbk-actions', onClick: e => e.stopPropagation() },
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => openServerInstall(server) }, '安装命令'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setServerModal({ ...server, tcp_listen_port: server.tcp_listen_port ?? '' }) }, '编辑'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => rotateServerToken(server) }, '轮换 Token'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => deleteServer(server) }, '删除')
                  )
                );
              })
            )
    ),

    h('div', { className: 'onenew-ymbk-card' },
      h('div', { className: 'onenew-ymbk-header', style: { marginBottom: '12px' } },
        h('div', null,
          h('strong', null, 'SOCKS 节点管理（仅 SOCKS · 绑定服务器）'),
          h('p', { className: 'onenew-ymbk-sub' }, '独立于正式节点管理；按权限组通过「用户管理 → 复制订阅URL → Yamabiko/KCP 订阅链接」下发。')
        ),
        h('button', {
          type: 'button',
          className: 'onenew-ymbk-btn primary',
          disabled: !(data.servers || []).length,
          onClick: () => setNodeModal(emptyNode(selectedServerId || data.servers?.[0]?.id || '', 'yamabiko', nextAvailablePort(allNodes), defaultRouteIds)),
        }, '新建 SOCKS 节点')
      ),
      !allNodes.length
        ? h('div', { className: 'onenew-ymbk-note' }, '还没有 SOCKS 节点。点击「新建 SOCKS 节点」创建并绑定已安装了 Yamabiko + kcp-over-tcp 的服务器。')
        : h('div', { className: 'onenew-ymbk-table-wrap' },
            h('table', { className: 'onenew-ymbk-table' },
              h('thead', null,
                h('tr', null,
                  h('th', { style: { width: '32px' }, title: '拖动调整顺序' }, ''),
                  h('th', { style: { width: '56px' } }, 'ID'),
                  h('th', null, '节点名称'),
                  h('th', null, '通道'),
                  h('th', null, '权限组'),
                  h('th', null, 'SOCKS 地址'),
                  h('th', null, '绑定服务器'),
                  h('th', null, '落地出口'),
                  h('th', null, '状态'),
                  h('th', null, '操作')
                )
              ),
              h('tbody', null,
                allNodes.map((n, idx) =>
                  h('tr', {
                    key: n.id,
                    draggable: !busy,
                    className: [
                      'onenew-ymbk-drag-row',
                      dragNodeIdx === idx ? 'is-dragging' : '',
                      dropNodeIdx === idx && dragNodeIdx !== null && dragNodeIdx !== idx
                        ? (dragNodeIdx < idx ? 'is-drop-after' : 'is-drop-before')
                        : '',
                    ].filter(Boolean).join(' '),
                    onDragStart: e => {
                      setDragNodeIdx(idx);
                      setDropNodeIdx(idx);
                      if (e.dataTransfer) {
                        e.dataTransfer.effectAllowed = 'move';
                        try { e.dataTransfer.setData('text/plain', String(n.id)); } catch {}
                      }
                    },
                    onDragOver: e => {
                      if (dragNodeIdx === null) return;
                      e.preventDefault();
                      if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
                      if (dropNodeIdx !== idx) setDropNodeIdx(idx);
                    },
                    onDrop: e => {
                      if (dragNodeIdx === null) return;
                      e.preventDefault();
                      const from = dragNodeIdx;
                      setDragNodeIdx(null);
                      setDropNodeIdx(null);
                      reorderNodes(from, idx);
                    },
                    onDragEnd: () => {
                      setDragNodeIdx(null);
                      setDropNodeIdx(null);
                    },
                  },
                    h('td', { className: 'onenew-ymbk-drag-handle', title: '按住拖动调整顺序', 'aria-label': '拖动排序' }, '⋮⋮'),
                    h('td', { className: 'onenew-ymbk-meta', style: { whiteSpace: 'nowrap' } }, `#${n.id}`),
                    h('td', { style: { fontWeight: 600 } },
                      n.name,
                      n.alias_of ? h('span', { className: 'onenew-ymbk-badge muted', style: { marginLeft: '6px', fontSize: '11px' } }, '复用') : null),
                    h('td', null, h('span', { className: `onenew-ymbk-badge ${n.channel === 'kcp' ? 'warn' : 'ok'}` }, n.channel === 'kcp' ? 'kcp-over-tcp' : 'Yamabiko')),
                    h('td', { className: 'onenew-ymbk-note' }, (n.group_ids || []).length ? n.group_ids.map(id => groupNameMap[id] || `#${id}`).join('、') : '未选择'),
                    h('td', { className: 'onenew-ymbk-meta' }, `${n.host}:${n.port}`),
                    h('td', { className: 'onenew-ymbk-note' }, serverNameMap[n.server_id] ? `#${n.server_id} · ${serverNameMap[n.server_id]}` : `#${n.server_id}`),
                    h('td', null,
                      n.alias_of
                        ? h('span', { className: `onenew-ymbk-badge ${n.alias_target_enabled ? 'ok' : 'err'}` }, `→ ${n.alias_target_name || `#${n.alias_of}`}${n.alias_target_enabled ? '' : '（原停用）'}`)
                        : (n.landing_enabled && n.landing_id
                          ? h('span', { className: 'onenew-ymbk-badge warn' }, (allLandings.find(l => l.id === n.landing_id)?.name) || `#${n.landing_id}`)
                          : h('span', { className: 'onenew-ymbk-badge muted' }, '直连')),
                      (!n.alias_of && Array.isArray(n.landing_rules) && n.landing_rules.length > 0)
                        ? h('span', { className: 'onenew-ymbk-badge ok', style: { marginLeft: '4px' } }, `+${n.landing_rules.length}分流`)
                        : null,
                      (!n.alias_of && Array.isArray(n.route_ids) && n.route_ids.length > 0)
                        ? h('span', {
                            className: 'onenew-ymbk-badge muted',
                            style: { marginLeft: '4px' },
                            title: `路由组：${n.route_ids.map(id => routeNameMap[id] || `#${id}`).join('、')}`,
                          }, `${n.route_ids.length}路由组`)
                        : null,
                      (() => {
                        if (n.alias_of) return null;
                        const g = n.landing_health?.groups?.global;
                        if (!g) return null;
                        const age = Math.floor(Date.now() / 1000) - Number(n.landing_health?.updated_at || 0);
                        if (age > 180) return h('span', { className: 'onenew-ymbk-badge muted', style: { marginLeft: '4px' } }, '探测离线');
                        if (g.active === 'backup') return h('span', { className: 'onenew-ymbk-badge warn', style: { marginLeft: '4px' } }, '备用');
                        if (g.active === 'direct') return h('span', { className: 'onenew-ymbk-badge warn', style: { marginLeft: '4px' }, title: g.fail_streak ? `主落地连续失败 ${g.fail_streak} 次，当前兜底直连` : '主落地故障，当前兜底直连' }, `兜底直连${g.fail_streak ? ` · ${g.fail_streak}` : ''}`);
                        if (g.primary_ok) return h('span', { className: 'onenew-ymbk-badge ok', style: { marginLeft: '4px' } }, g.primary_ms ? `${g.primary_ms}ms` : '主正常');
                        return h('span', { className: 'onenew-ymbk-badge err', style: { marginLeft: '4px' } }, `主故障${g.fail_streak ? ` ${g.fail_streak}/2` : ''}`);
                      })()),
                    h('td', null, (() => {
                      if (!n.enabled) return h('span', { className: 'onenew-ymbk-badge muted' }, '停用');
                      if (n.alias_of) return n.alias_target_enabled ? h('span', { className: 'onenew-ymbk-badge ok' }, '启用 · 复用中') : h('span', { className: 'onenew-ymbk-badge err' }, '原节点已停用');
                      if (n.server_ws_online && Number(n.server_wanted_rev || 0) > 0) {
                        const wanted = Number(n.server_wanted_rev || 0);
                        const applied = Number(n.server_applied_rev || 0);
                        const ms = n.server_last_sync_ms;
                        const title = ms !== null && ms !== undefined && Number(ms) >= 0
                          ? `最近热下发 ${ms}ms`
                          : 'WS 实时热下发通道已连接';
                        if (applied < wanted) return h('span', { className: 'onenew-ymbk-badge warn', title }, '热下发中…');
                        if (n.server_last_sync_ok === false) return h('span', { className: 'onenew-ymbk-badge err', title }, '同步失败');
                        return h('span', { className: 'onenew-ymbk-badge ok', title }, '启用 · 已同步');
                      }
                      const last = Number(n.server_last_sync_at || 0);
                      const upd = Number(n.updated_ts || 0);
                      if (!last) return h('span', { className: 'onenew-ymbk-badge muted' }, '启用 · 未同步');
                      const age = Math.floor(Date.now() / 1000) - last;
                      if (age > 180) return h('span', { className: 'onenew-ymbk-badge warn' }, '启用 · 离线');
                      if (upd > 0 && last < upd) return h('span', { className: 'onenew-ymbk-badge warn' }, '等待同步…');
                      return h('span', { className: 'onenew-ymbk-badge ok' }, '启用 · 已同步');
                    })(),
                    (() => {
                      if (n.alias_of || n.channel === 'kcp') return null;
                      const limit = Number(n.peer_limit || 250);
                      const cfg = Number(n.configured_peer_count || 0);
                      const hasOnline = n.online_peer_count !== null && n.online_peer_count !== undefined;
                      const online = hasOnline ? Number(n.online_peer_count) : null;
                      const text = hasOnline ? `在线 ${online} · ${cfg}/${limit}` : `用户 ${cfg}/${limit}`;
                      const warnAt = Math.floor(limit * 0.8);
                      const errAt = Math.floor(limit * 0.92);
                      const cls = cfg >= errAt ? 'err' : (cfg >= warnAt ? 'warn' : (hasOnline && online > 0 ? 'ok' : 'muted'));
                      const title = cfg >= errAt ? `接近或达到 ${limit} 单进程上限，建议拆节点` : '当前活跃用户容量与实时在线人数';
                      return h('span', { className: `onenew-ymbk-badge ${cls}`, style: { marginLeft: '4px' }, title }, text);
                    })()),
                    h('td', null,
                      h('div', { className: 'onenew-ymbk-actions' },
                        !n.alias_of && h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setNodeLinkModal(n) }, '链接'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setNodeModal({ ...emptyNode(n.server_id, n.channel), ...n, id: undefined, name: `${n.name}-副本`, alias_of: n.alias_of || n.id, alias_target_name: n.alias_target_name || n.name, enabled: true, group_ids: [...(n.group_ids || [])], kcp_bandwidth_mbps: n.kcp_bandwidth_mbps ? String(n.kcp_bandwidth_mbps) : '' }) }, '复制'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => toggleNode(n) }, n.enabled ? '停用' : '启用'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setNodeModal({ ...emptyNode(n.server_id, n.channel), ...n, kcp_bandwidth_mbps: n.kcp_bandwidth_mbps ? String(n.kcp_bandwidth_mbps) : '' }) }, '编辑'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => deleteNode(n) }, '删除')
                      )
                    )
                  )
                )
              )
            )
          )
    ),

    serverModal && h('div', backdropClose(() => setServerModal(null)),
      h('form', { className: 'onenew-ymbk-modal', onSubmit: submitServer, onClick: e => e.stopPropagation() },
        h('h3', null, serverModal.id ? '编辑 Yamabiko 节点' : '新建 Yamabiko 节点'),
        h('div', { className: 'onenew-ymbk-grid' },
          h('label', { className: 'onenew-ymbk-field' }, '节点名称（仅用于标识）',
            h('input', { required: true, value: serverModal.name, onChange: e => setServerModal({ ...serverModal, name: e.target.value }), placeholder: 'VPS1' })),
          h('label', { className: 'onenew-ymbk-field' }, '入口地址（IPv4 / IPv6 / 域名）',
            h('input', { required: true, value: serverModal.host, onChange: e => setServerModal({ ...serverModal, host: e.target.value }), placeholder: '2401:2660:2:e3::a' })),
          h('label', { className: 'onenew-ymbk-field' }, '虚拟网卡地址 (-tun-addr)',
            h('input', { value: serverModal.tun_addr, onChange: e => setServerModal({ ...serverModal, tun_addr: e.target.value }) }))
        ),
        h('div', { className: 'onenew-ymbk-note' }, '提示：Yamabiko 与 kcp-over-tcp 的端口、SNI、带宽及独立落地出口均已在「新建 / 编辑 SOCKS 节点」按节点单独配置，同一台服务器可创建多个不同端口与落地（如 1083 直连 / 1084 落地）。'),
        h('label', { className: 'onenew-ymbk-field' }, '备注',
          h('textarea', { rows: 2, value: serverModal.remarks || '', onChange: e => setServerModal({ ...serverModal, remarks: e.target.value }) })),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setServerModal(null) }, '取消'),
          h('button', { type: 'submit', className: 'onenew-ymbk-btn primary', disabled: busy }, '保存节点')
        )
      )
    ),

    nodeModal && h('div', backdropClose(() => setNodeModal(null)),
      h('form', { className: 'onenew-ymbk-modal', onSubmit: submitNode, onClick: e => e.stopPropagation() },
        h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px' } },
          h('h3', null, nodeModal.alias_of ? (nodeModal.id ? '编辑别名节点' : '复制为别名节点') : (nodeModal.id ? '编辑 SOCKS 节点' : '新建 SOCKS 节点')),
          h('span', { className: `onenew-ymbk-badge ${nodeModal.alias_of ? 'warn' : 'ok'}` }, nodeModal.alias_of ? '复用原节点' : 'SOCKS')
        ),
        nodeModal.alias_of
          ? h('div', { className: 'onenew-ymbk-note', style: { marginBottom: '10px', padding: '8px 10px', background: 'rgba(59,130,246,0.08)', borderRadius: '6px' } },
              `复用原节点「${nodeModal.alias_target_name || `#${nodeModal.alias_of}`}」：不会在服务器上新建进程或占用新端口，彻底避免冲突。只需改名称 / 权限组即可。`)
          : null,
        nodeModal.alias_of
          ? h('div', { className: 'onenew-ymbk-grid' },
              h('label', { className: 'onenew-ymbk-field' }, '节点名称',
                h('input', { required: true, autoFocus: true, value: nodeModal.name, onChange: e => setNodeModal({ ...nodeModal, name: e.target.value }), placeholder: '如：ATT住宅可订制（独享）' })),
              h('label', { className: 'onenew-ymbk-field' }, '排序',
                h('input', { type: 'number', value: nodeModal.sort ?? 0, onChange: e => setNodeModal({ ...nodeModal, sort: e.target.value }) })),
              h('label', { className: 'onenew-ymbk-field', style: { flexDirection: 'row', alignItems: 'center', gap: '8px' } },
                h('input', { type: 'checkbox', style: { width: 'auto' }, checked: !!nodeModal.enabled, onChange: e => setNodeModal({ ...nodeModal, enabled: e.target.checked }) }),
                '启用'))
          : h('div', { className: 'onenew-ymbk-grid' },
          h('label', { className: 'onenew-ymbk-field' }, '节点名称',
            h('input', { required: true, value: nodeModal.name, onChange: e => setNodeModal({ ...nodeModal, name: e.target.value }), placeholder: '家人云' })),
          h('label', { className: 'onenew-ymbk-field' }, '通道类型',
            h('select', { value: 'yamabiko', disabled: true },
              h('option', { value: 'yamabiko' }, 'Yamabiko / Tsubasa (UDP / FakeTCP · IPv4/IPv6)'))),
          h('label', { className: 'onenew-ymbk-field' }, '节点地址',
            h('input', { required: true, value: nodeModal.host, onChange: e => setNodeModal({ ...nodeModal, host: e.target.value }), placeholder: '127.0.0.1' })),
          h('label', { className: 'onenew-ymbk-field' }, '本地 SOCKS 端口',
            h('input', { required: true, type: 'number', min: 1, max: 65535, value: nodeModal.port, onChange: e => setNodeModal({ ...nodeModal, port: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '绑定服务器',
            h('select', { required: true, value: nodeModal.server_id, onChange: e => setNodeModal({ ...nodeModal, server_id: Number(e.target.value) }) },
              (data.servers || []).map(s => h('option', { key: s.id, value: s.id }, `#${s.id} · ${s.name} (${s.host})`)))),
          h('label', { className: 'onenew-ymbk-field' }, '排序',
            h('input', { type: 'number', value: nodeModal.sort ?? 0, onChange: e => setNodeModal({ ...nodeModal, sort: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '独立落地出口',
            h('select', {
              value: nodeModal.landing_enabled && nodeModal.landing_id ? String(nodeModal.landing_id) : '',
              onChange: e => {
                const v = e.target.value;
                const clearBak = !v || Number(v) === Number(nodeModal.landing_backup_id || 0);
                setNodeModal({ ...nodeModal, landing_enabled: !!v, landing_id: v ? Number(v) : null, landing_backup_id: clearBak ? '' : nodeModal.landing_backup_id });
              },
            },
              h('option', { value: '' }, '直连（不启用落地）'),
              allLandings.map(l => h('option', { key: l.id, value: String(l.id) }, `${l.name} (${l.protocol})`)))),
          h('label', { className: 'onenew-ymbk-field' }, '全局备用落地（主故障自动切换，恢复切回）',
            h('select', {
              disabled: !(nodeModal.landing_enabled && nodeModal.landing_id),
              value: nodeModal.landing_backup_id ? String(nodeModal.landing_backup_id) : '',
              onChange: e => setNodeModal({ ...nodeModal, landing_backup_id: e.target.value ? Number(e.target.value) : '' }),
            },
              h('option', { value: '' }, '不设置备用（主故障自动切直连）'),
              allLandings.filter(l => l.id !== Number(nodeModal.landing_id || 0)).map(l => h('option', { key: l.id, value: String(l.id) }, `${l.name} (${l.protocol})`)))),
          h('label', { className: 'onenew-ymbk-field' }, '出口 IP 优先',
            h('select', { value: nodeModal.ip_prefer || '', onChange: e => setNodeModal({ ...nodeModal, ip_prefer: e.target.value }) },
              h('option', { value: '' }, '默认（落地自动解析 / 直连跟随系统）'),
              h('option', { value: 'v4' }, '纯 IPv4 出口（兼容 IPv6/域名入口）'),
              h('option', { value: 'v6' }, '纯 IPv6 出口（兼容 IPv4/域名入口）')))
        ),
        !nodeModal.alias_of && (() => {
          const rules = Array.isArray(nodeModal.landing_rules) ? nodeModal.landing_rules : [];
          const setRules = next => setNodeModal({ ...nodeModal, landing_rules: next });
          const splitDomains = txt => [...new Set(String(txt || '').split(/[\s,，]+/).map(x => x.trim().toLowerCase()).filter(Boolean))];
          const healthGroups = nodeModal.landing_health?.groups || {};
          const renderHealthTag = (g, hasBak) => {
            if (!g) return null;
            const label = g.active === 'backup' ? '当前：备用（主故障，恢复自动切回）'
              : g.active === 'direct' ? '当前：直连（主故障兜底，恢复自动切回）'
              : hasBak ? '当前：主（备用待命，主备全挂断连）' : '当前：主（故障自动切直连）';
            const cls = g.active === 'primary' ? (g.primary_ok === false ? 'err' : 'ok') : 'warn';
            return h('span', { className: `onenew-ymbk-badge ${cls}`, style: { fontSize: '11px' } }, `${label}${g.primary_ms ? ` · ${g.primary_ms}ms` : ''}${g.fail_streak > 0 && g.active === 'primary' ? ` · 失败 ${g.fail_streak}/2` : ''}${g.ok_streak > 0 && g.active !== 'primary' ? ` · 恢复 ${g.ok_streak}/2` : ''}`);
          };
          return h('div', { className: 'onenew-ymbk-rules-section' },
            healthGroups.global ? h('div', { style: { display: 'flex', alignItems: 'center', gap: '6px', flexWrap: 'wrap' } }, h('span', { className: 'onenew-ymbk-note' }, '全局落地状态：'), renderHealthTag(healthGroups.global, !!nodeModal.landing_backup_id)) : null,
            h('div', { className: 'onenew-ymbk-rules-head' },
              h('div', null,
                h('div', { className: 'onenew-ymbk-rules-title' }, '落地域名分流'),
                h('div', { className: 'onenew-ymbk-rules-sub' }, '优先于独立全局落地；未命中规则的流量走全局落地（未设全局则直连）')),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setRules([...rules, { landing_id: '', backup_landing_id: '', domains: [...(catalog['7'] || [])] }]) }, '+ 添加分流规则')),
            ...rules.map((rule, rIdx) => {
              const rDomains = Array.isArray(rule.domains) ? rule.domains : splitDomains(rule.domains);
              const patchRule = patch => setRules(rules.map((it, idx) => idx === rIdx ? { ...it, ...patch } : it));
              const rBak = rule.backup_landing_id ? String(rule.backup_landing_id) : '';
              return h('div', { key: rIdx, className: 'onenew-ymbk-rule-card' },
                h('div', { className: 'onenew-ymbk-rule-top' },
                  h('div', { className: 'onenew-ymbk-rule-title' },
                    h('span', null, `规则 #${rIdx + 1}`),
                    h('span', { className: 'onenew-ymbk-badge muted' }, `${rDomains.length} 域名`),
                    healthGroups[`rule_${rIdx}`] ? renderHealthTag(healthGroups[`rule_${rIdx}`], !!rBak) : null),
                  h('div', { className: 'onenew-ymbk-actions', style: { gap: '4px' } },
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: rIdx === 0, onClick: () => { const next = [...rules]; [next[rIdx - 1], next[rIdx]] = [next[rIdx], next[rIdx - 1]]; setRules(next); } }, '上移'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: rIdx === rules.length - 1, onClick: () => { const next = [...rules]; [next[rIdx + 1], next[rIdx]] = [next[rIdx], next[rIdx + 1]]; setRules(next); } }, '下移'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => setRules(rules.filter((_, idx) => idx !== rIdx)) }, '移除'))),
                h('div', { className: 'onenew-ymbk-grid' },
                  h('label', { className: 'onenew-ymbk-field' }, '主落地',
                    h('select', { value: rule.landing_id ? String(rule.landing_id) : '', onChange: e => { const v = e.target.value ? Number(e.target.value) : ''; patchRule({ landing_id: v, ...(Number(v) === Number(rule.backup_landing_id || 0) ? { backup_landing_id: '' } : {}) }); } },
                      h('option', { value: '' }, '请选择分流落地'),
                      allLandings.map(l => h('option', { key: l.id, value: String(l.id) }, `${l.name} (${l.protocol})`)))),
                  h('label', { className: 'onenew-ymbk-field' }, '备用落地（无备则故障切直连）',
                    h('select', { value: rBak, onChange: e => patchRule({ backup_landing_id: e.target.value ? Number(e.target.value) : '' }) },
                      h('option', { value: '' }, '不设置备用（故障切直连）'),
                      allLandings.filter(l => l.id !== Number(rule.landing_id || 0)).map(l => h('option', { key: l.id, value: String(l.id) }, `${l.name} (${l.protocol})`))))),
                h('div', { className: 'onenew-ymbk-chips' },
                  ...['7', 'a', '1', '4', '5', '6', '8', '9', '12'].filter(k => catalog[k] && serviceLabels[k]).map(k => {
                    const checked = catalog[k].every(d => rDomains.includes(d));
                    return h('label', { key: k, className: `onenew-ymbk-chip${checked ? ' is-on' : ''}` },
                      h('input', { type: 'checkbox', checked, onChange: e => patchRule({ domains: toggleLandingService(rDomains, k, e.target.checked) }) }),
                      serviceLabels[k]);
                  })),
                h('label', { className: 'onenew-ymbk-field' }, '域名后缀（每行一个）',
                  h('textarea', { rows: 3, value: rDomains.join('\n'), onChange: e => patchRule({ domains: splitDomains(e.target.value) }), placeholder: 'facebook.com\ninstagram.com\nmeta.com' })));
            }));
        })(),
        !nodeModal.alias_of && (nodeModal.channel === 'kcp'
          ? (() => {
              const srv = (data.servers || []).find(s => Number(s.id) === Number(nodeModal.server_id));
              const effHost = (nodeModal.kcp_ipv4 || srv?.host || '').trim();
              const isV6 = effHost.includes(':') && !effHost.includes('.');
              const kcpUnlimited = nodeModal.kcp_bandwidth_mbps === '' || nodeModal.kcp_bandwidth_mbps === null || nodeModal.kcp_bandwidth_mbps === undefined || Number(nodeModal.kcp_bandwidth_mbps) <= 0;
              const disStyle = off => off ? { opacity: 0.5, cursor: 'not-allowed' } : undefined;
              return h('div', { style: { borderTop: '1px solid var(--border, #e5e7eb)', paddingTop: '10px', marginTop: '6px' } },
                h('div', { style: { fontSize: '13px', fontWeight: 600, marginBottom: '8px' } }, `kcp-over-tcp 专属设置（服务端 :${nodeModal.kcp_public_port || nodeModal.port || 1083} / 本地 SOCKS :${nodeModal.port || 1083} · 当前模式: ${kcpUnlimited ? 'fast3 不限速' : 'brutal 定速'}）`),
                h('div', { className: 'onenew-ymbk-grid' },
                  h('label', { className: 'onenew-ymbk-field' }, '服务端监听端口（公网 / NAT 端口）',
                    h('input', { type: 'number', min: 1, max: 65535, value: nodeModal.kcp_public_port ?? '', onChange: e => setNodeModal({ ...nodeModal, kcp_public_port: e.target.value }), placeholder: `留空同本地 SOCKS (${nodeModal.port || 1083})` })),
                  h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 伪装 SNI',
                    h('input', { value: nodeModal.kcp_sni || '', onChange: e => setNodeModal({ ...nodeModal, kcp_sni: e.target.value }), placeholder: 'www.microsoft.com' })),
                  h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 带宽上限 (Mbps)',
                    h('input', { type: 'number', min: 1, max: 10000, value: nodeModal.kcp_bandwidth_mbps ?? '', onChange: e => setNodeModal({ ...nodeModal, kcp_bandwidth_mbps: e.target.value }), placeholder: '留空 = fast3 不限速（填数字走 brutal）' })),
                  h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 监听/连接地址（可选）',
                    h('input', { value: nodeModal.kcp_ipv4 || '', onChange: e => setNodeModal({ ...nodeModal, kcp_ipv4: e.target.value }), placeholder: '留空跟随入口地址（支持 IPv4/IPv6/域名）' })),
                  h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP auto_fec',
                    h('select', { value: nodeModal.kcp_auto_fec ? '1' : '0', onChange: e => setNodeModal({ ...nodeModal, kcp_auto_fec: e.target.value === '1' }) },
                      h('option', { value: '0' }, '关闭（固定 10/3 纠错更稳）'),
                      h('option', { value: '1' }, '开启（自适应纠错）'))),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(kcpUnlimited) }, kcpUnlimited ? 'KCP-TCP auto_tune（仅 brutal 生效）' : 'KCP-TCP auto_tune（自动调速）',
                    h('select', { disabled: kcpUnlimited, value: nodeModal.kcp_auto_tune ? '1' : '0', onChange: e => setNodeModal({ ...nodeModal, kcp_auto_tune: e.target.value === '1' }) },
                      h('option', { value: '0' }, '关闭（严格按带宽上限发包）'),
                      h('option', { value: '1' }, '开启（自动探测并可能突破上限）'))),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(kcpUnlimited) }, kcpUnlimited ? 'brutal_max_loss（仅 brutal 生效）' : 'brutal_max_loss（0.05–0.90）',
                    h('input', { disabled: kcpUnlimited, type: 'number', step: '0.05', min: '0.05', max: '0.90', value: nodeModal.kcp_brutal_max_loss ?? 0.25, onChange: e => setNodeModal({ ...nodeModal, kcp_brutal_max_loss: e.target.value }) }))
                )
              );
            })()
          : (() => {
              const tr = nodeModal.ymbk_transport || 'udp';
              const isFakeTcp = tr === 'faketcp';
              const isFakeTcpAuto = tr === 'faketcp-auto';
              const noMultiPath = isFakeTcp || isFakeTcpAuto;
              const isQuicLook = (nodeModal.look_mode || 'quic') === 'quic';
              const streamsOn = !!nodeModal.streams_tcp;
              const tcpDisabled = isFakeTcp || !streamsOn;
              const tcpLabel = isFakeTcp ? 'TCP 回退端口（FakeTCP 不兼容）' : (!streamsOn ? 'TCP 回退端口（需开启 streams）' : 'TCP 回退端口（留空关闭）');
              const disStyle = off => off ? { opacity: 0.5, cursor: 'not-allowed' } : undefined;
              return h('div', { style: { borderTop: '1px solid var(--border, #e5e7eb)', paddingTop: '10px', marginTop: '6px' } },
                h('div', { style: { fontSize: '13px', fontWeight: 600, marginBottom: '8px' } }, 'Yamabiko 专属设置'),
                h('div', { className: 'onenew-ymbk-field', style: { marginBottom: '8px' } },
                  h('span', { className: 'onenew-ymbk-rules-sub', style: { marginTop: 0 } }, '线路质量预设（一键填充路径 / FEC / 尾包纠错 / 避让窗口 / 跳端口周期）'),
                  h('div', { className: 'onenew-ymbk-chips' },
                    [
                      { key: 'premium', label: '⚡ 优质专线 / CN2（省流量低延迟）', cfg: { paths: noMultiPath ? 1 : 2, ymbk_fec_target: 0.01, ymbk_tail_repair: false, ymbk_window: '', hop_interval: '5m' } },
                      { key: 'balanced', label: '⚖️ 均衡默认（推荐）', cfg: { paths: noMultiPath ? 1 : 4, ymbk_fec_target: 0.001, ymbk_tail_repair: true, ymbk_window: '', hop_interval: '3m' } },
                      { key: 'lossy', label: '🛡️ 晚高峰高丢包（强抗丢包）', cfg: { paths: noMultiPath ? 1 : 6, ymbk_fec_target: 0.0005, ymbk_tail_repair: true, ymbk_window: 'auto', hop_interval: '2m' } },
                    ].map(preset => {
                      const rawFec = nodeModal.ymbk_fec_target;
                      const effectiveFec = (rawFec === '' || rawFec === null || rawFec === undefined) ? 0.001 : Number(rawFec);
                      const effectivePaths = noMultiPath ? 1 : Number(nodeModal.paths ?? 4);
                      const effectiveTail = nodeModal.ymbk_tail_repair === null || nodeModal.ymbk_tail_repair === undefined ? true : !!nodeModal.ymbk_tail_repair;
                      const active = effectivePaths === preset.cfg.paths
                        && Math.abs(effectiveFec - preset.cfg.ymbk_fec_target) < 1e-6
                        && effectiveTail === preset.cfg.ymbk_tail_repair
                        && String(nodeModal.ymbk_window || '') === preset.cfg.ymbk_window
                        && String(nodeModal.hop_interval || '3m') === preset.cfg.hop_interval;
                      return h('button', {
                        key: preset.key,
                        type: 'button',
                        className: `onenew-ymbk-chip${active ? ' is-on' : ''}`,
                        onClick: () => setNodeModal({ ...nodeModal, ...preset.cfg }),
                      }, preset.label);
                    })
                  )
                ),
                h('div', { className: 'onenew-ymbk-grid' },
                  h('label', { className: 'onenew-ymbk-field' }, 'UDP 起始端口',
                    h('input', { type: 'number', min: 1, max: 65535, value: nodeModal.udp_port_start ?? '', onChange: e => setNodeModal({ ...nodeModal, udp_port_start: e.target.value }), placeholder: '留空随机分配 10 个端口' })),
                  h('label', { className: 'onenew-ymbk-field' }, 'UDP 结束端口',
                    h('input', { type: 'number', min: 1, max: 65535, value: nodeModal.udp_port_end ?? '', onChange: e => setNodeModal({ ...nodeModal, udp_port_end: e.target.value }), placeholder: '留空自动 +9' })),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(tcpDisabled) }, tcpLabel,
                    h('input', { disabled: tcpDisabled, type: 'number', min: 1, max: 65535, value: nodeModal.tcp_listen_port ?? '', onChange: e => setNodeModal({ ...nodeModal, tcp_listen_port: e.target.value }) })),
                  h('label', { className: 'onenew-ymbk-field' }, (isFakeTcp && isQuicLook) ? '伪装模式（FakeTCP 自动用 TLS）' : '伪装模式',
                    h('select', { value: nodeModal.look_mode || 'quic', onChange: e => setNodeModal({ ...nodeModal, look_mode: e.target.value }) },
                      h('option', { value: 'quic' }, isFakeTcp ? 'TLS 伪装 (-look tls)' : 'QUIC 伪装 (-look quic)'),
                      h('option', { value: 'obfs' }, '随机混淆 (-obfs)'),
                      h('option', { value: 'none' }, '关闭'))),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(!isQuicLook) }, !isQuicLook ? '伪装回源站点（仅 QUIC/TLS 生效）' : '伪装回源站点 (-look-site)',
                    h('input', { disabled: !isQuicLook, value: nodeModal.look_site || '', onChange: e => setNodeModal({ ...nodeModal, look_site: e.target.value }), placeholder: DEFAULT_LOOK_SITE })),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(!isQuicLook) }, !isQuicLook ? '客户端 SNI（仅 QUIC/TLS 生效）' : '客户端 SNI (look-name)',
                    h('input', { disabled: !isQuicLook, value: nodeModal.look_name || '', onChange: e => setNodeModal({ ...nodeModal, look_name: e.target.value }), placeholder: DEFAULT_LOOK_NAME })),
                  isQuicLook && h('div', { className: 'onenew-ymbk-field', style: { gridColumn: '1 / -1' } },
                    h('span', { className: 'onenew-ymbk-rules-sub', style: { marginTop: 0 } },
                      selfStealSites.length
                        ? '本机 Self-Steal 伪装站（推荐，直接回落 127.0.0.1，零 ProxyIP 风险，H2/H3 同证书）与非共享 CDN 预设'
                        : '回落站预设（非 CF/Fastly/CloudFront；建议在「服务器管理 → 伪装站」部署本机 Self-Steal 后一键绑定 127.0.0.1）'),
                    h('div', { className: 'onenew-ymbk-chips' },
                      selfStealSites.map(s => {
                        const targetSite = `127.0.0.1:${Number(s.port || 8443)}`;
                        const active = (nodeModal.look_site || '').trim() === targetSite && (nodeModal.look_name || '').trim() === s.domain;
                        return h('button', {
                          key: `ss-${s.machine_id}-${s.domain}-${s.port}`,
                          type: 'button',
                          className: `onenew-ymbk-chip${active ? ' is-on' : ''}`,
                          onClick: () => setNodeModal({ ...nodeModal, look_mode: 'quic', look_site: targetSite, look_name: s.domain }),
                        }, `⚡ ${s.name ? `${s.name} · ` : ''}${s.domain} (${targetSite})`);
                      }),
                      LOOK_SITE_PRESETS.map(host => {
                        const targetSite = `${host}:443`;
                        const active = (nodeModal.look_site || '').trim() === targetSite && (nodeModal.look_name || '').trim() === host;
                        return h('button', {
                          key: host,
                          type: 'button',
                          className: `onenew-ymbk-chip${active ? ' is-on' : ''}`,
                          onClick: () => setNodeModal({ ...nodeModal, look_site: targetSite, look_name: host }),
                        }, host);
                      })
                    )),
                  h('label', { className: 'onenew-ymbk-field' }, '主动跳端口周期 (hop)',
                    h('input', { value: nodeModal.hop_interval || '', onChange: e => setNodeModal({ ...nodeModal, hop_interval: e.target.value }), placeholder: '3m' })),
                  h('label', { className: 'onenew-ymbk-field', style: disStyle(noMultiPath) }, noMultiPath ? '多路径数（FakeTCP 固定单路径）' : '多路径数 (paths)',
                    h('input', { disabled: noMultiPath, type: 'number', min: 1, max: 8, value: noMultiPath ? 1 : (nodeModal.paths ?? 4), onChange: e => setNodeModal({ ...nodeModal, paths: e.target.value }) })),
                  h('label', { className: 'onenew-ymbk-field' }, 'TCP 可靠流 (-streams)',
                    h('select', { value: nodeModal.streams_tcp ? '1' : '0', onChange: e => setNodeModal({ ...nodeModal, streams_tcp: e.target.value === '1' }) },
                      h('option', { value: '0' }, '关闭（传统隧道模式）'),
                      h('option', { value: '1' }, '开启（streams=tcp）'))),
                  h('label', { className: 'onenew-ymbk-field' }, '传输协议 (transport)',
                    h('select', { value: tr, onChange: e => setNodeModal({ ...nodeModal, ymbk_transport: e.target.value }) },
                      h('option', { value: 'udp' }, 'UDP（默认，支持 IPv4/IPv6/多路径）'),
                      h('option', { value: 'faketcp' }, 'FakeTCP（仅 IPv4，需管理员/WinDivert）'),
                      h('option', { value: 'faketcp-auto' }, 'FakeTCP-Auto（UDP 不通自动切换）'),
                      h('option', { value: 'auto' }, 'Auto（自动选择）'))),
                  h('label', { className: 'onenew-ymbk-field' }, '最大速率 (-max-rate)',
                    h('input', { value: nodeModal.ymbk_max_rate || '', onChange: e => setNodeModal({ ...nodeModal, ymbk_max_rate: e.target.value }), placeholder: '留空不限，如 50M / 100M' })),
                  h('label', { className: 'onenew-ymbk-field' }, '包长避让窗口 (-window)',
                    h('input', { value: nodeModal.ymbk_window || '', onChange: e => setNodeModal({ ...nodeModal, ymbk_window: e.target.value }), placeholder: '留空默认，可填 auto / none' })),
                  h('label', { className: 'onenew-ymbk-field' }, 'FEC 目标残余丢包率 (-fec-target)',
                    h('input', { type: 'number', step: 'any', min: '0.0001', max: '0.5', value: nodeModal.ymbk_fec_target ?? '', onChange: e => setNodeModal({ ...nodeModal, ymbk_fec_target: e.target.value }), placeholder: '默认 0.001' })),
                  h('label', { className: 'onenew-ymbk-field' }, '尾包主动纠错 (-tail-repair)',
                    h('select', { value: nodeModal.ymbk_tail_repair === false ? '0' : '1', onChange: e => setNodeModal({ ...nodeModal, ymbk_tail_repair: e.target.value === '1' }) },
                      h('option', { value: '1' }, '开启（默认，降高丢包尾延迟）'),
                      h('option', { value: '0' }, '关闭（-tail-repair=false，省冗余流量）')))
                )
              );
            })()),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '权限组'),
          !allGroups.length
            ? h('span', { className: 'onenew-ymbk-note' }, '暂无权限组')
            : h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '10px', marginTop: '4px' } },
                allGroups.map(g => {
                  const checked = (nodeModal.group_ids || []).includes(g.id);
                  return h('label', { key: g.id, style: { display: 'inline-flex', alignItems: 'center', gap: '6px', cursor: 'pointer', fontSize: '13px' } },
                    h('input', {
                      type: 'checkbox',
                      style: { width: 'auto' },
                      checked,
                      onChange: e => {
                        const prev = nodeModal.group_ids || [];
                        const next = e.target.checked
                          ? [...new Set([...prev, g.id])]
                          : prev.filter(id => id !== g.id);
                        setNodeModal({ ...nodeModal, group_ids: next });
                      },
                    }),
                    g.name
                  );
                })
              )
        ),
        !nodeModal.alias_of && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '路由组（屏蔽/分流）'),
          !allRoutes.length
            ? h('span', { className: 'onenew-ymbk-note' }, '暂无路由组（可在「路由管理」中添加）')
            : h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '10px', marginTop: '4px' } },
                allRoutes.map(r => {
                  const checked = (nodeModal.route_ids || []).includes(r.id);
                  return h('label', { key: r.id, style: { display: 'inline-flex', alignItems: 'center', gap: '6px', cursor: 'pointer', fontSize: '13px' } },
                    h('input', {
                      type: 'checkbox',
                      style: { width: 'auto' },
                      checked,
                      onChange: e => {
                        const prev = Array.isArray(nodeModal.route_ids) ? nodeModal.route_ids : [];
                        const next = e.target.checked
                          ? [...new Set([...prev, r.id])]
                          : prev.filter(id => id !== r.id);
                        setNodeModal({ ...nodeModal, route_ids: next });
                      },
                    }),
                    r.remarks
                  );
                })
              ),
          h('div', { className: 'onenew-ymbk-note', style: { marginTop: '4px' } }, '默认勾选新闻、敏感、BT；拦截规则优先于落地出口生效。')
        ),
        h('label', { className: 'onenew-ymbk-field' }, '备注',
          h('textarea', { rows: 2, value: nodeModal.remarks || '', onChange: e => setNodeModal({ ...nodeModal, remarks: e.target.value }) })),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setNodeModal(null) }, '取消'),
          h('button', { type: 'submit', className: 'onenew-ymbk-btn primary', disabled: busy }, '提交')
        )
      )
    ),

    nodeCmdModal && h('div', backdropClose(() => setNodeCmdModal(null)),
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `安装命令 · ${nodeCmdModal.name} (${nodeCmdModal.channel === 'kcp' ? 'kcp-over-tcp' : 'Yamabiko'} :${nodeCmdModal.port})`),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, `1. VPS 服务端安装/启动命令（${nodeCmdModal.server_name} · 端口 ${nodeCmdModal.port}）`),
          h('pre', { className: 'onenew-ymbk-code' }, nodeCmdModal.vps_command || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(nodeCmdModal.vps_command || '', 'VPS 安装命令') }, '复制 VPS 命令')
          )
        ),
        nodeCmdModal.channel === 'kcp' && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, `2. Windows 客户端安装命令（管理员 PowerShell · 后台静默自启 · 127.0.0.1:${nodeCmdModal.port}）`),
          h('pre', { className: 'onenew-ymbk-code' }, nodeCmdModal.windows_command || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(nodeCmdModal.windows_command || '', 'Windows 安装命令') }, '复制 Windows 命令')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'SOCKS 导入链接'),
          h('pre', { className: 'onenew-ymbk-code' }, nodeCmdModal.socks_link || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(nodeCmdModal.socks_link || '', 'SOCKS 链接') }, '复制 SOCKS 链接'),
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(nodeCmdModal.clash_yaml || '', 'Clash 片段') }, '复制 Clash 片段')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '卸载命令'),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(nodeCmdModal.vps_uninstall_command || '', 'VPS 卸载命令') }, '复制 VPS 卸载'),
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(nodeCmdModal.windows_uninstall_command || '', 'Windows 卸载命令') }, '复制 Windows 卸载')
          )
        ),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setNodeCmdModal(null) }, '关闭')
        )
      )
    ),

    nodeLinkModal && h('div', backdropClose(() => setNodeLinkModal(null)),
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `SOCKS 节点链接 · ${nodeLinkModal.name}`),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'v2rayN 导入链接'),
          h('pre', { className: 'onenew-ymbk-code' }, nodeLinkModal.socks_link || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(nodeLinkModal.socks_link || '', 'SOCKS 链接') }, '复制 SOCKS 链接')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Clash / Mihomo 节点片段'),
          h('pre', { className: 'onenew-ymbk-code' }, nodeLinkModal.clash_yaml || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(nodeLinkModal.clash_yaml || '', 'Clash 片段') }, '复制 Clash 片段')
          )
        ),
        nodeLinkModal.channel !== 'kcp' && h('p', { className: 'onenew-ymbk-note' }, '提示：tsubasa:// 链接包含专属密码，请在「用户管理 → 复制订阅链接」或「子账号 → 导出」中获取，或直接使用订阅地址附加 ?format=tsubasa。'),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setNodeLinkModal(null) }, '关闭')
        )
      )
    ),

    peerModal && h('div', backdropClose(() => setPeerModal(null)),
      h('form', { className: 'onenew-ymbk-modal', onSubmit: submitPeer, onClick: e => e.stopPropagation() },
        h('h3', null, peerModal.id ? '编辑子账号' : '新增子账号'),
        h('div', { className: 'onenew-ymbk-grid' },
          h('label', { className: 'onenew-ymbk-field' }, '账号标识（仅限字母/数字/_/-）',
            h('input', { required: true, pattern: '[a-zA-Z0-9_-]+', value: peerModal.name, onChange: e => setPeerModal({ ...peerModal, name: e.target.value }), placeholder: 'owner' })),
          h('label', { className: 'onenew-ymbk-field' }, '显示备注',
            h('input', { value: peerModal.label, onChange: e => setPeerModal({ ...peerModal, label: e.target.value }), placeholder: '自己电脑 / 朋友A' })),
          h('label', { className: 'onenew-ymbk-field' }, '虚拟 IP（留空自动分配）',
            h('input', { value: peerModal.tunnel_ip, onChange: e => setPeerModal({ ...peerModal, tunnel_ip: e.target.value }), placeholder: '10.9.0.2/32' })),
          h('label', { className: 'onenew-ymbk-field' }, '到期时间（留空永久）',
            h('input', { value: peerModal.expires_text, onChange: e => setPeerModal({ ...peerModal, expires_text: e.target.value }), placeholder: '2027-01-20 23:59:59' })),
          h('label', { className: 'onenew-ymbk-field' }, '本地 SOCKS5/HTTP 端口',
            h('input', { type: 'number', value: peerModal.local_socks_port, onChange: e => setPeerModal({ ...peerModal, local_socks_port: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '本地控制面板端口',
            h('input', { type: 'number', value: peerModal.local_control_port, onChange: e => setPeerModal({ ...peerModal, local_control_port: e.target.value }) }))
        ),
        h('div', { className: 'onenew-ymbk-note' }, '密码与专属安装链接在创建时自动随机生成；如需更换请在列表点击「重置密码」。'),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setPeerModal(null) }, '取消'),
          h('button', { type: 'submit', className: 'onenew-ymbk-btn primary', disabled: busy }, '保存子账号')
        )
      )
    ),

    cmdModal && h('div', backdropClose(() => setCmdModal(null)),
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `VPS 接入命令 · ${cmdModal.name}`),
        h('p', { className: 'onenew-ymbk-note' }, '每台服务器只需以 root 执行 1 次。之后在该服务器上新建、编辑、停用或删除任意 Yamabiko 节点，都会秒级热下发自动生效（WS 实时推送 + 定时兜底，无需再登录 SSH）。命令前自带 unset HISTFILE，不会写入历史记录。'),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '服务器总同步安装命令（只需执行 1 次）'),
          h('pre', { className: 'onenew-ymbk-code' }, cmdModal.command),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(cmdModal.command, '接入命令') }, '复制安装命令')
          )
        ),
        cmdModal.uninstallCommand && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '卸载命令（仅移除 tsubasa / Yamabiko，不影响 kcp-over-tcp）'),
          h('pre', { className: 'onenew-ymbk-code' }, cmdModal.uninstallCommand),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(cmdModal.uninstallCommand, 'VPS 卸载命令') }, '复制卸载命令')
          )
        ),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setCmdModal(null) }, '关闭')
        )
      )
    ),

    exportModal && h('div', backdropClose(() => setExportModal(null)),
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `客户端配置与安装命令 · ${exportModal.name} (${exportModal.server_name})`),
        !exportModal.is_active && h('p', { className: 'onenew-ymbk-err' }, '提示：该账号当前已禁用或已过期，安装命令与服务端连接均会被拒绝。'),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'v2rayN 导入链接（复制到剪贴板后在 v2rayN 按 Ctrl+V）'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.socks_link || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(exportModal.socks_link || '', 'v2rayN 链接') }, '复制 SOCKS 链接')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Clash / Mihomo 节点片段'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.clash_yaml || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(exportModal.clash_yaml || '', 'Clash 片段') }, '复制 Clash 片段')
          )
        ),
        exportModal.tsubasa_link && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'tsubasa:// 分享链接（原生 Yamabiko / tsb CLI 导入）'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.tsubasa_link),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(exportModal.tsubasa_link, 'tsubasa:// 链接') }, '复制 tsubasa:// 链接')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Windows PowerShell 一键安装命令（含开机自启与可选到期本地清理）'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.ps_command),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(exportModal.ps_command, 'PowerShell 命令') }, '复制安装命令')
          )
        ),
        exportModal.ps_uninstall_command && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Windows 客户端卸载命令（移除自启、停止进程并删除本地目录）'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.ps_uninstall_command),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(exportModal.ps_uninstall_command, 'Windows 卸载命令') }, '复制卸载命令')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'yamabiko.toml 配置内容'),
          h('pre', { className: 'onenew-ymbk-code' }, exportModal.toml),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(exportModal.toml, 'yamabiko.toml') }, '复制配置'),
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => downloadText(`yamabiko-${exportModal.name}.toml`, exportModal.toml) }, '下载 .toml')
          )
        ),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setExportModal(null) }, '关闭')
        )
      )
    )
  );
}
