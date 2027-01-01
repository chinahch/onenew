const API = '/api/onenew/admin/yamabiko';

let activeListener = null;
const savedListeners = new Set();

export function openUserNodeScopeModal(user) {
  if (typeof activeListener === 'function' && user) {
    activeListener(user);
  }
}

export function onUserNodeScopeSaved(fn) {
  savedListeners.add(fn);
  return () => savedListeners.delete(fn);
}

export function normalizeNodeIds(list) {
  if (!Array.isArray(list)) return [];
  const out = new Set();
  for (const raw of list) {
    const n = Number(raw);
    if (Number.isInteger(n) && n > 0) out.add(n);
  }
  return Array.from(out).sort((a, b) => a - b);
}

export function filterScopeNodes(nodes, query) {
  if (!Array.isArray(nodes)) return [];
  const q = String(query || '').trim().toLowerCase();
  if (!q) return nodes;
  return nodes.filter(n => {
    const hay = [
      `#${n.id}`,
      String(n.id),
      n.name || '',
      n.type || '',
      n.channel || '',
      n.server_name || '',
      n.host || '',
    ].join(' ').toLowerCase();
    return hay.includes(q);
  });
}

export function buildNodeScopePayload(enabled, caddyIds, yamabikoIds) {
  return {
    enabled: !!enabled,
    caddy_node_ids: normalizeNodeIds(caddyIds),
    yamabiko_node_ids: normalizeNodeIds(yamabikoIds),
  };
}

export function UserNodeScopeMenuItem({ react: R, MenuItem, Button, user }) {
  const h = R.createElement;
  return h(
    MenuItem,
    {
      onSelect: () => openUserNodeScopeModal(user),
      className: 'p-0',
    },
    h(
      Button,
      {
        variant: 'ghost',
        className: 'w-full justify-start px-2 py-1.5',
      },
      h('span', { className: 'mr-2 inline-flex items-center justify-center text-sm', 'aria-hidden': 'true' }, '🎯'),
      '指定节点'
    )
  );
}

const backdropProps = onClose => ({
  className: 'onenew-ymbk-modal-mask',
  style: { zIndex: 1100 },
  onMouseDown: e => {
    e.currentTarget.dataset.scopeBackdropDown = e.target === e.currentTarget ? '1' : '';
  },
  onClick: e => {
    if (e.target === e.currentTarget && e.currentTarget.dataset.scopeBackdropDown === '1') onClose();
    e.currentTarget.dataset.scopeBackdropDown = '';
  },
});

