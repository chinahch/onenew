import { formatDateTimeInput } from './datetime-input.mjs';
import { serviceLabels } from './rules.mjs';
import catalog from './catalog.json' with { type: 'json' };
import { LandingLibraryButton, toggleLandingService } from './landing-library.mjs';

const API = '/api/onenew/admin/yamabiko';
const OPTS = { baseURL: '/' };
const MODE_STORAGE_KEY = 'onenew_nodes_mode';
const LOOK_SITE_PRESETS = [
  'www.dell.com',
  'www.maersk.com',
  'www.swarovski.com',
  'www.trivago.com',
  'www.bing.com',
  'www.intel.com',
];

const DEFAULT_LOOK_NAME = 'www.dell.com';
const DEFAULT_LOOK_SITE = 'www.dell.com:443';

function errMsg(err) {
  return err?.response?.data?.message || err?.message || '操作失败，请重试';
}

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

export function peerLoadTone(configuredCount, limit = 250) {
  const count = Math.max(0, Number(configuredCount) || 0);
  const cap = Math.max(1, Number(limit) || 250);
  const ratio = count / cap;
  if (ratio >= 0.95) return 'err';
  if (ratio >= 0.8) return 'warn';
  return 'ok';
}

export function applyYamabikoPreset(draft, preset, suggestedPort = null) {
  const next = { ...draft };
  if (suggestedPort && typeof suggestedPort === 'object') {
    if (suggestedPort.host) next.host = String(suggestedPort.host);
    if (suggestedPort.udp_port_start) next.udp_port_start = Number(suggestedPort.udp_port_start);
    if (suggestedPort.udp_port_end) next.udp_port_end = Number(suggestedPort.udp_port_end);
    if (suggestedPort.tcp_listen_port) next.tcp_listen_port = Number(suggestedPort.tcp_listen_port);
  }
  if (preset === 'faketcp') {
    next.ymbk_transport = 'faketcp';
    next.look_mode = 'obfs';
    next.paths = 2;
    next.hop_interval = '0';
    if (!next.tcp_listen_port && next.udp_port_start) {
      next.tcp_listen_port = Number(next.udp_port_start);
    }
  } else {
    next.ymbk_transport = 'udp';
    next.look_mode = 'quic';
    if (!next.look_name) next.look_name = DEFAULT_LOOK_NAME;
    if (!next.look_site) next.look_site = DEFAULT_LOOK_SITE;
    next.paths = 4;
    if (!next.hop_interval || next.hop_interval === '0') next.hop_interval = '3m';
  }
  return next;
}

export function filterYamabikoNodes(nodes, serversById, { query = '', serverId = '', mode = '', groupId = '' } = {}) {
  const q = String(query || '').trim().toLowerCase();
  const sid = serverId ? Number(serverId) : 0;
  const gid = groupId ? Number(groupId) : 0;
  const m = String(mode || '').trim();
  return (Array.isArray(nodes) ? nodes : []).filter((n) => {
    const srv = serversById?.get ? serversById.get(Number(n.server_id)) : serversById?.[n.server_id];
    if (sid && Number(n.server_id) !== sid) return false;
    if (gid && !(Array.isArray(n.group_ids) && n.group_ids.map(Number).includes(gid))) return false;
    if (m === 'alias' && !n.alias_of) return false;
    if (m === 'faketcp' && (n.alias_of || !String(n.ymbk_transport || '').startsWith('faketcp'))) return false;
    if (m === 'udp' && (n.alias_of || String(n.ymbk_transport || 'udp') !== 'udp')) return false;
    if (!q) return true;
    const hay = [
      String(n.id ?? ''),
      n.name || '',
      n.server_name || srv?.name || '',
      n.server_host || srv?.host || '',
      n.look_name || '',
      n.look_site || '',
      n.remarks || '',
      n.alias_target_name || '',
    ].join(' ').toLowerCase();
    return hay.includes(q);
  });
}

export function buildYamabikoNodePayload(draft) {
  if (draft.mode === 'alias' && draft.alias_of) {
    return {
      id: draft.id ? Number(draft.id) : null,
      alias_of: Number(draft.alias_of),
      name: String(draft.name || '').trim(),
      channel: 'yamabiko',
      server_id: Number(draft.server_id) || 1,
      group_ids: (draft.group_ids || []).map(Number).filter((x) => x > 0),
      host: String(draft.host || '127.0.0.1').trim() || '127.0.0.1',
      port: Number(draft.port) || 1083,
      sort: Number(draft.sort) || 0,
      enabled: draft.enabled !== false,
      remarks: String(draft.remarks || '').trim(),
    };
  }
  const landingEnabled = !!draft.landing_enabled && Number(draft.landing_id) > 0;
  const rules = (Array.isArray(draft.landing_rules) ? draft.landing_rules : [])
    .map((r) => {
      const lid = Number(r.landing_id) || 0;
      const bid = Number(r.backup_landing_id) || 0;
      const doms = String(r.domainsText ?? (Array.isArray(r.domains) ? r.domains.join('\n') : ''))
        .split(/[\s,，]+/)
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);
      if (!lid || !doms.length) return null;
      const entry = { landing_id: lid, domains: [...new Set(doms)] };
      if (bid > 0 && bid !== lid) entry.backup_landing_id = bid;
      return entry;
    })
    .filter(Boolean);
  return {
    id: draft.id ? Number(draft.id) : null,
    alias_of: null,
    name: String(draft.name || '').trim(),
    channel: 'yamabiko',
    server_id: Number(draft.server_id),
    group_ids: (draft.group_ids || []).map(Number).filter((x) => x > 0),
    route_ids: (draft.route_ids || []).map(Number).filter((x) => x > 0),
    host: String(draft.host || '127.0.0.1').trim() || '127.0.0.1',
    port: Number(draft.port) || 1083,
    udp_port_start: draft.udp_port_start ? Number(draft.udp_port_start) : null,
    udp_port_end: draft.udp_port_end ? Number(draft.udp_port_end) : null,
    tcp_listen_port: draft.tcp_listen_port ? Number(draft.tcp_listen_port) : null,
    look_mode: draft.look_mode || 'quic',
    look_site: String(draft.look_site || DEFAULT_LOOK_SITE).trim() || DEFAULT_LOOK_SITE,
    look_name: String(draft.look_name || DEFAULT_LOOK_NAME).trim() || DEFAULT_LOOK_NAME,
    hop_interval: String(draft.hop_interval ?? '3m').trim(),
    paths: Math.max(1, Math.min(8, Number(draft.paths) || 4)),
    streams_tcp: draft.streams_tcp !== false,
    ymbk_transport: draft.ymbk_transport || 'udp',
    ymbk_max_rate: String(draft.ymbk_max_rate || '').trim(),
    ymbk_window: String(draft.ymbk_window || '').trim(),
    ymbk_fec_target: draft.ymbk_fec_target !== '' && draft.ymbk_fec_target != null ? Number(draft.ymbk_fec_target) : null,
    ymbk_tail_repair: draft.ymbk_tail_repair !== false,
    landing_enabled: landingEnabled,
    landing_id: landingEnabled ? Number(draft.landing_id) : null,
    landing_backup_id: landingEnabled && Number(draft.landing_backup_id) > 0 && Number(draft.landing_backup_id) !== Number(draft.landing_id)
      ? Number(draft.landing_backup_id)
      : null,
    landing_rules: rules,
    ip_prefer: ['v4', 'v6'].includes(String(draft.ip_prefer || '')) ? String(draft.ip_prefer) : '',
    sort: Number(draft.sort) || 0,
    enabled: draft.enabled !== false,
    remarks: String(draft.remarks || '').trim(),
  };
}

function nextLocalPort(nodes) {
  const used = new Set((nodes || []).map((n) => Number(n.port)).filter((p) => p > 0 && p < 65536));
  let p = 1083;
  while (used.has(p) && p < 65535) p += 1;
  return p;
}

function createDraft(servers, nodes, defaultRouteIds) {
  const firstSrv = (servers || [])[0];
  return {
    id: null,
    mode: 'standalone',
    alias_of: '',
    name: '',
    server_id: firstSrv ? Number(firstSrv.id) : '',
    group_ids: [],
    route_ids: [...(Array.isArray(defaultRouteIds) ? defaultRouteIds : [])],
    host: '127.0.0.1',
    port: nextLocalPort(nodes),
    udp_port_start: '',
    udp_port_end: '',
    tcp_listen_port: '',
    look_mode: firstSrv?.look_mode || 'quic',
    look_site: firstSrv?.look_site || DEFAULT_LOOK_SITE,
    look_name: firstSrv?.look_name || DEFAULT_LOOK_NAME,
    hop_interval: firstSrv?.hop_interval || '3m',
    paths: firstSrv?.paths || 4,
    streams_tcp: firstSrv?.streams_tcp !== false,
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
  };
}

