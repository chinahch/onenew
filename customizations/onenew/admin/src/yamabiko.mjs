import { formatDateTimeInput, parseDateTimeInput } from './datetime-input.mjs';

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

function groupUserStatus(u) {
  if (u.status === 'banned') return { label: '已封禁', tone: 'err' };
  if (u.status === 'expired') return { label: '已过期', tone: 'err' };
  if (u.status === 'over_quota') return { label: '流量用尽', tone: 'warn' };
  if (!u.expires_at) return { label: '永久', tone: 'ok' };
  const leftSec = u.expires_at - Math.floor(Date.now() / 1000);
  if (leftSec <= 3 * 86400) return { label: '即将到期', tone: 'warn' };
  return { label: '正常', tone: 'ok' };
}

const formatBytes = b => {
  const n = Number(b || 0);
  if (n < 1024) return `${n} B`;
  if (n < 1048576) return `${(n / 1024).toFixed(1)} KB`;
  if (n < 1073741824) return `${(n / 1048576).toFixed(1)} MB`;
  return `${(n / 1073741824).toFixed(2)} GB`;
};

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

  React.useEffect(() => {
    const handler = user => {
      setTarget(user);
      setInfo(null);
      setErr('');
      setLoading(true);
      get(`${API}/user/${Number(user.id)}/links`, { baseURL: '/' })
        .then(res => setInfo(res))
        .catch(e => setErr(e?.message || '获取 Yamabiko / KCP-TCP 链接失败'))
        .finally(() => setLoading(false));
    };
    subModalListeners.add(handler);
    return () => subModalListeners.delete(handler);
  }, [get]);

  if (!target) return null;

  const copy = async (text, label) => {
    try {
      await copyText(text);
      toast?.success ? toast.success(`已复制${label}`) : null;
    } catch {
      toast?.error ? toast.error('复制失败') : null;
    }
  };

  const formalUrl = target.subscribe_url || info?.user?.subscribe_url || '';
  const servers = info?.servers || [];
  const uStatus = info?.user ? groupUserStatus(info.user) : null;

  return h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setTarget(null) },
    h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
      h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px' } },
        h('h3', null, `复制订阅与隧道链接 · ${target.email}`),
        uStatus && h('span', { className: `onenew-ymbk-badge ${uStatus.tone}` }, uStatus.label)
      ),
      h('div', { className: 'onenew-ymbk-field' },
        h('strong', null, '正式项目订阅链接（Clash / v2rayN / 小火箭）'),
        h('pre', { className: 'onenew-ymbk-code' }, formalUrl || '暂无订阅链接'),
        h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', disabled: !formalUrl, onClick: () => copy(formalUrl, '正式订阅链接') }, '复制正式订阅链接')
        )
      ),
      h('div', { style: { borderTop: '1px solid rgba(148,163,184,0.28)', paddingTop: '10px', display: 'flex', flexDirection: 'column', gap: '10px' } },
        h('strong', { style: { fontSize: '13px' } }, 'Yamabiko / kcp-over-tcp 链接'),
        loading && h('div', { className: 'onenew-ymbk-note' }, '加载中...'),
        err && h('p', { className: 'onenew-ymbk-err' }, err),
        !loading && !err && !servers.length && h('div', { className: 'onenew-ymbk-note' }, '该用户所在权限组尚未绑定任何启用的 Yamabiko 节点。请到左侧「Yamabiko」→ 编辑节点 → 勾选对应权限组。'),
        servers.map(s =>
          h('div', { key: s.server_id, className: 'onenew-ymbk-card', style: { padding: '12px', display: 'flex', flexDirection: 'column', gap: '8px' } },
            h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center' } },
              h('strong', null, s.server_name),
              h('span', { className: 'onenew-ymbk-meta' }, s.host)
            ),
            h('div', { className: 'onenew-ymbk-actions' },
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => copy(s.yamabiko.ps_command, 'Yamabiko 安装命令') }, '复制 Yamabiko 安装命令'),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(s.yamabiko.socks_link, 'Yamabiko SOCKS 链接') }, '复制 SOCKS 链接'),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(s.yamabiko.toml, 'yamabiko.toml') }, '复制 .toml')
            ),
            h('div', { className: 'onenew-ymbk-actions' },
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(s.kcp.client_command, 'KCP-TCP 安装命令') }, '复制 KCP-TCP 安装命令'),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => copy(s.kcp.socks_link, 'KCP-TCP SOCKS 链接') }, '复制 KCP SOCKS 链接')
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

