const pad = (value, len = 2) => String(value).padStart(len, '0');

const SEGMENTS = [
  { key: 'year', maxLen: 4, min: 1970, max: 2199, width: '3.2ch', sep: '-' },
  { key: 'month', maxLen: 2, min: 1, max: 12, width: '2.1ch', sep: '-' },
  { key: 'day', maxLen: 2, min: 1, max: 31, width: '2.1ch', sep: ' ' },
  { key: 'hour', maxLen: 2, min: 0, max: 23, width: '2.1ch', sep: ':' },
  { key: 'minute', maxLen: 2, min: 0, max: 59, width: '2.1ch', sep: ':' },
  { key: 'second', maxLen: 2, min: 0, max: 59, width: '2.1ch', sep: '' },
];

function daysInMonth(year, month) {
  return new Date(year, month, 0).getDate();
}

function clamp(n, min, max) {
  return Math.min(max, Math.max(min, n));
}

export function epochToParts(epochSeconds) {
  if (epochSeconds === null || epochSeconds === undefined || epochSeconds === '' || Number(epochSeconds) <= 0) {
    const now = new Date();
    return {
      year: String(now.getFullYear()),
      month: pad(now.getMonth() + 1),
      day: pad(now.getDate()),
      hour: '23',
      minute: '59',
      second: '59',
    };
  }
  const numeric = Number(epochSeconds);
  if (!Number.isFinite(numeric)) return epochToParts(0);
  const ms = Math.abs(numeric) < 1e11 ? numeric * 1000 : numeric;
  const date = new Date(ms);
  if (Number.isNaN(date.getTime())) return epochToParts(0);
  return {
    year: String(date.getFullYear()),
    month: pad(date.getMonth() + 1),
    day: pad(date.getDate()),
    hour: pad(date.getHours()),
    minute: pad(date.getMinutes()),
    second: pad(date.getSeconds()),
  };
}

