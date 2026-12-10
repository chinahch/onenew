const endpoint = '/api/onenew/admin/traffic/multi-node';

export function fetchMultiNodeUsers({ get, minNodes = 2 }) {
  const threshold = Number(minNodes);
  if (!Number.isSafeInteger(threshold) || threshold < 2 || threshold > 20) {
    throw new Error('最小节点数无效');
  }
  return get(endpoint, { baseURL: '/', params: { min_nodes: threshold } });
}

function formatCheckedAt(iso, tz) {
  if (!iso || !Number.isFinite(Date.parse(iso))) return '—';
  try {
    return new Date(iso).toLocaleTimeString('zh-CN', { timeZone: tz || undefined, hour12: false });
  } catch {
    return '—';
  }
}

export function MultiNodeUsersButton({ react: R, get }) {
  const h = R.createElement;
  const [open, setOpen] = R.useState(false);
  const [minNodes, setMinNodes] = R.useState(2);
  const [autoRefresh, setAutoRefresh] = R.useState(true);
  const [tick, setTick] = R.useState(0);
  const [data, setData] = R.useState(null);
  const [loading, setLoading] = R.useState(false);
  const [error, setError] = R.useState('');
  const dialogRef = R.useRef(null);

  R.useEffect(() => {
    const dialog = dialogRef.current;
    if (!dialog) return;
    if (open && !dialog.open) dialog.showModal?.();
    if (!open && dialog.open) dialog.close?.();
  }, [open]);

  R.useEffect(() => {
    if (!open || !autoRefresh) return undefined;
    const timer = setInterval(() => setTick(v => v + 1), 15000);
    return () => clearInterval(timer);
  }, [open, autoRefresh]);

  R.useEffect(() => {
    if (!open) return undefined;
    let alive = true;
    setLoading(true);
    setError('');
    fetchMultiNodeUsers({ get, minNodes })
      .then(res => { if (alive) setData(res); })
      .catch(err => { if (alive) setError(err?.message || '读取多节点并发数据失败'); })
      .finally(() => { if (alive) setLoading(false); });
    return () => { alive = false; };
  }, [open, minNodes, tick, get]);

  const rows = Array.isArray(data?.data) ? data.data : [];
  const activeUsers = Number(data?.active_users || 0);
  const multiUsers = Number(data?.multi_node_users || rows.length);

  return h(
    R.Fragment,
    null,
    h(
      'button',
      {
        type: 'button',
        className: 'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border border-input bg-background px-3 text-sm font-medium shadow-sm transition-colors hover:bg-accent hover:text-accent-foreground h-8',
        onClick: () => setOpen(true),
      },
      '多节点并发'
    ),
    open && h(
      'dialog',
      {
        ref: dialogRef,
        className: 'onenew-node-users-dialog',
        'aria-label': '实时多节点并发检测',
        onCancel: e => { e.preventDefault(); setOpen(false); },
        onClick: e => { if (e.target === dialogRef.current) setOpen(false); },
      },
      h(
        'div',
        { className: 'flex items-start justify-between gap-4 border-b px-5 py-4' },
        h(
          'div',
          null,
          h('h3', { className: 'text-base font-semibold' }, '实时多节点并发检测'),
          h('p', { className: 'text-xs text-muted-foreground mt-0.5' }, '基于 3 分钟真实流量活跃窗口（已排除探针账号与极小测速包）')
        ),
        h(
          'button',
          {
            type: 'button',
            className: 'rounded-md border px-2.5 py-1 text-xs hover:bg-accent',
            onClick: () => setOpen(false),
          },
          '关闭'
        )
      ),
      h(
        'div',
        { className: 'onenew-node-users-bar', style: { paddingBottom: '10px' } },
        h(
          'div',
          { className: 'flex flex-wrap items-center gap-2 text-xs' },
          h(
            'label',
            { className: 'flex items-center gap-1.5' },
            '阈值',
            h(
              'select',
              {
                value: String(minNodes),
                className: 'rounded-md border bg-background px-2 py-1 text-xs',
                onChange: e => setMinNodes(Number(e.target.value)),
              },
              h('option', { value: '2' }, '≥ 2 个节点'),
              h('option', { value: '3' }, '≥ 3 个节点'),
              h('option', { value: '4' }, '≥ 4 个节点')
            )
          ),
          h(
            'label',
            { className: 'flex items-center gap-1.5 text-muted-foreground' },
            h('input', {
              type: 'checkbox',
              checked: autoRefresh,
              onChange: e => setAutoRefresh(e.target.checked),
            }),
            '每 15 秒自动刷新'
          ),
          h(
            'button',
            {
              type: 'button',
              className: 'rounded-md border px-2 py-1 text-xs hover:bg-accent',
              disabled: loading,
              onClick: () => setTick(v => v + 1),
            },
            loading ? '刷新中…' : '立即刷新'
          )
        ),
        h(
          'div',
          { className: 'text-xs text-muted-foreground' },
          data
            ? `当前活跃 ${activeUsers} 人 · 并发 ${multiUsers} 人 · 更新于 ${formatCheckedAt(data.checked_at, data.timezone)}`
            : (loading ? '正在检测…' : '')
        )
      ),
      h(
        'div',
        { className: 'overflow-auto px-5 py-4 space-y-3', style: { maxHeight: '62vh' } },
        error && h('p', { role: 'alert', className: 'text-sm text-destructive' }, error),
        !error && !loading && rows.length === 0 && h(
          'p',
          { className: 'py-8 text-center text-sm text-muted-foreground' },
          `当前没有同时使用 ≥ ${minNodes} 个节点的用户`
        ),
        rows.length > 0 && h(
          'table',
          { className: 'w-full text-sm border-collapse' },
          h(
            'thead',
            null,
            h(
              'tr',
              { className: 'border-b text-left text-xs text-muted-foreground' },
              h('th', { className: 'py-2 pr-3 font-medium' }, '用户'),
              h('th', { className: 'py-2 px-3 font-medium whitespace-nowrap' }, '并发节点'),
              h('th', { className: 'py-2 pl-3 font-medium' }, '正在使用的节点')
            )
          ),
          h(
            'tbody',
            null,
            ...rows.map(u => h(
              'tr',
              { key: String(u.user_id), className: 'border-b align-top' },
              h(
                'td',
                { className: 'py-2.5 pr-3' },
                h('div', { className: 'font-medium' }, u.email || `用户 #${u.user_id}`),
                h(
                  'small',
                  { className: 'block text-xs text-muted-foreground' },
                  `UID #${u.user_id}${u.remarks ? ` · ${u.remarks}` : ''}`
                )
              ),
              h(
                'td',
                { className: 'py-2.5 px-3 whitespace-nowrap' },
                h(
                  'span',
                  {
                    className: u.node_count >= 3
                      ? 'inline-flex rounded px-2 py-0.5 text-xs font-medium bg-red-500/15 text-red-600'
                      : 'inline-flex rounded px-2 py-0.5 text-xs font-medium bg-amber-500/15 text-amber-600',
                  },
                  `${u.node_count} 个节点`
                ),
                u.ip_count > 0 && h('small', { className: 'block text-xs text-muted-foreground mt-0.5' }, `${u.ip_count} 个 IP`)
              ),
              h(
                'td',
                { className: 'py-2.5 pl-3' },
                h(
                  'div',
                  { className: 'onenew-node-users-ips' },
                  ...(Array.isArray(u.nodes) ? u.nodes : []).map(n => h(
                    'span',
                    { key: String(n.server_id), className: 'onenew-node-users-ip' },
                    `${n.name}${n.device_count > 0 ? ` (${n.device_count} IP)` : ''}`
                  ))
                )
              )
            ))
          )
        )
      )
    )
  );
}