function nodeToDraft(node) {
  const rules = (Array.isArray(node.landing_rules) ? node.landing_rules : []).map((r) => ({
    landing_id: r.landing_id ? Number(r.landing_id) : '',
    backup_landing_id: r.backup_landing_id ? Number(r.backup_landing_id) : '',
    domainsText: Array.isArray(r.domains) ? r.domains.join('\n') : '',
  }));
  return {
    id: Number(node.id),
    mode: node.alias_of ? 'alias' : 'standalone',
    alias_of: node.alias_of ? Number(node.alias_of) : '',
    name: node.name || '',
    server_id: Number(node.server_id),
    group_ids: Array.isArray(node.group_ids) ? node.group_ids.map(Number) : [],
    route_ids: Array.isArray(node.route_ids) ? node.route_ids.map(Number) : [],
    host: node.host || '127.0.0.1',
    port: Number(node.port) || 1083,
    udp_port_start: node.udp_port_start || '',
    udp_port_end: node.udp_port_end || '',
    tcp_listen_port: node.tcp_listen_port || '',
    look_mode: node.look_mode || 'quic',
    look_site: node.look_site || DEFAULT_LOOK_SITE,
    look_name: node.look_name || DEFAULT_LOOK_NAME,
    hop_interval: node.hop_interval ?? '3m',
    paths: Number(node.paths) || 4,
    streams_tcp: node.streams_tcp !== false,
    ymbk_transport: node.ymbk_transport || 'udp',
    ymbk_max_rate: node.ymbk_max_rate || '',
    ymbk_window: node.ymbk_window || '',
    ymbk_fec_target: node.ymbk_fec_target != null ? String(node.ymbk_fec_target) : '',
    ymbk_tail_repair: node.ymbk_tail_repair !== false,
    landing_enabled: !!node.landing_enabled,
    landing_id: node.landing_id ? Number(node.landing_id) : '',
    landing_backup_id: node.landing_backup_id ? Number(node.landing_backup_id) : '',
    landing_rules: rules,
    ip_prefer: node.ip_prefer || '',
    sort: Number(node.sort) || 0,
    enabled: node.enabled !== false,
    remarks: node.remarks || '',
  };
}

function nodeStatusMeta(node, srv) {
  if (!node.enabled) return { label: '已停用', tone: 'muted' };
  const online = srv ? !!srv.ws_online : !!node.server_ws_online;
  if (!online) return { label: '服务端离线', tone: 'err' };
  const wanted = Number(srv?.wanted_rev ?? node.server_wanted_rev ?? 0);
  const applied = Number(srv?.applied_rev ?? node.server_applied_rev ?? 0);
  const lastOk = srv ? srv.last_sync_ok : node.server_last_sync_ok;
  if (lastOk === false) return { label: '同步异常', tone: 'err' };
  if (wanted > 0 && applied < wanted) return { label: '同步中', tone: 'warn' };
  return { label: 'WS 在线 · 已同步', tone: 'ok' };
}

function backdropProps(onClose) {
  return {
    className: 'onenew-ymbk-modal-mask',
    onMouseDown: (e) => {
      e.currentTarget.dataset.unMaskDown = e.target === e.currentTarget ? '1' : '';
    },
    onClick: (e) => {
      if (e.target === e.currentTarget && e.currentTarget.dataset.unMaskDown === '1') onClose();
      e.currentTarget.dataset.unMaskDown = '';
    },
  };
}

function readInitialMode() {
  try {
    const params = new URLSearchParams(window.location.search);
    const q = params.get('mode');
    if (q === 'yamabiko' || q === 'caddy') return q;
    const saved = window.localStorage.getItem(MODE_STORAGE_KEY);
    if (saved === 'yamabiko' || saved === 'caddy') return saved;
  } catch {}
  return 'caddy';
}

// Module-level deduplicated overview cache for MachineYamabikoBadge rows on /server/machine.
let machineOverviewCache = { data: null, ts: 0, promise: null };
const machineCacheListeners = new Set();

function invalidateMachineOverviewCache() {
  machineOverviewCache = { data: null, ts: 0, promise: null };
  for (const fn of machineCacheListeners) fn();
}

function loadMachineOverview(get, force = false) {
  const now = Date.now();
  if (!force && machineOverviewCache.data && now - machineOverviewCache.ts < 15000) {
    return Promise.resolve(machineOverviewCache.data);
  }
  if (!force && machineOverviewCache.promise) {
    return machineOverviewCache.promise;
  }
  const promise = get(`${API}/overview`, OPTS)
    .then((res) => {
      const data = res?.data ?? res;
      machineOverviewCache = { data, ts: Date.now(), promise: null };
      return data;
    })
    .catch((err) => {
      machineOverviewCache.promise = null;
      throw err;
    });
  machineOverviewCache.promise = promise;
  return promise;
}

export function MachineYamabikoBadge({ react: React, get, post, toast, machineId }) {
  const h = React.createElement;
  const [data, setData] = React.useState(() => machineOverviewCache.data);
  const [syncing, setSyncing] = React.useState(false);

  React.useEffect(() => {
    let active = true;
    const fetchIt = (force = false) => {
      loadMachineOverview(get, force)
        .then((d) => { if (active) setData(d); })
        .catch(() => {});
    };
    fetchIt(false);
    const onInvalidate = () => fetchIt(true);
    machineCacheListeners.add(onInvalidate);
    return () => {
      active = false;
      machineCacheListeners.delete(onInvalidate);
    };
  }, [get]);

  const srv = React.useMemo(() => {
    const list = data?.servers;
    if (!Array.isArray(list) || !machineId) return null;
    return list.find((s) => Number(s.machine_id) === Number(machineId)) || null;
  }, [data, machineId]);

  if (!srv) return null;

  const nodeCount = (Array.isArray(data?.nodes) ? data.nodes : []).filter(
    (n) => Number(n.server_id) === Number(srv.id)
  ).length;
  const online = !!srv.ws_online;
  const tone = !online ? 'err' : srv.last_sync_ok === false ? 'warn' : 'ok';

  const triggerSync = async (e) => {
    e.stopPropagation();
    if (syncing) return;
    setSyncing(true);
    try {
      const res = await post(`${API}/servers/sync`, { id: Number(srv.id) }, OPTS);
      const rev = res?.wanted_revs?.[srv.id] ?? res?.data?.wanted_revs?.[srv.id] ?? '';
      toast?.success?.(`已向 ${srv.name} 推送 WS 同步${rev ? ` (rev ${rev})` : ''}`);
      setTimeout(invalidateMachineOverviewCache, 1200);
    } catch (err) {
      toast?.error?.(errMsg(err));
    } finally {
      setSyncing(false);
    }
  };

  return h('button', {
    type: 'button',
    className: `onenew-un-machine-badge is-${tone}`,
    title: `${srv.name} · Yamabiko ${online ? 'WS 在线' : 'WS 离线'} · 点击立即推送同步`,
    onClick: triggerSync,
    disabled: syncing,
  },
    h('span', { className: 'onenew-un-dot' }),
    syncing ? '同步中...' : `Yamabiko · ${nodeCount}节点`
  );
}

