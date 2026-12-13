export function formatBps(bps) {
  const n = Number(bps) || 0;
  if (n >= 1_000_000_000) return `${(n / 1_000_000_000).toFixed(2)} Gbps`;
  if (n >= 1_000_000) return `${(n / 1_000_000).toFixed(2)} Mbps`;
  if (n >= 1_000) return `${(n / 1_000).toFixed(1)} Kbps`;
  return `${Math.max(0, Math.round(n))} bps`;
}

export function TopBandwidthBar({ react: R, get }) {
  const h = R.createElement;
  const [items, setItems] = R.useState([]);
  const [loading, setLoading] = R.useState(true);
  const [error, setError] = R.useState('');
  const [live, setLive] = R.useState(true);
  const [realtimeSource, setRealtimeSource] = R.useState(false);

  const load = async (silent = false) => {
    if (!silent) setLoading(true);
    try {
      const res = await get('/api/onenew/admin/traffic/top-bandwidth', { baseURL: '/', params: { limit: 3 } });
      setItems(Array.isArray(res?.data) ? res.data : []);
      setRealtimeSource(!!res?.realtime);
      setError('');
    } catch {
      if (!silent) setError('带宽排行读取失败');
    } finally {
      if (!silent) setLoading(false);
    }
  };

  if (typeof R.useEffect === 'function') {
    R.useEffect(() => {
      load(false);
      if (typeof window === 'undefined') return;
      const onRefresh = () => { load(false); };
      window.addEventListener('onenew-refresh', onRefresh);
      return () => window.removeEventListener('onenew-refresh', onRefresh);
    }, []);

    R.useEffect(() => {
      if (!live || typeof window === 'undefined') return;
      const timer = window.setInterval(() => {
        if (typeof document !== 'undefined' && document.hidden) return;
        load(true);
      }, 5000);
      return () => window.clearInterval(timer);
    }, [live]);
  }

  const rankStyles = [
    'bg-amber-500/15 text-amber-700 border-amber-500/30 dark:text-amber-300',
    'bg-sky-500/15 text-sky-700 border-sky-500/30 dark:text-sky-300',
    'bg-slate-500/15 text-slate-700 border-slate-500/30 dark:text-slate-300',
  ];

  return h(
    'div',
    {
      'aria-label': '当前带宽 Top 3',
      title: realtimeSource
        ? '节点每 5 秒实时推送速率（点击左侧按钮可暂停/开启自动刷新）'
        : '实时带宽排行（升级节点至 onenew-v0.1.26+ 后自动切换为 5 秒级实时速率）',
      className: 'w-full basis-full flex flex-wrap items-center gap-2 rounded-lg border border-border/70 bg-muted/25 px-3 py-2 text-xs',
    },
    h('span', { className: 'font-semibold text-foreground shrink-0' }, '当前带宽 Top 3'),
    h(
      'button',
      {
        type: 'button',
        onClick: () => setLive((v) => !v),
        title: live ? '点击暂停 5 秒自动刷新' : '点击开启 5 秒自动刷新',
        className: `inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium transition-colors ${live ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300' : 'border-border bg-background text-muted-foreground'}`,
      },
      h('span', { className: `h-1.5 w-1.5 rounded-full ${live ? 'bg-emerald-500 animate-pulse' : 'bg-muted-foreground/50'}` }),
      live ? (realtimeSource ? '实时 5s' : '自动 5s') : '已暂停'
    ),
    loading && items.length === 0
      ? h('span', { className: 'text-muted-foreground' }, '加载中…')
      : error
        ? h('span', { className: 'text-red-600' }, error)
        : items.length === 0
          ? h('span', { className: 'text-muted-foreground' }, '暂无活跃带宽占用')
          : items.map((item, idx) => {
              const nodesText = (item.nodes || [])
                .slice(0, 3)
                .map((n) => `${n.name} (${formatBps(n.bps)})`)
                .join('、');
              const extraNodes = (item.nodes || []).length > 3 ? ` 等${item.nodes.length}节点` : '';
              const badgeCls = rankStyles[idx] || rankStyles[2];
              return h(
                'div',
                {
                  key: item.user_id,
                  title: `用户 #${item.user_id} ${item.email}${item.remarks ? ` (${item.remarks})` : ''} · ${nodesText}${extraNodes}`,
                  className: 'inline-flex flex-wrap items-center gap-1.5 rounded-md border bg-background px-2 py-1 shadow-2xs',
                },
                h('span', { className: `inline-flex items-center rounded border px-1.5 py-0.5 font-mono text-[11px] font-semibold ${badgeCls}` }, `#${idx + 1}`),
                h('span', { className: 'font-medium text-foreground max-w-[180px] truncate' }, item.email),
                h('span', { className: 'font-mono font-semibold text-primary' }, formatBps(item.total_bps)),
                nodesText && h('span', { className: 'text-muted-foreground max-w-[260px] truncate' }, `· ${nodesText}${extraNodes}`)
              );
            })
  );
}