export function formatDateTimeInput(epochSeconds) {
  if (epochSeconds === null || epochSeconds === undefined || epochSeconds === '' || Number(epochSeconds) <= 0) {
    return '';
  }
  const p = epochToParts(epochSeconds);
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`;
}

export function parseDateTimeInput(raw) {
  if (typeof raw !== 'string') return null;
  const text = raw.trim();
  if (!text) return null;
  const match = text.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?$/);
  if (!match) return null;
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const hour = match[4] !== undefined ? Number(match[4]) : 23;
  const minute = match[5] !== undefined ? Number(match[5]) : 59;
  const second = match[6] !== undefined ? Number(match[6]) : (match[4] !== undefined ? 0 : 59);
  if (year < 1970 || year > 2199 || month < 1 || month > 12 || day < 1 || day > 31 || hour > 23 || minute > 59 || second > 59) {
    return null;
  }
  const date = new Date(year, month - 1, day, hour, minute, second, 0);
  if (
    Number.isNaN(date.getTime()) ||
    date.getFullYear() !== year ||
    date.getMonth() !== month - 1 ||
    date.getDate() !== day ||
    date.getHours() !== hour ||
    date.getMinutes() !== minute ||
    date.getSeconds() !== second
  ) {
    return null;
  }
  return Math.floor(date.getTime() / 1000);
}

function partsToEpoch(parts, strict = true) {
  if (strict) {
    if (String(parts.year || '').length !== 4) return null;
    return parseDateTimeInput(`${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`);
  }
  const year = clamp(Number(parts.year) || new Date().getFullYear(), 1970, 2199);
  const month = clamp(Number(parts.month) || 1, 1, 12);
  const day = clamp(Number(parts.day) || 1, 1, daysInMonth(year, month));
  const hour = clamp(Number(parts.hour) || 0, 0, 23);
  const minute = clamp(Number(parts.minute) || 0, 0, 59);
  const second = clamp(Number(parts.second) || 0, 0, 59);
  const date = new Date(year, month - 1, day, hour, minute, second, 0);
  return Math.floor(date.getTime() / 1000);
}

/**
 * 6-segment datetime input (YYYY-MM-DD HH:mm:ss).
 * Clicking any segment selects the entire segment; typing auto-fills separators
 * and advances to the next segment without jumping or resetting partial years.
 */
export function SafeDateTimeInput({ react: React, value, onChange, className = '' }) {
  const h = React.createElement;
  const formatted = formatDateTimeInput(value);
  const [parts, setParts] = React.useState(() => epochToParts(value));
  const focusedIndexRef = React.useRef(-1);
  const inputRefs = React.useRef([]);

  React.useEffect(() => {
    if (focusedIndexRef.current < 0) {
      setParts(epochToParts(value));
    }
  }, [formatted, value]);

  const focusSegment = index => {
    const el = inputRefs.current[index];
    if (el) {
      el.focus?.();
      el.select?.();
    }
  };

  const commitStrict = nextParts => {
    const ts = partsToEpoch(nextParts, true);
    if (ts !== null) {
      onChange?.(ts);
    }
  };

  const normalizeAndCommit = nextParts => {
    const ts = partsToEpoch(nextParts, false);
    const normalized = epochToParts(ts);
    setParts(normalized);
    onChange?.(ts);
  };

  const stepSegment = (index, delta) => {
    const seg = SEGMENTS[index];
    const current = Number(parts[seg.key]);
    const base = Number.isFinite(current) ? current : seg.min;
    const maxVal = seg.key === 'day'
      ? daysInMonth(clamp(Number(parts.year) || 2026, 1970, 2199), clamp(Number(parts.month) || 1, 1, 12))
      : seg.max;
    let nextNum = base + delta;
    if (nextNum > maxVal) nextNum = seg.min;
    if (nextNum < seg.min) nextNum = maxVal;
    const nextParts = { ...parts, [seg.key]: pad(nextNum, seg.maxLen) };
    normalizeAndCommit(nextParts);
    setTimeout(() => inputRefs.current[index]?.select?.(), 0);
  };

  return h(
    'div',
    {
      className: `flex h-9 items-center rounded-md border border-input bg-transparent px-2.5 py-1 text-sm shadow-sm transition-colors focus-within:outline-none focus-within:ring-1 focus-within:ring-ring font-mono tabular-nums ${className}`.trim(),
      onClick: event => {
        if (event.target === event.currentTarget) {
          focusSegment(0);
        }
      },
    },
    ...SEGMENTS.flatMap((seg, index) => {
      const inputEl = h('input', {
        key: seg.key,
        ref: el => { inputRefs.current[index] = el; },
        type: 'text',
        inputMode: 'numeric',
        'aria-label': seg.key,
        value: parts[seg.key],
        style: { width: seg.width },
        className: 'bg-transparent text-center outline-none selection:bg-primary selection:text-primary-foreground p-0 m-0 border-0',
        onFocus: event => {
          focusedIndexRef.current = index;
          event.target?.select?.();
        },
        onMouseUp: event => {
          event.preventDefault?.();
          event.target?.select?.();
        },
        onBlur: () => {
          focusedIndexRef.current = -1;
          normalizeAndCommit(parts);
        },
        onChange: event => {
          const digits = String(event?.target?.value ?? '').replace(/\D/g, '').slice(0, seg.maxLen);
          const nextParts = { ...parts, [seg.key]: digits };
          setParts(nextParts);
          if (digits.length === seg.maxLen) {
            commitStrict(nextParts);
            if (index < SEGMENTS.length - 1) {
              focusSegment(index + 1);
            }
          }
        },
        onKeyDown: event => {
          if (event.key === 'ArrowUp') {
            event.preventDefault?.();
            stepSegment(index, 1);
          } else if (event.key === 'ArrowDown') {
            event.preventDefault?.();
            stepSegment(index, -1);
          } else if (event.key === 'ArrowRight' || event.key === '-' || event.key === '/' || event.key === ':' || event.key === ' ') {
            if (event.key !== 'ArrowRight' || (event.target?.selectionStart ?? 0) >= String(parts[seg.key]).length) {
              event.preventDefault?.();
              if (index < SEGMENTS.length - 1) focusSegment(index + 1);
            }
          } else if (event.key === 'ArrowLeft') {
            if ((event.target?.selectionStart ?? 0) === 0) {
              event.preventDefault?.();
              if (index > 0) focusSegment(index - 1);
            }
          } else if (event.key === 'Backspace' && parts[seg.key] === '' && index > 0) {
            event.preventDefault?.();
            focusSegment(index - 1);
          } else if (event.key === 'Enter') {
            event.preventDefault?.();
            normalizeAndCommit(parts);
          }
        },
        onPaste: event => {
          const pasted = event?.clipboardData?.getData?.('text') ?? '';
          const parsed = parseDateTimeInput(pasted);
          if (parsed !== null) {
            event.preventDefault?.();
            setParts(epochToParts(parsed));
            onChange?.(parsed);
          }
        },
      });
      if (!seg.sep) return [inputEl];
      return [
        inputEl,
        h(
          'span',
          {
            key: `${seg.key}-sep`,
            'aria-hidden': 'true',
            className: seg.sep === ' ' ? 'mx-1 select-none text-muted-foreground' : 'select-none text-muted-foreground',
          },
          seg.sep === ' ' ? '\u00A0' : seg.sep
        ),
      ];
    })
  );
}