const emptyServer = () => ({
  id: null,
  name: '',
  host: '',
  udp_port_start: 15300,
  udp_port_end: 15331,
  tcp_listen_port: 443,
  look_mode: 'quic',
  look_site: 'www.cloudflare.com:443',
  look_name: 'www.cloudflare.com',
  tun_addr: '10.9.0.1/24',
  hop_interval: '10m',
  paths: 4,
  streams_tcp: true,
  group_ids: [],
  kcp_port: 40443,
  kcp_ipv4: '',
  kcp_sni: 'www.microsoft.com',
  kcp_local_port: 1083,
  kcp_bandwidth_mbps: 250,
  kcp_auto_fec: false,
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

  const [serverModal, setServerModal] = React.useState(null);
  const [peerModal, setPeerModal] = React.useState(null);
  const [cmdModal, setCmdModal] = React.useState(null);
  const [kcpModal, setKcpModal] = React.useState(null);
  const [exportModal, setExportModal] = React.useState(null);
  const [showSettings, setShowSettings] = React.useState(false);
  const [clientUrlDraft, setClientUrlDraft] = React.useState('');
  const [busy, setBusy] = React.useState(false);

  const load = React.useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await get(`${API}/overview`, { baseURL: '/' });
      setData(res || { servers: [], peers: [], settings: {} });
      setClientUrlDraft(res?.settings?.client_download_url || '');
      const list = res?.servers || [];
      setSelectedServerId(prev => {
        if (prev && list.some(s => s.id === prev)) return prev;
        return list.length ? list[0].id : null;
      });
    } catch (e) {
      setError(e?.message || '加载 Yamabiko 数据失败');
    } finally {
      setLoading(false);
    }
  }, [get]);

  React.useEffect(() => {
    load();
  }, [load]);

  const flash = msg => {
    setNotice(msg);
    setTimeout(() => setNotice(cur => (cur === msg ? '' : cur)), 2500);
  };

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
  const boundUsers = selectedServer
    ? ((data.group_users || {})[String(selectedServer.id)] || [])
    : [];
  const allGroups = data.groups || [];
  const groupNameMap = Object.fromEntries(allGroups.map(g => [g.id, g.name]));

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

  const openKcpExport = async server => {
    try {
      const res = await get(`${API}/servers/${server.id}/kcp-export`, { baseURL: '/' });
      setKcpModal(res);
    } catch (err) {
      setError(err?.message || '获取 KCP-TCP 安装信息失败');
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
      flash('子账号已保存，VPS 将在 5 分钟内自动同步');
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

  const openBoundUserExport = async (serverId, userId) => {
    try {
      const res = await get(`${API}/servers/${serverId}/users/${userId}/export`, { baseURL: '/' });
      setExportModal(res);
    } catch (err) {
      setError(err?.message || '导出用户配置失败');
    }
  };

  return h('div', { className: 'onenew-ymbk' },
    h('div', { className: 'onenew-ymbk-header' },
      h('div', null,
        h('h1', { className: 'onenew-ymbk-title' }, 'Yamabiko 隧道管理'),
        h('p', { className: 'onenew-ymbk-sub' }, '自用 Tsubasa / Yamabiko 多用户到期同步管理，独立于普通机场订阅。')
      ),
      h('div', { className: 'onenew-ymbk-actions' },
        h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setShowSettings(v => !v) }, '客户端直链设置'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: load, disabled: loading }, '刷新'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn primary', onClick: () => setServerModal(emptyServer()) }, '新建节点')
      )
    ),

    error && h('p', { className: 'onenew-ymbk-err', role: 'alert' }, error),
    notice && h('div', { className: 'onenew-ymbk-badge ok' }, notice),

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
          ? h('div', { className: 'onenew-ymbk-note' }, '还没有 Yamabiko 节点。点击右上角「新建节点」添加一台 VPS，首次复制接入命令执行后即可全自动同步。')
          : h('div', { className: 'onenew-ymbk-servers' },
              (data.servers || []).map(server =>
                h('div', {
                  key: server.id,
                  className: `onenew-ymbk-server${server.id === selectedServerId ? ' is-active' : ''}`,
                  onClick: () => setSelectedServerId(server.id),
                },
                  h('div', { className: 'onenew-ymbk-server-top' },
                    h('span', { className: 'onenew-ymbk-server-name' }, server.name),
                    h('span', { className: `onenew-ymbk-badge ${server.enabled ? 'ok' : 'muted'}` }, server.enabled ? '启用中' : '已停用')
                  ),
                  h('div', { className: 'onenew-ymbk-meta' }, `${server.host} · UDP ${server.udp_port_start}-${server.udp_port_end}${server.tcp_listen_port ? ` · TCP :${server.tcp_listen_port}` : ''}`),
                  h('div', { className: 'onenew-ymbk-meta' }, `伪装: ${server.look_mode}${server.hop_interval ? ` · hop=${server.hop_interval}` : ''} · 同步: ${formatRelativeOrTime(server.last_sync_at)} (${server.last_peer_count} 有效)`),
                  (server.group_ids || []).length > 0 && h('div', { className: 'onenew-ymbk-note' }, `绑定权限组: ${(server.group_ids || []).map(id => groupNameMap[id] || `#${id}`).join('、')}`),
                  h('div', { className: 'onenew-ymbk-actions', onClick: e => e.stopPropagation() },
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => openServerInstall(server) }, '接入命令'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => openKcpExport(server) }, 'KCP-TCP'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => setServerModal({ ...server, tcp_listen_port: server.tcp_listen_port ?? '' }) }, '编辑'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => rotateServerToken(server) }, '轮换 Token'),
                    h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => deleteServer(server) }, '删除')
                  )
                )
              )
            )
    ),

    selectedServer && h('div', { className: 'onenew-ymbk-card' },
      h('div', { className: 'onenew-ymbk-header', style: { marginBottom: '12px' } },
        h('div', null,
          h('strong', null, `${selectedServer.name} · 绑定权限组用户（全部含已过期）`),
          h('p', { className: 'onenew-ymbk-sub' }, '直接跟随「用户管理」的到期时间、封禁状态与流量上限；VPS 仅同步有效用户，用户续费后自动恢复。')
        )
      ),
      !(selectedServer.group_ids || []).length
        ? h('div', { className: 'onenew-ymbk-note' }, '尚未绑定权限组。点击该节点卡片上的「编辑」勾选权限组即可自动引入用户。')
        : !boundUsers.length
          ? h('div', { className: 'onenew-ymbk-note' }, '已绑定的权限组内暂时没有用户。')
          : h('div', { className: 'onenew-ymbk-table-wrap' },
              h('table', { className: 'onenew-ymbk-table' },
                h('thead', null,
                  h('tr', null,
                    h('th', null, '用户邮箱 / 标识'),
                    h('th', null, '状态'),
                    h('th', null, '权限组'),
                    h('th', null, '已用 / 总流量'),
                    h('th', null, '到期时间'),
                    h('th', null, '操作')
                  )
                ),
                h('tbody', null,
                  boundUsers.map(u => {
                    const st = groupUserStatus(u);
                    return h('tr', { key: u.id },
                      h('td', null,
                        h('div', { style: { fontWeight: 600 } }, u.email),
                        h('div', { className: 'onenew-ymbk-meta' }, u.peer_name)
                      ),
                      h('td', null, h('span', { className: `onenew-ymbk-badge ${st.tone}` }, st.label)),
                      h('td', { className: 'onenew-ymbk-note' }, groupNameMap[u.group_id] || `#${u.group_id}`),
                      h('td', { className: 'onenew-ymbk-meta' }, `${formatBytes(u.used_bytes)} / ${formatBytes(u.transfer_enable)}`),
                      h('td', { className: 'onenew-ymbk-meta' }, u.expires_at ? formatDateTimeInput(u.expires_at) : '永久'),
                      h('td', null,
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => openBoundUserExport(selectedServer.id, u.id) }, '配置 / 命令')
                      )
                    );
                  })
                )
              )
            )
    ),

    selectedServer && h('div', { className: 'onenew-ymbk-card' },
      h('div', { className: 'onenew-ymbk-header', style: { marginBottom: '12px' } },
        h('div', null,
          h('strong', null, `${selectedServer.name} · 子账号与到期管理`),
          h('p', { className: 'onenew-ymbk-sub' }, 'VPS 每 5 分钟自动拉取最新有效名单；到期或禁用后会在服务端强制踢出。')
        ),
        h('button', {
          type: 'button',
          className: 'onenew-ymbk-btn primary',
          onClick: () => setPeerModal(emptyPeer(selectedServer.id)),
        }, '新增子账号')
      ),
      !serverPeers.length
        ? h('div', { className: 'onenew-ymbk-note' }, '该节点还没有子账号，点击「新增子账号」创建一个。')
        : h('div', { className: 'onenew-ymbk-table-wrap' },
            h('table', { className: 'onenew-ymbk-table' },
              h('thead', null,
                h('tr', null,
                  h('th', null, '账号 / 备注'),
                  h('th', null, '状态'),
                  h('th', null, '虚拟 IP'),
                  h('th', null, '本地端口'),
                  h('th', null, '到期时间'),
                  h('th', null, '操作')
                )
              ),
              h('tbody', null,
                serverPeers.map(peer => {
                  const st = peerStatus(peer);
                  return h('tr', { key: peer.id },
                    h('td', null,
                      h('div', { style: { fontWeight: 600 } }, peer.name),
                      peer.label && h('div', { className: 'onenew-ymbk-note' }, peer.label)
                    ),
                    h('td', null, h('span', { className: `onenew-ymbk-badge ${st.tone}` }, st.label)),
                    h('td', { className: 'onenew-ymbk-meta' }, peer.tunnel_ip),
                    h('td', { className: 'onenew-ymbk-meta' }, `${peer.local_socks_port} / ${peer.local_control_port}`),
                    h('td', { className: 'onenew-ymbk-meta' }, peer.expires_at ? formatDateTimeInput(peer.expires_at) : '永久'),
                    h('td', null,
                      h('div', { className: 'onenew-ymbk-actions' },
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => openExport(peer) }, '配置 / 命令'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => renewPeer(peer, 30) }, '+30天'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => togglePeer(peer) }, peer.enabled ? '禁用' : '启用'),
                        h('button', {
                          type: 'button',
                          className: 'onenew-ymbk-btn sm',
                          onClick: () => setPeerModal({
                            id: peer.id,
                            server_id: peer.server_id,
                            name: peer.name,
                            label: peer.label || '',
                            tunnel_ip: peer.tunnel_ip || '',
                            local_socks_port: peer.local_socks_port,
                            local_control_port: peer.local_control_port,
                            expires_text: peer.expires_at ? formatDateTimeInput(peer.expires_at) : '',
                            enabled: peer.enabled,
                            remarks: peer.remarks || '',
                          }),
                        }, '编辑'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => rotatePeer(peer) }, '重置密码'),
                        h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => deletePeer(peer) }, '删除')
                      )
                    )
                  );
                })
              )
            )
          )
    ),

    serverModal && h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setServerModal(null) },
      h('form', { className: 'onenew-ymbk-modal', onSubmit: submitServer, onClick: e => e.stopPropagation() },
        h('h3', null, serverModal.id ? '编辑 Yamabiko 节点' : '新建 Yamabiko 节点'),
        h('div', { className: 'onenew-ymbk-grid' },
          h('label', { className: 'onenew-ymbk-field' }, '节点名称（仅用于标识）',
            h('input', { required: true, value: serverModal.name, onChange: e => setServerModal({ ...serverModal, name: e.target.value }), placeholder: 'VPS1' })),
          h('label', { className: 'onenew-ymbk-field' }, '入口地址（IPv4 / IPv6 / 域名）',
            h('input', { required: true, value: serverModal.host, onChange: e => setServerModal({ ...serverModal, host: e.target.value }), placeholder: '2401:2660:2:e3::a' })),
          h('label', { className: 'onenew-ymbk-field' }, 'UDP 起始端口',
            h('input', { required: true, type: 'number', value: serverModal.udp_port_start, onChange: e => setServerModal({ ...serverModal, udp_port_start: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'UDP 结束端口',
            h('input', { required: true, type: 'number', value: serverModal.udp_port_end, onChange: e => setServerModal({ ...serverModal, udp_port_end: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'TCP 回退端口（留空关闭）',
            h('input', { type: 'number', value: serverModal.tcp_listen_port ?? '', onChange: e => setServerModal({ ...serverModal, tcp_listen_port: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '伪装模式',
            h('select', { value: serverModal.look_mode, onChange: e => setServerModal({ ...serverModal, look_mode: e.target.value }) },
              h('option', { value: 'quic' }, 'QUIC 伪装 (-look quic)'),
              h('option', { value: 'obfs' }, '随机混淆 (-obfs)'))),
          h('label', { className: 'onenew-ymbk-field' }, '伪装回源站点 (-look-site)',
            h('input', { value: serverModal.look_site, onChange: e => setServerModal({ ...serverModal, look_site: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '客户端 SNI (look-name)',
            h('input', { value: serverModal.look_name, onChange: e => setServerModal({ ...serverModal, look_name: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '虚拟网卡地址 (-tun-addr)',
            h('input', { value: serverModal.tun_addr, onChange: e => setServerModal({ ...serverModal, tun_addr: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, '主动跳端口周期 (hop)',
            h('input', { value: serverModal.hop_interval, onChange: e => setServerModal({ ...serverModal, hop_interval: e.target.value }), placeholder: '10m（留空关闭）' })),
          h('label', { className: 'onenew-ymbk-field' }, '多路径数 (paths)',
            h('input', { type: 'number', min: 1, max: 8, value: serverModal.paths, onChange: e => setServerModal({ ...serverModal, paths: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'TCP 可靠流 (-streams)',
            h('select', { value: serverModal.streams_tcp ? '1' : '0', onChange: e => setServerModal({ ...serverModal, streams_tcp: e.target.value === '1' }) },
              h('option', { value: '1' }, '开启（延迟更低）'),
              h('option', { value: '0' }, '关闭（传统隧道模式）'))),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 监听端口 (Fake-TCP)',
            h('input', { type: 'number', value: serverModal.kcp_port ?? 40443, onChange: e => setServerModal({ ...serverModal, kcp_port: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP IPv4（入口为 IPv6 时可填）',
            h('input', { value: serverModal.kcp_ipv4 || '', onChange: e => setServerModal({ ...serverModal, kcp_ipv4: e.target.value }), placeholder: '留空自动使用入口/本机 IPv4' })),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 伪装 SNI',
            h('input', { value: serverModal.kcp_sni || 'www.microsoft.com', onChange: e => setServerModal({ ...serverModal, kcp_sni: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 本地 SOCKS5 端口',
            h('input', { type: 'number', value: serverModal.kcp_local_port ?? 1083, onChange: e => setServerModal({ ...serverModal, kcp_local_port: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP 带宽上限 (Mbps)',
            h('input', { type: 'number', value: serverModal.kcp_bandwidth_mbps ?? 250, onChange: e => setServerModal({ ...serverModal, kcp_bandwidth_mbps: e.target.value }) })),
          h('label', { className: 'onenew-ymbk-field' }, 'KCP-TCP auto_fec',
            h('select', { value: serverModal.kcp_auto_fec ? '1' : '0', onChange: e => setServerModal({ ...serverModal, kcp_auto_fec: e.target.value === '1' }) },
              h('option', { value: '0' }, '关闭（固定 10/3 纠错更稳）'),
              h('option', { value: '1' }, '开启（自适应纠错省流量）')))
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '绑定权限组（自动引入「用户管理」中对应权限组的全部用户，含过期）'),
          !allGroups.length
            ? h('span', { className: 'onenew-ymbk-note' }, '暂无权限组')
            : h('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '10px', marginTop: '4px' } },
                allGroups.map(g => {
                  const checked = (serverModal.group_ids || []).includes(g.id);
                  return h('label', { key: g.id, style: { display: 'inline-flex', alignItems: 'center', gap: '6px', cursor: 'pointer', fontSize: '13px' } },
                    h('input', {
                      type: 'checkbox',
                      style: { width: 'auto' },
                      checked,
                      onChange: e => {
                        const prev = serverModal.group_ids || [];
                        const next = e.target.checked
                          ? [...new Set([...prev, g.id])]
                          : prev.filter(id => id !== g.id);
                        setServerModal({ ...serverModal, group_ids: next });
                      },
                    }),
                    `${g.name} (#${g.id})`
                  );
                })
              )
        ),
        h('label', { className: 'onenew-ymbk-field' }, '备注',
          h('textarea', { rows: 2, value: serverModal.remarks || '', onChange: e => setServerModal({ ...serverModal, remarks: e.target.value }) })),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setServerModal(null) }, '取消'),
          h('button', { type: 'submit', className: 'onenew-ymbk-btn primary', disabled: busy }, '保存节点')
        )
      )
    ),

    peerModal && h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setPeerModal(null) },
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

    cmdModal && h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setCmdModal(null) },
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `VPS 接入命令 · ${cmdModal.name}`),
        h('p', { className: 'onenew-ymbk-note' }, '在对应 VPS 上以 root 执行一次即可完成安装 tsubasa-tun、生成 systemd 服务并每 5 分钟自动同步有效名单。命令前自带 unset HISTFILE，不会写入历史记录。'),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, '安装 / 更新命令'),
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

    kcpModal && h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setKcpModal(null) },
      h('div', { className: 'onenew-ymbk-modal', onClick: e => e.stopPropagation() },
        h('h3', null, `kcp-over-tcp 安装与配置 · ${kcpModal.name}`),
        h('p', { className: 'onenew-ymbk-note' }, `Fake-TCP + TLS 1.3（监听：${kcpModal.kcp_listen}）。单 PSK 模式，不依赖内核 LISTEN 端口；Windows 端需管理员权限 + Npcap（勾选 WinPcap API-compatible Mode）。`),
        kcpModal.is_ipv6_host && h('p', { className: 'onenew-ymbk-err' }, '提示：kcp-over-tcp v1.4.0 仅支持 IPv4。服务端安装脚本会自动检测本机 IPv4；建议在「编辑节点」里填写「KCP-TCP IPv4」以便客户端配置直接使用。'),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'v2rayN 导入链接（Ctrl+V 导入）'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.socks_link || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(kcpModal.socks_link || '', 'v2rayN 链接') }, '复制 SOCKS 链接')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Clash / Mihomo 节点片段'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.clash_yaml || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(kcpModal.clash_yaml || '', 'Clash 片段') }, '复制 Clash 片段')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'VPS 服务端一键安装命令（含 nftables RST 抑制）'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.server_command || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(kcpModal.server_command || '', 'VPS 安装命令') }, '复制 VPS 安装命令')
          )
        ),
        kcpModal.server_uninstall_command && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'VPS 服务端卸载命令（不影响 tsubasa / Yamabiko）'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.server_uninstall_command),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(kcpModal.server_uninstall_command, 'VPS 卸载命令') }, '复制 VPS 卸载命令')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Windows 客户端一键安装命令（需管理员 PowerShell + 开机自启）'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.client_command || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm primary', onClick: () => handleCopy(kcpModal.client_command || '', 'Windows 安装命令') }, '复制 Windows 安装命令')
          )
        ),
        kcpModal.client_uninstall_command && h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'Windows 客户端卸载命令（需管理员 PowerShell）'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.client_uninstall_command),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm danger', onClick: () => handleCopy(kcpModal.client_uninstall_command, 'Windows 卸载命令') }, '复制 Windows 卸载命令')
          )
        ),
        h('div', { className: 'onenew-ymbk-field' },
          h('strong', null, 'client.yaml 配置内容'),
          h('pre', { className: 'onenew-ymbk-code' }, kcpModal.client_yaml || ''),
          h('div', { className: 'onenew-ymbk-actions', style: { marginTop: '6px' } },
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => handleCopy(kcpModal.client_yaml || '', 'client.yaml') }, '复制配置'),
            h('button', { type: 'button', className: 'onenew-ymbk-btn sm', onClick: () => downloadText(`kcp-client-${kcpModal.name}.yaml`, kcpModal.client_yaml || '') }, '下载 .yaml')
          )
        ),
        h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end' } },
          h('button', { type: 'button', className: 'onenew-ymbk-btn', onClick: () => setKcpModal(null) }, '关闭')
        )
      )
    ),

    exportModal && h('div', { className: 'onenew-ymbk-modal-mask', onClick: () => setExportModal(null) },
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