function NodeEditorModal({ react: React, get, post, toast, initialDraft, servers, nodes, groups, routes, landings, selfStealSites, onClose, onSaved }) {
  const h = React.createElement;
  const [draft, setDraft] = React.useState(initialDraft);
  const [advOpen, setAdvOpen] = React.useState(false);
  const [saving, setSaving] = React.useState(false);
  const [error, setError] = React.useState('');
  const [suggestInfo, setSuggestInfo] = React.useState(null);
  const [suggestLoading, setSuggestLoading] = React.useState(false);

  const isEdit = !!draft.id;
  const isAlias = draft.mode === 'alias';
  const serverMap = React.useMemo(() => new Map((servers || []).map((s) => [Number(s.id), s])), [servers]);
  const selectedServer = serverMap.get(Number(draft.server_id)) || null;
  const aliasCandidates = React.useMemo(
    () => (nodes || []).filter((n) => !n.alias_of && (!draft.id || Number(n.id) !== Number(draft.id))),
    [nodes, draft.id]
  );
  const groupMap = React.useMemo(() => new Map((groups || []).map((g) => [Number(g.id), g])), [groups]);

  const fetchSuggestedPort = React.useCallback(async (sid, applyToDraft = true) => {
    if (!sid) return null;
    setSuggestLoading(true);
    try {
      const res = await get(`${API}/servers/${Number(sid)}/suggest-port`, OPTS);
      const info = res?.data ?? res;
      setSuggestInfo(info);
      if (applyToDraft && info?.udp_port_start) {
        setDraft((prev) => ({
          ...prev,
          udp_port_start: info.udp_port_start,
          udp_port_end: info.udp_port_end,
          tcp_listen_port: info.tcp_listen_port || prev.tcp_listen_port,
          look_mode: prev.id ? prev.look_mode : (info.look_mode || prev.look_mode),
          look_site: prev.id ? prev.look_site : (info.look_site || prev.look_site),
          look_name: prev.id ? prev.look_name : (info.look_name || prev.look_name),
        }));
      }
      return info;
    } catch {
      setSuggestInfo(null);
      return null;
    } finally {
      setSuggestLoading(false);
    }
  }, [get]);

  React.useEffect(() => {
    if (!isEdit && !isAlias && draft.server_id) {
      fetchSuggestedPort(draft.server_id, true);
    }
    // Only auto-fetch on server change when creating standalone node.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isEdit, isAlias, draft.server_id]);

  const toggleArrId = (key, id) => {
    const num = Number(id);
    setDraft((prev) => {
      const cur = Array.isArray(prev[key]) ? prev[key].map(Number) : [];
      const next = cur.includes(num) ? cur.filter((x) => x !== num) : [...cur, num];
      return { ...prev, [key]: next };
    });
  };

  const applyPreset = async (preset) => {
    let info = suggestInfo;
    if (!isEdit && !info && draft.server_id) {
      info = await fetchSuggestedPort(draft.server_id, false);
    }
    setDraft((prev) => applyYamabikoPreset(prev, preset, isEdit ? null : info));
  };

  const updateRule = (idx, patch) => {
    setDraft((prev) => ({
      ...prev,
      landing_rules: (prev.landing_rules || []).map((r, i) => (i === idx ? { ...r, ...patch } : r)),
    }));
  };

  const handleSave = async (e) => {
    e?.preventDefault?.();
    setError('');
    if (!String(draft.name || '').trim()) {
      setError('请填写节点名称');
      return;
    }
    if (isAlias && !draft.alias_of) {
      setError('请选择要复用的原节点');
      return;
    }
    if (!isAlias && !draft.server_id) {
      setError('请选择所属服务器');
      return;
    }
    setSaving(true);
    try {
      const payload = buildYamabikoNodePayload(draft);
      const res = await post(`${API}/nodes/save`, payload, OPTS);
      const body = res?.data ?? res;
      const rev = body?.wanted_rev ? ` (rev ${body.wanted_rev})` : '';
      toast?.success?.(`节点已保存，正在通过 WS 推送同步${rev}`);
      invalidateMachineOverviewCache();
      onSaved?.(body);
    } catch (err) {
      setError(errMsg(err));
    } finally {
      setSaving(false);
    }
  };

  const selectedServerHost = selectedServer?.host || suggestInfo?.host || '—';
  const showPortRange = draft.ymbk_transport === 'faketcp'
    ? `${selectedServerHost}:${draft.tcp_listen_port || '自动'}`
    : `${selectedServerHost}:${draft.udp_port_start || '自动'}-${draft.udp_port_end || '自动'}`;

  const peerWarning = !isAlias && Array.isArray(draft.group_ids) && draft.group_ids.length > 0;

  return h('div', backdropProps(onClose),
    h('form', { className: 'onenew-ymbk-modal onenew-un-modal', onSubmit: handleSave, onClick: (e) => e.stopPropagation() },
      h('div', { className: 'onenew-un-modal-head' },
        h('div', null,
          h('h3', { className: 'onenew-un-modal-title' }, isEdit ? `编辑 Yamabiko 节点 #${draft.id}` : '添加 Yamabiko 节点'),
          h('p', { className: 'onenew-un-modal-desc' }, '与 Caddy 节点共用同一套权限组、路由组和落地库，保存后通过 WS 即时下发。')
        ),
        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: onClose }, '关闭')
      ),

      !isEdit && h('div', { className: 'onenew-un-segmented' },
        h('button', {
          type: 'button',
          className: `onenew-un-seg-btn${!isAlias ? ' is-active' : ''}`,
          onClick: () => setDraft((p) => ({ ...p, mode: 'standalone', alias_of: '' })),
        }, '独立节点'),
        h('button', {
          type: 'button',
          className: `onenew-un-seg-btn${isAlias ? ' is-active' : ''}`,
          onClick: () => setDraft((p) => ({ ...p, mode: 'alias', alias_of: aliasCandidates[0]?.id || '' })),
        }, '复用别名（零新增进程）')
      ),

      !isAlias && h('div', { className: 'onenew-un-presets' },
        h('button', {
          type: 'button',
          className: `onenew-un-preset${draft.ymbk_transport !== 'faketcp' ? ' is-active' : ''}`,
          onClick: () => applyPreset('udp-quic'),
        },
          h('strong', null, '标准 UDP + QUIC 伪装'),
          h('span', null, '默认推荐 · 4 路径 · 3m 端口跳跃')
        ),
        h('button', {
          type: 'button',
          className: `onenew-un-preset${draft.ymbk_transport === 'faketcp' ? ' is-active' : ''}`,
          onClick: () => applyPreset('faketcp'),
        },
          h('strong', null, 'FakeTCP 抗限速'),
          h('span', null, '适用于 UDP 被 QOS / 丢包严重的线路')
        )
      ),

      error && h('div', { className: 'onenew-un-alert is-err', role: 'alert' }, error),

      // 4 Primary Fields
      h('div', { className: 'onenew-un-grid-2' },
        h('label', { className: 'onenew-ymbk-field' },
          h('span', null, '1. 节点名称'),
          h('input', {
            type: 'text',
            placeholder: '例如：🇭🇰 港-住宅（动态）',
            value: draft.name,
            onChange: (e) => setDraft((p) => ({ ...p, name: e.target.value })),
            autoFocus: true,
          })
        ),
        isAlias
          ? h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '2. 复用的原节点'),
              h('select', {
                value: draft.alias_of,
                onChange: (e) => {
                  const target = aliasCandidates.find((c) => Number(c.id) === Number(e.target.value));
                  setDraft((p) => ({
                    ...p,
                    alias_of: e.target.value ? Number(e.target.value) : '',
                    server_id: target ? Number(target.server_id) : p.server_id,
                  }));
                },
              },
                h('option', { value: '' }, '请选择原节点'),
                ...aliasCandidates.map((c) => h('option', { key: c.id, value: c.id }, `#${c.id} ${c.name} (${c.server_name || 'srv#' + c.server_id})`))
              )
            )
          : h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '2. 所属服务器'),
              h('select', {
                value: draft.server_id,
                onChange: (e) => setDraft((p) => ({ ...p, server_id: Number(e.target.value) })),
              },
                h('option', { value: '' }, '请选择服务器'),
                ...(servers || []).map((s) => h('option', { key: s.id, value: s.id },
                  `${s.name} · ${s.host}${s.machine_id ? ' (已关联统一机)' : ''}${s.ws_online ? '' : ' [离线]'}`
                ))
              )
            )
      ),

      !isAlias && h('div', { className: 'onenew-un-port-hint' },
        h('span', null,
          suggestLoading
            ? '正在计算无冲突端口...'
            : `将监听 ${showPortRange}（已自动避开同机 Caddy 与 Yamabiko 已用端口）`
        ),
        draft.server_id && h('button', {
          type: 'button',
          className: 'onenew-ymbk-btn sm',
          onClick: () => fetchSuggestedPort(draft.server_id, true),
          disabled: suggestLoading,
        }, '重新随机分配')
      ),

      // 3. Permission groups
      h('div', { className: 'onenew-ymbk-field' },
        h('span', null, '3. 权限组（可多选，单进程上限 250 活跃用户）'),
        h('div', { className: 'onenew-ymbk-chips' },
          ...(groups || []).map((g) => {
            const checked = (draft.group_ids || []).map(Number).includes(Number(g.id));
            return h('label', { key: g.id, className: `onenew-ymbk-chip${checked ? ' is-on' : ''}` },
              h('input', {
                type: 'checkbox',
                checked,
                onChange: () => toggleArrId('group_ids', g.id),
              }),
              g.name
            );
          })
        ),
        peerWarning && h('span', { className: 'onenew-ymbk-note' },
          `已选 ${draft.group_ids.length} 个权限组（${draft.group_ids.map((id) => groupMap.get(Number(id))?.name || '#' + id).join(' / ')}），保存时服务端会自动校验总活跃人数是否 ≤ 250。`
        )
      ),

      // 4. Shared Routes & Landings
      !isAlias && h('div', { className: 'onenew-ymbk-field onenew-un-section' },
        h('span', null, '4. 路由组与落地分流（与 Caddy 共用）'),
        h('div', { className: 'onenew-ymbk-chips' },
          ...(routes || []).map((r) => {
            const checked = (draft.route_ids || []).map(Number).includes(Number(r.id));
            return h('label', { key: r.id, className: `onenew-ymbk-chip${checked ? ' is-on' : ''}` },
              h('input', {
                type: 'checkbox',
                checked,
                onChange: () => toggleArrId('route_ids', r.id),
              }),
              r.remarks
            );
          })
        ),
        h('div', { className: 'onenew-un-grid-2', style: { marginTop: '8px' } },
          h('label', { className: 'onenew-ymbk-field' },
            h('span', null, '全局落地（可选）'),
            h('select', {
              value: draft.landing_enabled ? draft.landing_id : '',
              onChange: (e) => {
                const v = e.target.value ? Number(e.target.value) : '';
                setDraft((p) => ({ ...p, landing_enabled: !!v, landing_id: v }));
              },
            },
              h('option', { value: '' }, '不启用（直连）'),
              ...(landings || []).map((l) => h('option', { key: l.id, value: l.id }, `${l.name}${l.protocol ? ` (${l.protocol})` : ''}`))
            )
          ),
          h('label', { className: 'onenew-ymbk-field' },
            h('span', null, '备用落地（可选）'),
            h('select', {
              value: draft.landing_backup_id || '',
              disabled: !draft.landing_enabled,
              onChange: (e) => setDraft((p) => ({ ...p, landing_backup_id: e.target.value ? Number(e.target.value) : '' })),
            },
              h('option', { value: '' }, '不设置备用'),
              ...(landings || []).filter((l) => Number(l.id) !== Number(draft.landing_id)).map((l) =>
                h('option', { key: l.id, value: l.id }, `${l.name}${l.protocol ? ` (${l.protocol})` : ''}`)
              )
            )
          )
        ),
        draft.landing_enabled && h('div', { className: 'onenew-un-tip' }, '提示：启用落地后 sing-box 会自动使用 prefer_ipv4 解析，避免纯 IPv4 SOCKS5 落地因 AAAA 记录导致连接失败。'),

        // Optional domain split rules
        h('div', { style: { marginTop: '8px' } },
          h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '6px' } },
            h('span', { className: 'onenew-ymbk-note' }, `按域名分流规则（可选，当前 ${(draft.landing_rules || []).length} 条）`),
            h('button', {
              type: 'button',
              className: 'onenew-ymbk-btn sm',
              onClick: () => setDraft((p) => ({
                ...p,
                landing_rules: [...(p.landing_rules || []), { landing_id: landings?.[0]?.id || '', backup_landing_id: '', domainsText: '' }],
              })),
            }, '+ 添加分流规则')
          ),
          ...(draft.landing_rules || []).map((rule, idx) => {
            const domList = String(rule.domainsText || '').split(/[\s,，]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
            return h('div', { key: idx, className: 'onenew-ymbk-rule-card onenew-un-rule-card' },
              h('div', { className: 'onenew-un-grid-2' },
                h('select', {
                  value: rule.landing_id || '',
                  onChange: (e) => updateRule(idx, { landing_id: e.target.value ? Number(e.target.value) : '' }),
                },
                  h('option', { value: '' }, '选择主落地'),
                  ...(landings || []).map((l) => h('option', { key: l.id, value: l.id }, l.name))
                ),
                h('div', { style: { display: 'flex', gap: '6px' } },
                  h('select', {
                    style: { flex: 1 },
                    value: rule.backup_landing_id || '',
                    onChange: (e) => updateRule(idx, { backup_landing_id: e.target.value ? Number(e.target.value) : '' }),
                  },
                    h('option', { value: '' }, '无备用'),
                    ...(landings || []).filter((l) => Number(l.id) !== Number(rule.landing_id)).map((l) => h('option', { key: l.id, value: l.id }, l.name))
                  ),
                  h('button', {
                    type: 'button',
                    className: 'onenew-ymbk-btn sm',
                    onClick: () => setDraft((p) => ({ ...p, landing_rules: (p.landing_rules || []).filter((_, i) => i !== idx) })),
                  }, '移除')
                )
              ),
              h('div', { className: 'onenew-ymbk-chips', style: { marginTop: '6px' } },
                ...Object.entries(serviceLabels).map(([key, label]) => {
                  const preset = catalog[key] || [];
                  const on = preset.length > 0 && preset.every((d) => domList.includes(d));
                  return h('label', { key, className: `onenew-ymbk-chip${on ? ' is-on' : ''}` },
                    h('input', {
                      type: 'checkbox',
                      checked: on,
                      onChange: (e) => {
                        const next = toggleLandingService(domList, key, e.target.checked);
                        updateRule(idx, { domainsText: next.join('\n') });
                      },
                    }),
                    label
                  );
                })
              ),
              h('textarea', {
                style: { marginTop: '6px', width: '100%' },
                placeholder: '每行一个域名后缀，例如 openai.com',
                value: rule.domainsText || '',
                onChange: (e) => updateRule(idx, { domainsText: e.target.value }),
              })
            );
          })
        )
      ),

      // Collapsible Advanced Section
      !isAlias && h('div', { className: 'onenew-un-adv-wrap' },
        h('button', {
          type: 'button',
          className: 'onenew-un-adv-toggle',
          onClick: () => setAdvOpen((v) => !v),
        },
          h('span', null, advOpen ? '▾ 收起高级设置' : '▸ 展开高级设置（端口 / 伪装 / FEC / 出口 IP 偏好 / 备注）')
        ),
        advOpen && h('div', { className: 'onenew-un-adv-body' },
          h('div', { className: 'onenew-un-grid-3' },
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '传输模式'),
              h('select', { value: draft.ymbk_transport, onChange: (e) => setDraft((p) => ({ ...p, ymbk_transport: e.target.value })) },
                h('option', { value: 'udp' }, 'udp (默认)'),
                h('option', { value: 'faketcp' }, 'faketcp'),
                h('option', { value: 'faketcp-auto' }, 'faketcp-auto'),
                h('option', { value: 'auto' }, 'auto')
              )
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, 'UDP 起始端口'),
              h('input', { type: 'number', value: draft.udp_port_start, onChange: (e) => setDraft((p) => ({ ...p, udp_port_start: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, 'UDP 结束端口'),
              h('input', { type: 'number', value: draft.udp_port_end, onChange: (e) => setDraft((p) => ({ ...p, udp_port_end: e.target.value })) })
            )
          ),
          h('div', { className: 'onenew-un-grid-3' },
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, 'FakeTCP 端口'),
              h('input', { type: 'number', value: draft.tcp_listen_port, onChange: (e) => setDraft((p) => ({ ...p, tcp_listen_port: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '伪装模式'),
              h('select', { value: draft.look_mode, onChange: (e) => setDraft((p) => ({ ...p, look_mode: e.target.value })) },
                h('option', { value: 'quic' }, 'quic'),
                h('option', { value: 'obfs' }, 'obfs'),
                h('option', { value: 'none' }, 'none')
              )
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '出口 IP 偏好'),
              h('select', { value: draft.ip_prefer, onChange: (e) => setDraft((p) => ({ ...p, ip_prefer: e.target.value })) },
                h('option', { value: '' }, '默认（自动）'),
                h('option', { value: 'v4' }, 'prefer_ipv4'),
                h('option', { value: 'v6' }, 'prefer_ipv6')
              )
            )
          ),
          h('div', { className: 'onenew-un-grid-2' },
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '伪装站点 (look_site)'),
              h('input', { type: 'text', value: draft.look_site, onChange: (e) => setDraft((p) => ({ ...p, look_site: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '伪装 SNI (look_name)'),
              h('input', { type: 'text', value: draft.look_name, onChange: (e) => setDraft((p) => ({ ...p, look_name: e.target.value })) })
            )
          ),
          h('div', { className: 'onenew-ymbk-chips' },
            ...LOOK_SITE_PRESETS.map((site) =>
              h('button', {
                key: site,
                type: 'button',
                className: `onenew-ymbk-chip${draft.look_name === site ? ' is-on' : ''}`,
                onClick: () => setDraft((p) => ({ ...p, look_name: site, look_site: `${site}:443`, look_mode: 'quic' })),
              }, site)
            ),
            ...(Array.isArray(selfStealSites) ? selfStealSites : []).slice(0, 4).map((ss) =>
              h('button', {
                key: `ss-${ss.id || ss.domain}`,
                type: 'button',
                className: `onenew-ymbk-chip${draft.look_name === ss.domain ? ' is-on' : ''}`,
                onClick: () => setDraft((p) => ({ ...p, look_name: ss.domain, look_site: `127.0.0.1:${ss.listen_port || 8443}`, look_mode: 'quic' })),
              }, `自偷 ${ss.domain}`)
            )
          ),
          h('div', { className: 'onenew-un-grid-3' },
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '并发路径 (paths)'),
              h('input', { type: 'number', min: 1, max: 8, value: draft.paths, onChange: (e) => setDraft((p) => ({ ...p, paths: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '跳跃间隔 (hop)'),
              h('input', { type: 'text', placeholder: '3m 或 0', value: draft.hop_interval, onChange: (e) => setDraft((p) => ({ ...p, hop_interval: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '限速 (max_rate)'),
              h('input', { type: 'text', placeholder: '如 100M', value: draft.ymbk_max_rate, onChange: (e) => setDraft((p) => ({ ...p, ymbk_max_rate: e.target.value })) })
            )
          ),
          h('div', { className: 'onenew-un-grid-3' },
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, 'FEC 目标丢包'),
              h('input', { type: 'text', placeholder: '0.01', value: draft.ymbk_fec_target, onChange: (e) => setDraft((p) => ({ ...p, ymbk_fec_target: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '本地 SOCKS 端口'),
              h('input', { type: 'number', value: draft.port, onChange: (e) => setDraft((p) => ({ ...p, port: e.target.value })) })
            ),
            h('label', { className: 'onenew-ymbk-field' },
              h('span', null, '排序权重 (sort)'),
              h('input', { type: 'number', value: draft.sort, onChange: (e) => setDraft((p) => ({ ...p, sort: e.target.value })) })
            )
          )
        )
      ),

      h('label', { className: 'onenew-ymbk-field' },
        h('span', null, '备注（可选）'),
        h('input', { type: 'text', placeholder: '内部说明', value: draft.remarks, onChange: (e) => setDraft((p) => ({ ...p, remarks: e.target.value })) })
      ),

      h('div', { className: 'onenew-un-modal-foot' },
        h('label', { className: 'onenew-un-switch-label' },
          h('input', {
            type: 'checkbox',
            checked: draft.enabled !== false,
            onChange: (e) => setDraft((p) => ({ ...p, enabled: e.target.checked })),
          }),
          h('span', null, '保存后立即启用')
        ),
        h('div', { className: 'onenew-ymbk-actions' },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: onClose, disabled: saving }, '取消'),
          h('button', { type: 'submit', className: 'onenew-ymbk-btn primary', disabled: saving }, saving ? '保存并下发中...' : '保存并 WS 下发')
        )
      )
    )
  );
}

function InstallCmdModal({ react: React, get, toast, node, onClose }) {
  const h = React.createElement;
  const [info, setInfo] = React.useState(null);
  const [loading, setLoading] = React.useState(true);
  const [err, setErr] = React.useState('');

  React.useEffect(() => {
    let active = true;
    setLoading(true);
    get(`${API}/nodes/${Number(node.id)}/install-command`, OPTS)
      .then((res) => { if (active) setInfo(res?.data ?? res); })
      .catch((e) => { if (active) setErr(errMsg(e)); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [get, node.id]);

  const copy = async (text, label) => {
    try {
      await copyText(text);
      toast?.success?.(`已复制${label}`);
    } catch {
      toast?.error?.('复制失败');
    }
  };

  return h('div', backdropProps(onClose),
    h('div', { className: 'onenew-ymbk-modal onenew-un-modal', onClick: (e) => e.stopPropagation() },
      h('div', { className: 'onenew-un-modal-head' },
        h('h3', { className: 'onenew-un-modal-title' }, `节点安装命令 · #${node.id} ${node.name}`),
        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: onClose }, '关闭')
      ),
      loading
        ? h('div', { className: 'onenew-ymbk-note' }, '加载中...')
        : err
          ? h('div', { className: 'onenew-un-alert is-err' }, err)
          : h('div', { style: { display: 'flex', flexDirection: 'column', gap: '12px' } },
              h('div', { className: 'onenew-ymbk-field' },
                h('strong', null, 'VPS 服务端一键安装/重装命令'),
                h('pre', { className: 'onenew-ymbk-code' }, info?.vps_command || '暂无'),
                h('div', { className: 'onenew-ymbk-actions' },
                  h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => copy(info?.vps_command || '', 'VPS 安装命令') }, '复制安装命令')
                )
              ),
              info?.vps_uninstall_command && h('div', { className: 'onenew-ymbk-field' },
                h('strong', null, 'VPS 卸载命令'),
                h('pre', { className: 'onenew-ymbk-code' }, info.vps_uninstall_command),
                h('div', { className: 'onenew-ymbk-actions' },
                  h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(info.vps_uninstall_command, '卸载命令') }, '复制卸载命令')
                )
              )
            )
    )
  );
}

export function UnifiedNodeManagePage({ react: React, t, get, post, toast, Link, CaddyTable, useQueryClient }) {
  const h = React.createElement;
  const queryClient = useQueryClient?.();
  const [mode, setMode] = React.useState(readInitialMode);
  const [visited, setVisited] = React.useState(() => ({ caddy: mode === 'caddy', yamabiko: mode === 'yamabiko' }));
  const [overview, setOverview] = React.useState(null);
  const [loading, setLoading] = React.useState(false);
  const [loadErr, setLoadErr] = React.useState('');
  const [query, setQuery] = React.useState('');
  const [serverFilter, setServerFilter] = React.useState('');
  const [modeFilter, setModeFilter] = React.useState('');
  const [groupFilter, setGroupFilter] = React.useState('');
  const [editorDraft, setEditorDraft] = React.useState(null);
  const [installNode, setInstallNode] = React.useState(null);
  const [busyId, setBusyId] = React.useState(null);
  const [syncingAll, setSyncingAll] = React.useState(false);
  const timersRef = React.useRef([]);

  const clearTimers = () => {
    for (const id of timersRef.current) clearTimeout(id);
    timersRef.current = [];
  };

  React.useEffect(() => () => clearTimers(), []);

  const refreshOverview = React.useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    setLoadErr('');
    try {
      const res = await get(`${API}/overview`, OPTS);
      const data = res?.data ?? res;
      setOverview(data);
      machineOverviewCache = { data, ts: Date.now(), promise: null };
    } catch (err) {
      if (!silent) setLoadErr(errMsg(err));
    } finally {
      if (!silent) setLoading(false);
    }
  }, [get]);

  const scheduleAckRefresh = React.useCallback(() => {
    clearTimers();
    timersRef.current.push(setTimeout(() => refreshOverview(true), 1500));
    timersRef.current.push(setTimeout(() => refreshOverview(true), 4000));
  }, [refreshOverview]);

  // Fetch once on mount so the Yamabiko switcher badge shows the real count immediately.
  React.useEffect(() => {
    refreshOverview(mode !== 'yamabiko');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [refreshOverview]);

  const switchMode = (nextMode) => {
    setMode(nextMode);
    setVisited((prev) => (prev[nextMode] ? prev : { ...prev, [nextMode]: true }));
    try { window.localStorage.setItem(MODE_STORAGE_KEY, nextMode); } catch {}
    try {
      const url = new URL(window.location.href);
      if (nextMode === 'yamabiko') url.searchParams.set('mode', 'yamabiko');
      else url.searchParams.delete('mode');
      window.history.replaceState({}, '', url.toString());
    } catch {}
    if (nextMode === 'yamabiko' && !overview) refreshOverview(false);
  };

  const caddyCached = queryClient?.getQueryData?.(['nodeList']);
  const caddyCount = Array.isArray(caddyCached) ? caddyCached.length : null;
  const servers = overview?.servers || [];
  const nodes = overview?.nodes || [];
  const groups = overview?.groups || [];
  const routes = overview?.routes || [];
  const landings = overview?.landings || [];
  const defaultRouteIds = overview?.default_route_ids || [];
  const selfStealSites = overview?.self_steal_sites || [];

  const serversById = React.useMemo(() => new Map(servers.map((s) => [Number(s.id), s])), [servers]);
  const groupsById = React.useMemo(() => new Map(groups.map((g) => [Number(g.id), g])), [groups]);
  const landingsById = React.useMemo(() => new Map(landings.map((l) => [Number(l.id), l])), [landings]);
  const routesById = React.useMemo(() => new Map(routes.map((r) => [Number(r.id), r])), [routes]);

  const onlineServerCount = servers.filter((s) => s.enabled && s.ws_online).length;
  const enabledServerCount = servers.filter((s) => s.enabled).length;
  const offlineServers = servers.filter((s) => s.enabled && !s.ws_online);
  const enabledNodeCount = nodes.filter((n) => n.enabled).length;

  const filteredNodes = React.useMemo(
    () => filterYamabikoNodes(nodes, serversById, { query, serverId: serverFilter, mode: modeFilter, groupId: groupFilter }),
    [nodes, serversById, query, serverFilter, modeFilter, groupFilter]
  );

  const handleToggle = async (node) => {
    setBusyId(`toggle-${node.id}`);
    try {
      const nextEnabled = !node.enabled;
      const res = await post(`${API}/nodes/toggle`, { id: Number(node.id), enabled: nextEnabled }, OPTS);
      const rev = res?.wanted_rev ?? res?.data?.wanted_rev;
      toast?.success?.(`${node.name} 已${nextEnabled ? '启用' : '停用'}${rev ? ` · WS 同步 rev ${rev}` : ''}`);
      await refreshOverview(true);
      scheduleAckRefresh();
    } catch (err) {
      toast?.error?.(errMsg(err));
    } finally {
      setBusyId(null);
    }
  };

  const handleSyncOne = async (node) => {
    setBusyId(`sync-${node.id}`);
    try {
      const res = await post(`${API}/servers/sync`, { id: Number(node.server_id) }, OPTS);
      const rev = res?.wanted_revs?.[node.server_id] ?? res?.data?.wanted_revs?.[node.server_id];
      toast?.success?.(`已向 ${node.server_name || '服务器#' + node.server_id} 推送同步${rev ? ` (rev ${rev})` : ''}`);
      await refreshOverview(true);
      scheduleAckRefresh();
    } catch (err) {
      toast?.error?.(errMsg(err));
    } finally {
      setBusyId(null);
    }
  };

  const handleSyncAll = async () => {
    setSyncingAll(true);
    try {
      const res = await post(`${API}/servers/sync`, { all: true }, OPTS);
      const count = (res?.synced_ids ?? res?.data?.synced_ids ?? []).length;
      toast?.success?.(`已向 ${count} 台启用服务端推送 WS 同步`);
      await refreshOverview(true);
      scheduleAckRefresh();
    } catch (err) {
      toast?.error?.(errMsg(err));
    } finally {
      setSyncingAll(false);
    }
  };

  const handleDelete = async (node) => {
    if (!window.confirm(`确定删除 Yamabiko 节点「${node.name}」(#${node.id}) 吗？`)) return;
    setBusyId(`del-${node.id}`);
    try {
      await post(`${API}/nodes/delete`, { id: Number(node.id) }, OPTS);
      toast?.success?.(`已删除节点 ${node.name}`);
      invalidateMachineOverviewCache();
      await refreshOverview(true);
    } catch (err) {
      toast?.error?.(errMsg(err));
    } finally {
      setBusyId(null);
    }
  };

  return h(React.Fragment, null,
    h('div', { className: 'mb-3 flex flex-col gap-1.5' },
      h('div', { className: 'flex flex-wrap items-center gap-4' },
        h('h2', { className: 'text-2xl font-bold tracking-tight' }, t('manage.title')),
        h('div', { className: 'onenew-un-switcher', role: 'tablist', 'aria-label': '节点核心切换' },
          h('button', {
            type: 'button',
            role: 'tab',
            'aria-selected': mode === 'caddy',
            className: `onenew-un-switch-btn${mode === 'caddy' ? ' is-active' : ''}`,
            onClick: () => switchMode('caddy'),
          },
            h('span', { className: 'onenew-un-switch-dot is-caddy' }),
            h('span', null, 'Caddy'),
            caddyCount != null && h('span', { className: 'onenew-un-switch-count' }, String(caddyCount))
          ),
          h('button', {
            type: 'button',
            role: 'tab',
            'aria-selected': mode === 'yamabiko',
            className: `onenew-un-switch-btn${mode === 'yamabiko' ? ' is-active' : ''}`,
            onClick: () => switchMode('yamabiko'),
          },
            h('span', { className: 'onenew-un-switch-dot is-ymbk' }),
            h('span', null, 'Yamabiko'),
            overview && h('span', { className: 'onenew-un-switch-count' }, String(nodes.length))
          )
        )
      ),
      h('p', { className: 'text-muted-foreground' }, t('manage.description'))
    ),

    h('div', { className: '-mx-4 flex-1 overflow-auto px-4 py-1 lg:flex-row lg:space-x-12 lg:space-y-0' },
      // Keep CaddyTable mounted once visited for instant 0ms switching.
      visited.caddy && h('div', { style: { display: mode === 'caddy' ? undefined : 'none' } },
        h(CaddyTable, null)
      ),

      visited.yamabiko && h('div', { className: 'onenew-un-panel', style: { display: mode === 'yamabiko' ? undefined : 'none' } },
        // Toolbar Row
        h('div', { className: 'onenew-un-toolbar' },
          h('button', {
            type: 'button',
            className: 'onenew-ymbk-btn primary',
            onClick: () => setEditorDraft(createDraft(servers, nodes, defaultRouteIds)),
            disabled: !servers.length,
          }, '+ 添加节点'),
          h(LandingLibraryButton, { react: React, get, post }),
          h('button', {
            type: 'button',
            className: 'onenew-ymbk-btn',
            onClick: handleSyncAll,
            disabled: syncingAll || !servers.length,
          }, syncingAll ? '推送中...' : '批量 WS 同步'),
          h('button', {
            type: 'button',
            className: 'onenew-ymbk-btn',
            onClick: () => refreshOverview(false),
            disabled: loading,
          }, loading ? '刷新中...' : '刷新'),
          h(Link, { to: '/yamabiko', className: 'onenew-ymbk-btn onenew-un-link-btn' }, '服务器 / 完整管理 →')
        ),

        // Live Status Strip
        h('div', { className: 'onenew-un-status-strip' },
          h('span', { className: `onenew-un-pill is-${onlineServerCount === enabledServerCount && enabledServerCount > 0 ? 'ok' : offlineServers.length ? 'warn' : 'muted'}` },
            `WS 在线 ${onlineServerCount}/${enabledServerCount} 服务端`
          ),
          h('span', { className: 'onenew-un-strip-sep' }, '·'),
          h('span', null, `共 ${nodes.length} 个节点（启用 ${enabledNodeCount}）`),
          h('span', { className: 'onenew-un-strip-sep' }, '·'),
          h('span', null, '单进程上限 250 Peers'),
          offlineServers.length > 0 && h('span', { className: 'onenew-un-offline-warn' },
            `离线服务端：${offlineServers.map((s) => s.name).join('、')}`
          )
        ),

        // Filter Row
        h('div', { className: 'onenew-un-filters' },
          h('input', {
            type: 'search',
            className: 'onenew-un-search',
            placeholder: '搜索节点名称、地址、服务器、伪装域名...',
            value: query,
            onChange: (e) => setQuery(e.target.value),
          }),
          h('select', { value: serverFilter, onChange: (e) => setServerFilter(e.target.value) },
            h('option', { value: '' }, '全部服务器'),
            ...servers.map((s) => h('option', { key: s.id, value: s.id }, `${s.name}${s.ws_online ? '' : ' [离线]'}`))
          ),
          h('select', { value: modeFilter, onChange: (e) => setModeFilter(e.target.value) },
            h('option', { value: '' }, '全部模式'),
            h('option', { value: 'udp' }, 'UDP + QUIC'),
            h('option', { value: 'faketcp' }, 'FakeTCP'),
            h('option', { value: 'alias' }, '复用别名')
          ),
          h('select', { value: groupFilter, onChange: (e) => setGroupFilter(e.target.value) },
            h('option', { value: '' }, '全部权限组'),
            ...groups.map((g) => h('option', { key: g.id, value: g.id }, g.name))
          )
        ),

        loadErr && h('div', { className: 'onenew-un-alert is-err', role: 'alert' }, loadErr),

        // Native-style Table
        h('div', { className: 'onenew-un-table-wrap' },
          h('table', { className: 'onenew-un-table' },
            h('thead', null,
              h('tr', null,
                h('th', null, '节点ID'),
                h('th', null, '节点状态'),
                h('th', null, '显隐'),
                h('th', null, '节点'),
                h('th', null, '部署服务器'),
                h('th', null, '地址与端口'),
                h('th', null, '在线 / 上限'),
                h('th', null, '协议 / 伪装'),
                h('th', null, '权限组'),
                h('th', { style: { textAlign: 'right' } }, '操作')
              )
            ),
            h('tbody', null,
              !filteredNodes.length
                ? h('tr', null,
                    h('td', { colSpan: 10, className: 'onenew-un-empty' },
                      loading ? '正在加载 Yamabiko 节点...' : (nodes.length ? '没有匹配筛选条件的节点' : '暂无 Yamabiko 节点，点击「+ 添加节点」创建第一个。')
                    )
                  )
                : filteredNodes.map((n) => {
                    const srv = serversById.get(Number(n.server_id));
                    const st = nodeStatusMeta(n, srv);
                    const srvOnline = srv ? !!srv.ws_online : !!n.server_ws_online;
                    const loadTone = peerLoadTone(n.configured_peer_count, n.peer_limit || 250);
                    const host = n.server_host || srv?.host || '—';
                    const isFakeTcp = String(n.ymbk_transport || '').startsWith('faketcp');
                    const portLabel = isFakeTcp
                      ? `${host}:${n.tcp_listen_port || '自动'}`
                      : `${host}:${n.udp_port_start || '?'}-${n.udp_port_end || '?'}`;
                    const landingName = n.landing_enabled && n.landing_id ? (landingsById.get(Number(n.landing_id))?.name || `落地#${n.landing_id}`) : '';
                    const backupActive = n.landing_health?.active === 'backup';
                    const routeCount = Array.isArray(n.route_ids) ? n.route_ids.length : 0;
                    const routeTitles = (Array.isArray(n.route_ids) ? n.route_ids : []).map((rid) => routesById.get(Number(rid))?.remarks || `#${rid}`).join('、');
                    return h('tr', { key: n.id, className: n.enabled ? '' : 'is-disabled' },
                      h('td', null,
                        h('div', { className: 'onenew-un-id-cell' },
                          h('span', { className: 'onenew-un-id-pill' }, `#${n.id}`),
                          n.alias_of && h('span', { className: 'onenew-un-sub-tag' }, `别名→#${n.alias_of}`)
                        )
                      ),
                      h('td', null,
                        h('div', { className: 'onenew-un-stack' },
                          h('span', { className: `onenew-ymbk-badge ${st.tone}` }, st.label),
                          backupActive && h('span', { className: 'onenew-ymbk-badge warn' }, '已切备用落地')
                        )
                      ),
                      h('td', null,
                        h('button', {
                          type: 'button',
                          role: 'switch',
                          'aria-checked': !!n.enabled,
                          'aria-label': n.enabled ? '停用节点' : '启用节点',
                          className: `onenew-un-switch${n.enabled ? ' is-on' : ''}`,
                          disabled: busyId === `toggle-${n.id}`,
                          onClick: () => handleToggle(n),
                        }, h('span', { className: 'onenew-un-switch-thumb' }))
                      ),
                      h('td', null,
                        h('div', { className: 'onenew-un-stack' },
                          h('button', {
                            type: 'button',
                            className: 'onenew-un-node-name',
                            onClick: () => setEditorDraft(nodeToDraft(n)),
                          },
                            h('span', { className: `onenew-un-status-dot is-${n.enabled && srvOnline ? 'ok' : n.enabled ? 'err' : 'muted'}` }),
                            h('span', null, n.name)
                          ),
                          (landingName || routeCount > 0) && h('div', { className: 'onenew-un-tags' },
                            landingName && h('span', { className: 'onenew-un-tag is-blue' }, `落地: ${landingName}`),
                            routeCount > 0 && h('span', { className: 'onenew-un-tag', title: routeTitles }, `路由 ${routeCount}组`)
                          )
                        )
                      ),
                      h('td', null,
                        h('div', { className: 'onenew-un-stack' },
                          h('div', { className: 'onenew-un-inline' },
                            h('span', { className: `onenew-un-status-dot is-${srvOnline ? 'ok' : 'err'}` }),
                            h('span', { className: 'onenew-un-srv-name' }, n.server_name || srv?.name || `#${n.server_id}`)
                          ),
                          h('div', { className: 'onenew-un-tags' },
                            h('span', { className: `onenew-un-tag is-${srvOnline ? 'ok' : 'err'}` }, srvOnline ? '在线' : '离线'),
                            (n.server_machine_id || srv?.machine_id) && h('span', { className: 'onenew-un-tag' }, `统一机#${n.server_machine_id || srv?.machine_id}`)
                          )
                        )
                      ),
                      h('td', null,
                        h('div', { className: 'onenew-un-stack' },
                          h('span', { className: 'onenew-un-mono' }, portLabel),
                          h('div', { className: 'onenew-un-tags' },
                            n.ip_prefer && h('span', { className: 'onenew-un-tag' }, n.ip_prefer === 'v4' ? 'prefer_ipv4' : 'prefer_ipv6'),
                            n.server_last_sync_ms != null && h('span', { className: 'onenew-un-muted-xs' }, `${n.server_last_sync_ms}ms`)
                          )
                        )
                      ),
                      h('td', null,
                        h('span', {
                          className: `onenew-ymbk-badge ${loadTone}`,
                          title: n.online_updated_at ? `最近上报：${formatDateTimeInput(n.online_updated_at)}` : '暂未收到实时在线上报',
                        }, `在线 ${n.online_peer_count != null ? n.online_peer_count : '-'} · ${n.configured_peer_count ?? 0}/${n.peer_limit || 250}`)
                      ),
                      h('td', null,
                        n.alias_of
                          ? h('span', { className: 'onenew-un-tag' }, `复用 ${n.alias_target_name || '#' + n.alias_of}`)
                          : h('div', { className: 'onenew-un-stack' },
                              h('span', { className: 'onenew-un-mono' }, isFakeTcp ? 'FakeTCP' : `UDP · ${n.look_mode || 'quic'}`),
                              n.look_name && h('span', { className: 'onenew-un-muted-xs' }, n.look_name)
                            )
                      ),
                      h('td', null,
                        h('div', { className: 'onenew-un-tags' },
                          !(n.group_ids || []).length
                            ? h('span', { className: 'onenew-un-muted-xs' }, '未绑定')
                            : n.group_ids.map((gid) =>
                                h('span', { key: gid, className: 'onenew-un-tag' }, groupsById.get(Number(gid))?.name || `#${gid}`)
                              )
                        )
                      ),
                      h('td', { style: { textAlign: 'right' } },
                        h('div', { className: 'onenew-un-row-actions' },
                          h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setEditorDraft(nodeToDraft(n)) }, '编辑'),
                          h('button', {
                            type: 'button',
                            className: 'onenew-ymbk-btn sm',
                            disabled: busyId === `sync-${n.id}`,
                            onClick: () => handleSyncOne(n),
                          }, busyId === `sync-${n.id}` ? '...' : '同步'),
                          !n.alias_of && h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setInstallNode(n) }, '命令'),
                          h('button', {
                            type: 'button',
                            className: 'onenew-ymbk-btn sm onenew-un-btn-danger',
                            disabled: busyId === `del-${n.id}`,
                            onClick: () => handleDelete(n),
                          }, '删除')
                        )
                      )
                    );
                  })
            )
          )
        )
      )
    ),

    editorDraft && h(NodeEditorModal, {
      react: React,
      get,
      post,
      toast,
      initialDraft: editorDraft,
      servers,
      nodes,
      groups,
      routes,
      landings,
      selfStealSites,
      onClose: () => setEditorDraft(null),
      onSaved: () => {
        setEditorDraft(null);
        refreshOverview(true);
        scheduleAckRefresh();
      },
    }),

    installNode && h(InstallCmdModal, {
      react: React,
      get,
      toast,
      node: installNode,
      onClose: () => setInstallNode(null),
    })
  );
}