export function UserNodeScopeDialog({ react: R, get, post, toast }) {
  const h = R.createElement;
  const [target, setTarget] = R.useState(null);
  const [loading, setLoading] = R.useState(false);
  const [saving, setSaving] = R.useState(false);
  const [error, setError] = R.useState('');
  const [meta, setMeta] = R.useState(null);
  const [enabled, setEnabled] = R.useState(false);
  const [caddyIds, setCaddyIds] = R.useState([]);
  const [ymbkIds, setYmbkIds] = R.useState([]);
  const [caddyNodes, setCaddyNodes] = R.useState([]);
  const [ymbkNodes, setYmbkNodes] = R.useState([]);
  const [search, setSearch] = R.useState('');

  const load = R.useCallback(async user => {
    setTarget(user);
    setLoading(true);
    setSaving(false);
    setError('');
    setSearch('');
    setMeta(null);
    try {
      const res = await get(`${API}/user/${Number(user.id)}/node-scope`, { baseURL: '/' });
      setMeta(res?.user || { id: user.id, email: user.email, group_name: '' });
      setEnabled(!!res?.scope?.enabled);
      setCaddyIds(normalizeNodeIds(res?.scope?.caddy_node_ids));
      setYmbkIds(normalizeNodeIds(res?.scope?.yamabiko_node_ids));
      setCaddyNodes(Array.isArray(res?.caddy_nodes) ? res.caddy_nodes : []);
      setYmbkNodes(Array.isArray(res?.yamabiko_nodes) ? res.yamabiko_nodes : []);
    } catch (e) {
      setError(e?.message || '读取用户节点白名单失败');
    } finally {
      setLoading(false);
    }
  }, [get]);

  R.useEffect(() => {
    activeListener = user => { load(user); };
    return () => { activeListener = null; };
  }, [load]);

  if (!target) return null;

  const toggleId = (list, setter, id) => {
    const n = Number(id);
    if (list.includes(n)) setter(list.filter(x => x !== n));
    else setter([...list, n].sort((a, b) => a - b));
  };

  const preselectByGroup = () => {
    setCaddyIds(caddyNodes.filter(n => n.in_user_group).map(n => Number(n.id)));
    setYmbkIds(ymbkNodes.filter(n => n.in_user_group).map(n => Number(n.id)));
  };

  const clearAll = () => {
    setCaddyIds([]);
    setYmbkIds([]);
  };

  const handleSave = async () => {
    setSaving(true);
    setError('');
    try {
      const payload = buildNodeScopePayload(enabled, caddyIds, ymbkIds);
      const res = await post(`${API}/user/${Number(target.id)}/node-scope`, payload, { baseURL: '/' });
      const sync = res?.sync || {};
      const yCnt = Array.isArray(sync.yamabiko_servers) ? sync.yamabiko_servers.length : 0;
      const msg = payload.enabled
        ? `已开启严格隔离（Caddy ${payload.caddy_node_ids.length} / Yamabiko ${payload.yamabiko_node_ids.length}），已推送同步（Caddy +${sync.caddy_added || 0}/-${sync.caddy_removed || 0}，Yamabiko ${yCnt} 台）`
        : `已恢复跟随权限组，已推送同步（Caddy +${sync.caddy_added || 0}/-${sync.caddy_removed || 0}，Yamabiko ${yCnt} 台）`;
      toast?.success?.(msg);
      for (const fn of savedListeners) {
        try { fn(Number(target.id), res?.scope || payload); } catch {}
      }
      setTarget(null);
    } catch (e) {
      setError(e?.message || '保存失败');
    } finally {
      setSaving(false);
    }
  };

  const filteredCaddy = filterScopeNodes(caddyNodes, search);
  const filteredYmbk = filterScopeNodes(ymbkNodes, search);

  const renderSection = (title, nodes, selectedIds, setSelected, isYmbk) =>
    h('div', {
      style: {
        border: '1px solid rgba(148,163,184,0.32)',
        borderRadius: '10px',
        padding: '10px',
        display: 'flex',
        flexDirection: 'column',
        gap: '6px',
        minWidth: 0,
      },
    },
      h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px' } },
        h('strong', { style: { fontSize: '13px' } }, title),
        h('span', { className: 'onenew-ymbk-meta' }, `已选 ${selectedIds.length} / ${nodes.length}`)
      ),
      h('div', { style: { maxHeight: '260px', overflowY: 'auto', display: 'flex', flexDirection: 'column', gap: '4px' } },
        nodes.length === 0
          ? h('div', { className: 'onenew-ymbk-note' }, '无匹配节点')
          : nodes.map(n => {
              const checked = selectedIds.includes(Number(n.id));
              return h('label', {
                key: n.id,
                style: {
                  display: 'flex',
                  alignItems: 'center',
                  gap: '8px',
                  padding: '6px 8px',
                  borderRadius: '7px',
                  cursor: 'pointer',
                  fontSize: '12px',
                  background: checked ? 'rgba(59,130,246,0.10)' : 'transparent',
                  border: checked ? '1px solid rgba(59,130,246,0.35)' : '1px solid transparent',
                },
              },
                h('input', {
                  type: 'checkbox',
                  checked,
                  disabled: saving,
                  onChange: () => toggleId(selectedIds, setSelected, n.id),
                }),
                h('span', { style: { fontFamily: 'monospace', opacity: 0.7 } }, `#${n.id}`),
                h('span', { style: { flex: 1, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', fontWeight: 500 } }, n.name),
                isYmbk
                  ? h('span', { className: 'onenew-ymbk-meta', style: { whiteSpace: 'nowrap' } }, n.server_name)
                  : h('span', { className: 'onenew-ymbk-meta', style: { whiteSpace: 'nowrap' } }, String(n.type || '').toUpperCase()),
                n.in_user_group && h('span', { className: 'onenew-ymbk-badge ok', style: { fontSize: '10px', padding: '1px 5px' } }, '原组内'),
                isYmbk
                  ? (!n.enabled && h('span', { className: 'onenew-ymbk-badge warn', style: { fontSize: '10px', padding: '1px 5px' } }, '停用'))
                  : (!n.show && h('span', { className: 'onenew-ymbk-badge warn', style: { fontSize: '10px', padding: '1px 5px' } }, '隐藏'))
              );
            })
      )
    );

  return h('div', backdropProps(() => { if (!saving) setTarget(null); }),
    h('div', {
      className: 'onenew-ymbk-modal',
      style: { maxWidth: '820px', width: '94vw' },
      onClick: e => e.stopPropagation(),
    },
      h('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
        h('div', { style: { display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
          h('h3', { style: { margin: 0 } }, `指定节点 · ${meta?.email || target.email}`),
          h('span', { className: `onenew-ymbk-badge ${enabled ? 'warn' : 'ok'}` },
            enabled ? '严格白名单隔离' : '跟随权限组')
        ),
        meta?.group_name && h('span', { className: 'onenew-ymbk-meta' }, `原权限组：${meta.group_name}`)
      ),
      loading
        ? h('div', { className: 'onenew-ymbk-note' }, '加载节点列表中...')
        : h('div', { style: { display: 'flex', flexDirection: 'column', gap: '10px' } },
            h('label', {
              style: {
                display: 'flex',
                alignItems: 'center',
                gap: '10px',
                padding: '10px 12px',
                borderRadius: '8px',
                background: enabled ? 'rgba(245,158,11,0.10)' : 'rgba(148,163,184,0.10)',
                border: enabled ? '1px solid rgba(245,158,11,0.35)' : '1px solid rgba(148,163,184,0.28)',
                cursor: 'pointer',
                fontSize: '13px',
              },
            },
              h('input', {
                type: 'checkbox',
                checked: enabled,
                disabled: saving,
                onChange: e => setEnabled(e.target.checked),
              }),
              h('div', null,
                h('strong', null, '启用独立指定节点（严格隔离，忽略权限组）'),
                h('div', { className: 'onenew-ymbk-meta' },
                  enabled
                    ? '开启后：订阅与服务端鉴权仅放行下方勾选的节点，未勾选节点即使曾经保存链接也无法连接；流量/到期/重置照常生效。'
                    : '关闭时：完全按照用户所属权限组下发与鉴权，不影响现有任何逻辑。'
                )
              )
            ),
            h('div', { style: { display: 'flex', gap: '8px', alignItems: 'center', flexWrap: 'wrap' } },
              h('input', {
                type: 'text',
                placeholder: '搜索节点 ID / 名称 / 协议 / 服务器...',
                value: search,
                onChange: e => setSearch(e.target.value),
                style: {
                  flex: 1,
                  minWidth: '200px',
                  padding: '6px 10px',
                  borderRadius: '7px',
                  border: '1px solid rgba(148,163,184,0.4)',
                  fontSize: '13px',
                },
              }),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: saving, onClick: preselectByGroup }, '按原权限组预选'),
              h('button', { type: 'button', className: 'onenew-ymbk-btn sm', disabled: saving, onClick: clearAll }, '清空全部勾选')
            ),
            h('div', {
              style: {
                display: 'grid',
                gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))',
                gap: '10px',
              },
            },
              renderSection('Caddy 节点', filteredCaddy, caddyIds, setCaddyIds, false),
              renderSection('Yamabiko 节点', filteredYmbk, ymbkIds, setYmbkIds, true)
            )
          ),
      error && h('p', { className: 'onenew-ymbk-err', role: 'alert' }, error),
      h('div', { className: 'onenew-ymbk-actions', style: { justifyContent: 'flex-end', marginTop: '4px' } },
        h('button', { type: 'button', className: 'onenew-ymbk-btn', disabled: saving, onClick: () => setTarget(null) }, '取消'),
        h('button', { type: 'button', className: 'onenew-ymbk-btn primary', disabled: loading || saving, onClick: handleSave },
          saving ? '保存并同步中...' : '保存并同步节点')
      )
    )
  );
}
