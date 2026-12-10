export function RefreshButton({ react: R, onRefresh, useQueryClient, queryKeys = [], label = '刷新' }) {
  const h = R.createElement;
  const [busy, setBusy] = R.useState(false);
  const queryClient = typeof useQueryClient === 'function' ? useQueryClient() : null;

  const handleClick = async () => {
    if (busy) return;
    setBusy(true);
    try {
      const tasks = [];
      if (typeof onRefresh === 'function') {
        tasks.push(Promise.resolve(onRefresh()));
      }
      if (queryClient && Array.isArray(queryKeys)) {
        for (const key of queryKeys) {
          tasks.push(Promise.resolve(queryClient.invalidateQueries({ queryKey: key })));
        }
      }
      await Promise.all(tasks);
    } finally {
      setBusy(false);
    }
  };

  const icon = h(
    'svg',
    {
      viewBox: '0 0 24 24',
      fill: 'none',
      stroke: 'currentColor',
      strokeWidth: 2,
      strokeLinecap: 'round',
      strokeLinejoin: 'round',
      className: `h-3.5 w-3.5${busy ? ' animate-spin' : ''}`,
      'aria-hidden': 'true',
    },
    h('path', { d: 'M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8' }),
    h('path', { d: 'M21 3v5h-5' })
  );

  return h(
    'button',
    {
      type: 'button',
      disabled: busy,
      className: 'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border border-input bg-background px-3 text-sm font-medium shadow-sm transition-colors hover:bg-accent hover:text-accent-foreground disabled:opacity-60 h-8',
      onClick: handleClick,
    },
    icon,
    h('span', null, busy ? '刷新中…' : label)
  );
}