export function buildCombinedCommandClient(caddyCommand, ymbkCommand) {
  const strip = (cmd) => String(cmd || '')
    .trim()
    .replace(/^unset\s+HISTFILE\s*;\s*/i, '')
    .replace(/^[;\s]+|[;\s]+$/g, '');
  const c = strip(caddyCommand);
  const y = strip(ymbkCommand);
  if (!y) return '';
  if (!c) return ` unset HISTFILE; ${y}`;
  return ` unset HISTFILE; { ${c}; } && { ${y}; }`;
}

export function MachineUnifiedInstall({ react: React, get, post, toast, machineId, caddyCommand, loading }) {
  const h = React.createElement;
  const [data, setData] = React.useState(null);
  const [fetching, setFetching] = React.useState(false);
  const [err, setErr] = React.useState('');
  const [hostInput, setHostInput] = React.useState('');
  const [editingHost, setEditingHost] = React.useState(false);
  const [enabling, setEnabling] = React.useState(false);
  const [copiedKey, setCopiedKey] = React.useState('');
  const copyTimerRef = React.useRef(null);

  React.useEffect(() => () => {
    if (copyTimerRef.current) clearTimeout(copyTimerRef.current);
  }, []);

  React.useEffect(() => {
    if (!machineId) {
      setData(null);
      return undefined;
    }
    let active = true;
    setFetching(true);
    setErr('');
    get(`${API}/machine/${Number(machineId)}/deploy-commands`, OPTS)
      .then((res) => {
        if (!active) return;
        const body = res?.data ?? res;
        setData(body);
        setHostInput(body?.suggested_host || body?.server?.host || '');
      })
      .catch((e) => {
        if (active) setErr(errMsg(e));
      })
      .finally(() => {
        if (active) setFetching(false);
      });
    return () => { active = false; };
  }, [get, machineId]);

  if (!machineId) return null;

  const copy = async (key, text, label) => {
    if (!text) return;
    try {
      await copyText(text);
      setCopiedKey(key);
      if (copyTimerRef.current) clearTimeout(copyTimerRef.current);
      copyTimerRef.current = setTimeout(() => setCopiedKey(''), 2000);
      toast?.success?.(`已复制${label}`);
    } catch {
      toast?.error?.('复制失败，请手动复制');
    }
  };

  const handleEnable = async (e) => {
    e?.preventDefault?.();
    const host = String(hostInput || '').trim();
    if (!host) {
      setErr('请填写 VPS 公网 IP 或域名');
      return;
    }
    setEnabling(true);
    setErr('');
    try {
      const res = await post(`${API}/machine/${Number(machineId)}/enable`, { host }, OPTS);
      const body = res?.data ?? res;
      setData(body);
      setHostInput(body?.suggested_host || body?.server?.host || host);
      setEditingHost(false);
      invalidateMachineOverviewCache();
      toast?.success?.(data?.linked ? '已更新 Yamabiko 公网地址并刷新命令' : '已启用 Yamabiko 并生成双装命令');
    } catch (error) {
      setErr(errMsg(error));
    } finally {
      setEnabling(false);
    }
  };

  const ymbkCmd = data?.yamabiko_install_command || '';
  const combinedCmd = (data?.combined_install_command && String(data.combined_install_command).includes('} && {'))
    ? data.combined_install_command
    : buildCombinedCommandClient(caddyCommand || data?.caddy_install_command || '', ymbkCmd);
  const caddyUninstall = data?.caddy_uninstall_command || '';
  const ymbkUninstall = data?.yamabiko_uninstall_command || '';
  const linked = !!data?.linked;

  return h('section', { className: 'onenew-un-deploy', 'aria-label': 'Caddy 与 Yamabiko 一键双装与分别卸载' },
    h('div', { className: 'onenew-un-deploy-head' },
      h('div', null,
        h('h3', { className: 'onenew-un-deploy-title' }, '一套命令同时安装（Caddy + Yamabiko）与分别卸载'),
        h('p', { className: 'onenew-un-deploy-sub' }, '底层保持两个独立进程互不拖累，但可一次粘贴同时装好，也可按需分别卸载。')
      ),
      linked && data?.server && h('span', { className: `onenew-ymbk-badge ${data.server.ws_online ? 'ok' : 'warn'}` },
        data.server.ws_online ? `Yamabiko 在线 (#${data.server.id})` : `Yamabiko 待接入 (#${data.server.id})`
      )
    ),

    err && h('div', { className: 'onenew-un-alert is-err', role: 'alert' }, err),

    (fetching || loading) && !data
      ? h('div', { className: 'onenew-ymbk-note' }, '正在生成统一部署与卸载命令...')
      : h(React.Fragment, null,
          linked
            ? h('div', { className: 'onenew-un-deploy-cards' },
                h('div', { className: 'onenew-un-deploy-card is-accent' },
                  h('div', { className: 'onenew-un-deploy-card-top' },
                    h('strong', null, '1. 一套命令同时安装 Caddy + Yamabiko'),
                    h('button', {
                      type: 'button',
                      className: 'onenew-ymbk-btn sm primary',
                      disabled: !combinedCmd,
                      onClick: () => copy('combined', combinedCmd, '双装命令'),
                    }, copiedKey === 'combined' ? '已复制' : '复制双装命令')
                  ),
                  h('code', { className: 'onenew-un-deploy-code is-dark' }, combinedCmd || '暂无命令')
                ),
                h('div', { className: 'onenew-un-deploy-card' },
                  h('div', { className: 'onenew-un-deploy-card-top' },
                    h('strong', null, `2. 仅安装 / 重装 Yamabiko (Tsubasa)${data?.server?.host ? ` · ${data.server.host}` : ''}`),
                    h('div', { className: 'onenew-ymbk-actions' },
                      h('button', {
                        type: 'button',
                        className: 'onenew-ymbk-btn sm',
                        onClick: () => setEditingHost((v) => !v),
                      }, editingHost ? '收起' : '修改公网地址'),
                      h('button', {
                        type: 'button',
                        className: 'onenew-ymbk-btn sm',
                        disabled: !ymbkCmd,
                        onClick: () => copy('ymbk', ymbkCmd, 'Yamabiko 安装命令'),
                      }, copiedKey === 'ymbk' ? '已复制' : '复制 Yamabiko 命令')
                    )
                  ),
                  editingHost && h('form', { className: 'onenew-un-enable-row', onSubmit: handleEnable },
                    h('input', {
                      type: 'text',
                      placeholder: 'VPS 公网 IP 或域名',
                      value: hostInput,
                      onChange: (e) => setHostInput(e.target.value),
                    }),
                    h('button', { type: 'submit', className: 'onenew-ymbk-btn sm primary', disabled: enabling }, enabling ? '更新中...' : '保存地址')
                  ),
                  h('code', { className: 'onenew-un-deploy-code' }, ymbkCmd || '暂无命令')
                )
              )
            : h('form', { className: 'onenew-un-deploy-card is-accent', onSubmit: handleEnable },
                h('div', { className: 'onenew-un-deploy-card-top' },
                  h('strong', null, '启用 Yamabiko (Tsubasa) 并生成双装命令')
                ),
                h('p', { className: 'onenew-un-deploy-note' }, '填写该 VPS 的公网 IP 或域名，自动创建并关联 Yamabiko 服务端，生成一条同时安装 Caddy 与 Yamabiko 的命令。'),
                h('div', { className: 'onenew-un-enable-row' },
                  h('input', {
                    type: 'text',
                    placeholder: 'VPS 公网 IP 或域名，例如 203.0.113.10',
                    value: hostInput,
                    onChange: (e) => setHostInput(e.target.value),
                  }),
                  h('button', { type: 'submit', className: 'onenew-ymbk-btn sm primary', disabled: enabling }, enabling ? '生成中...' : '一键启用并生成双装命令')
                )
              ),

          h('div', { className: 'onenew-un-deploy-card' },
            h('div', { className: 'onenew-un-deploy-card-top' },
              h('strong', null, '分别卸载命令（互不影响）'),
              h('span', { className: 'onenew-un-muted-xs' }, '两条卸载命令完全隔离，各删各的服务')
            ),
            h('div', { className: 'onenew-un-uninstall-grid' },
              h('div', { className: 'onenew-un-uninstall-item' },
                h('div', { className: 'onenew-un-deploy-card-top' },
                  h('span', { className: 'onenew-un-uninstall-label' }, '卸载 Caddy (onenew-node)'),
                  h('button', {
                    type: 'button',
                    className: 'onenew-ymbk-btn sm onenew-un-btn-danger',
                    disabled: !caddyUninstall,
                    onClick: () => copy('un-caddy', caddyUninstall, '卸载 Caddy 命令'),
                  }, copiedKey === 'un-caddy' ? '已复制' : '复制卸载 Caddy')
                ),
                h('code', { className: 'onenew-un-deploy-code is-compact' }, caddyUninstall || '加载中...')
              ),
              h('div', { className: 'onenew-un-uninstall-item' },
                h('div', { className: 'onenew-un-deploy-card-top' },
                  h('span', { className: 'onenew-un-uninstall-label' }, '卸载 Yamabiko (tsubasa-tun + ymbk-meter)'),
                  h('button', {
                    type: 'button',
                    className: 'onenew-ymbk-btn sm onenew-un-btn-danger',
                    disabled: !ymbkUninstall,
                    onClick: () => copy('un-ymbk', ymbkUninstall, '卸载 Yamabiko 命令'),
                  }, copiedKey === 'un-ymbk' ? '已复制' : '复制卸载 Yamabiko')
                ),
                h('code', { className: 'onenew-un-deploy-code is-compact' }, ymbkUninstall || '加载中...')
              )
            )
          )
        )
  );
}
