const STORAGE_KEY = 'onenew_refresh_btn_pos';

function loadSavedPos() {
  try {
    if (typeof window === 'undefined' || !window.localStorage) return null;
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    if (typeof parsed?.x === 'number' && typeof parsed?.y === 'number') {
      return { x: parsed.x, y: parsed.y };
    }
  } catch {
  }
  return null;
}

function savePos(pos) {
  try {
    if (typeof window !== 'undefined' && window.localStorage && pos) {
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(pos));
    }
  } catch {
  }
}

function clampPos(x, y, el) {
  if (typeof window === 'undefined') return { x, y };
  const w = el?.offsetWidth || 100;
  const h = el?.offsetHeight || 40;
  const maxX = Math.max(8, window.innerWidth - w - 8);
  const maxY = Math.max(8, window.innerHeight - h - 8);
  return {
    x: Math.min(Math.max(8, x), maxX),
    y: Math.min(Math.max(8, y), maxY),
  };
}

export function RefreshButton({ react: R, onRefresh, useQueryClient, queryKeys = [], label = '刷新' }) {
  const h = R.createElement;
  const [busy, setBusy] = R.useState(false);
  const [pos, setPos] = R.useState(() => loadSavedPos());
  const [dragging, setDragging] = R.useState(false);
  const btnRef = typeof R.useRef === 'function' ? R.useRef(null) : R.useState({ current: null })[0];
  const dragRef = typeof R.useRef === 'function' ? R.useRef(null) : R.useState({ current: null })[0];
  const suppressClickRef = typeof R.useRef === 'function' ? R.useRef(false) : R.useState({ current: false })[0];
  const queryClient = typeof useQueryClient === 'function' ? useQueryClient() : null;

  if (typeof R.useEffect === 'function') {
    R.useEffect(() => {
      if (!pos || typeof window === 'undefined') return;
      const onResize = () => setPos((cur) => (cur ? clampPos(cur.x, cur.y, btnRef.current) : cur));
      window.addEventListener('resize', onResize);
      return () => window.removeEventListener('resize', onResize);
    }, [pos !== null]);
  }

  const handlePointerDown = (e) => {
    if (e.button !== undefined && e.button !== 0) return;
    const el = btnRef.current;
    const rect = el ? el.getBoundingClientRect() : null;
    const startLeft = pos ? pos.x : (rect ? rect.left : 0);
    const startTop = pos ? pos.y : (rect ? rect.top : 0);
    dragRef.current = {
      pointerId: e.pointerId,
      startX: e.clientX,
      startY: e.clientY,
      origX: startLeft,
      origY: startTop,
      moved: false,
    };
    try {
      el?.setPointerCapture?.(e.pointerId);
    } catch {
    }
  };

  const handlePointerMove = (e) => {
    const st = dragRef.current;
    if (!st) return;
    const dx = e.clientX - st.startX;
    const dy = e.clientY - st.startY;
    if (!st.moved && Math.hypot(dx, dy) < 5) return;
    st.moved = true;
    suppressClickRef.current = true;
    setDragging(true);
    setPos(clampPos(st.origX + dx, st.origY + dy, btnRef.current));
  };

  const handlePointerUp = (e) => {
    const st = dragRef.current;
    if (!st) return;
    dragRef.current = null;
    setDragging(false);
    try {
      btnRef.current?.releasePointerCapture?.(e.pointerId);
    } catch {
    }
    if (st.moved) {
      const next = clampPos(st.origX + (e.clientX - st.startX), st.origY + (e.clientY - st.startY), btnRef.current);
      setPos(next);
      savePos(next);
      setTimeout(() => {
        suppressClickRef.current = false;
      }, 50);
    }
  };

  const handleClick = async () => {
    if (suppressClickRef.current) {
      suppressClickRef.current = false;
      return;
    }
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
      if (typeof window !== 'undefined' && typeof window.dispatchEvent === 'function') {
        window.dispatchEvent(new CustomEvent('onenew-refresh'));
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
      className: `h-4 w-4${busy ? ' animate-spin' : ''}`,
      'aria-hidden': 'true',
    },
    h('path', { d: 'M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8' }),
    h('path', { d: 'M21 3v5h-5' })
  );

  const style = pos
    ? { position: 'fixed', left: `${pos.x}px`, top: `${pos.y}px`, zIndex: 45, touchAction: 'none', cursor: dragging ? 'grabbing' : 'grab' }
    : { position: 'fixed', right: '28px', bottom: '28px', zIndex: 45, touchAction: 'none', cursor: dragging ? 'grabbing' : 'grab' };

  return h(
    'button',
    {
      ref: btnRef,
      type: 'button',
      disabled: busy,
      title: '点击刷新（可拖动移动位置）',
      style,
      className: 'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-full border border-input bg-background/95 backdrop-blur px-4 h-10 text-sm font-medium shadow-lg transition-colors hover:bg-accent hover:text-accent-foreground disabled:opacity-60 select-none',
      onPointerDown: handlePointerDown,
      onPointerMove: handlePointerMove,
      onPointerUp: handlePointerUp,
      onPointerCancel: handlePointerUp,
      onClick: handleClick,
    },
    icon,
    h('span', null, busy ? '刷新中…' : label)
  );
}
