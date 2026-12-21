const pad = value => String(value).padStart(2, '0');

export function formatDateTimeInput(epochSeconds) {
  if (epochSeconds === null || epochSeconds === undefined || epochSeconds === '' || Number(epochSeconds) <= 0) {
    return '';
  }
  const numeric = Number(epochSeconds);
  if (!Number.isFinite(numeric)) return '';
  const ms = Math.abs(numeric) < 1e11 ? numeric * 1000 : numeric;
  const date = new Date(ms);
  if (Number.isNaN(date.getTime())) return '';
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

function normalizeDateTimeText(raw) {
  return raw
    .replace(/[\u200b-\u200f\u202a-\u202e\u2060\ufeff\u00ad]/g, '')
    .replace(/[０-９]/g, ch => String.fromCharCode(ch.charCodeAt(0) - 0xfee0))
    .replace(/[\uff1a\ufe55\u2236]/g, ':')
    .replace(/[\uff0f\u2044\u2215]/g, '/')
    .replace(/[\u2010-\u2015\u2212\ufe58\ufe63\uff0d]/g, '-')
    .replace(/[年月]/g, '-')
    .replace(/日/g, ' ')
    .replace(/[\u00a0\u2000-\u200a\u202f\u205f\u3000]/g, ' ')
    .trim()
    .replace(/\s+/g, ' ');
}

export function parseDateTimeInput(raw) {
  if (typeof raw !== 'string') return null;
  const text = normalizeDateTimeText(raw);
  if (!text) return null;
  // Match strict date/time separators first, then fall back to flexible non-digit
  // separators so any Unicode dash/space/colon injected by IMEs or fonts still works.
  let match = text.match(/^(\d{4})\s*[-/.]\s*(\d{1,2})\s*[-/.]\s*(\d{1,2})(?:(?:\s+|T)(\d{1,2})\s*:\s*(\d{1,2})(?:\s*:\s*(\d{1,2}))?)?$/i);
  if (!match) {
    match = text.match(/^\D*(\d{4})\D+(\d{1,2})\D+(\d{1,2})(?:\D+(\d{1,2})\D+(\d{1,2})(?:\D+(\d{1,2}))?)?\D*$/);
  }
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
  const utcMs = Date.UTC(year, month - 1, day, hour, minute, second, 0);
  const utcCheck = new Date(utcMs);
  if (
    Number.isNaN(utcMs) ||
    utcCheck.getUTCFullYear() !== year ||
    utcCheck.getUTCMonth() !== month - 1 ||
    utcCheck.getUTCDate() !== day ||
    utcCheck.getUTCHours() !== hour ||
    utcCheck.getUTCMinutes() !== minute ||
    utcCheck.getUTCSeconds() !== second
  ) {
    return null;
  }
  const date = new Date(year, month - 1, day, hour, minute, second, 0);
  if (
    !Number.isNaN(date.getTime()) &&
    date.getFullYear() === year &&
    date.getMonth() === month - 1 &&
    date.getDate() === day &&
    date.getHours() === hour &&
    date.getMinutes() === minute &&
    date.getSeconds() === second
  ) {
    return Math.floor(date.getTime() / 1000);
  }
  // Fallback when browser/extension hooks Date timezone getters differently from local constructor.
  const shownAsUtc = Date.UTC(
    utcCheck.getFullYear(),
    utcCheck.getMonth(),
    utcCheck.getDate(),
    utcCheck.getHours(),
    utcCheck.getMinutes(),
    utcCheck.getSeconds(),
    0
  );
  const effectiveOffsetMs = shownAsUtc - utcMs;
  const adjustedMs = utcMs - effectiveOffsetMs;
  return Number.isFinite(adjustedMs) ? Math.floor(adjustedMs / 1000) : Math.floor(utcMs / 1000);
}

/**
 * Local-draft text datetime input replacing controlled <input type="datetime-local">
 * so typing partial years/months never resets the field or jumps the cursor.
 * When `onConfirm` and `Button` are provided, renders the confirm button together
 * so clicking "确定" explicitly parses & commits the draft before closing.
 */
export function SafeDateTimeInput({
  react: React,
  Input,
  Button,
  value,
  onChange,
  onConfirm,
  confirmLabel = '确定',
  className = '',
}) {
  const h = React.createElement;
  const formatted = formatDateTimeInput(value);
  const [draft, setDraft] = React.useState(formatted);
  const [error, setError] = React.useState('');
  const focusedRef = React.useRef(false);
  const draftRef = React.useRef(draft);
  const inputRef = React.useRef(null);
  draftRef.current = draft;

  React.useEffect(() => {
    if (!focusedRef.current) {
      setDraft(formatted);
      setError('');
    }
  }, [formatted]);

  const commit = (text, { revertOnError = true } = {}) => {
    const trimmed = String(text ?? '').trim();
    if (!trimmed) {
      setError('');
      if (revertOnError) setDraft(formatted);
      return true;
    }
    const parsed = parseDateTimeInput(trimmed);
    if (parsed !== null) {
      setError('');
      onChange?.(parsed);
      const nextText = formatDateTimeInput(parsed);
      setDraft(nextText);
      draftRef.current = nextText;
      return true;
    }
    if (revertOnError) {
      setDraft(formatted);
      setError('');
    } else {
      setError('时间格式无效，示例：2026-12-24 16:59:59');
    }
    return false;
  };

  const handleConfirm = () => {
    focusedRef.current = false;
    const rawVal = inputRef.current && typeof inputRef.current.value === 'string'
      ? inputRef.current.value
      : draftRef.current;
    const ok = commit(rawVal, { revertOnError: false });
    if (ok) {
      onConfirm?.();
    }
  };

  const inputEl = h(Input || 'input', {
    ref: inputRef,
    type: 'text',
    inputMode: 'numeric',
    placeholder: 'YYYY-MM-DD HH:mm:ss',
    value: draft,
    className: `${className} font-mono`.trim(),
    onFocus: () => {
      focusedRef.current = true;
    },
    onChange: event => {
      const next = event?.target?.value ?? '';
      setDraft(next);
      draftRef.current = next;
      const parsed = parseDateTimeInput(next);
      if (parsed !== null) {
        setError('');
        onChange?.(parsed);
      }
    },
    onBlur: event => {
      focusedRef.current = false;
      if (!onConfirm) {
        commit(event?.target?.value ?? draftRef.current, { revertOnError: true });
      } else {
        const nextText = event?.target?.value ?? draftRef.current;
        const parsed = parseDateTimeInput(nextText);
        if (parsed !== null) {
          setError('');
          onChange?.(parsed);
          setDraft(formatDateTimeInput(parsed));
        }
      }
    },
    onKeyDown: event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        if (onConfirm) {
          handleConfirm();
        } else {
          commit(draftRef.current, { revertOnError: true });
        }
      }
    },
  });

  if (!onConfirm) {
    return inputEl;
  }

  return h(
    'div',
    { className: 'flex flex-col gap-1.5 flex-1' },
    h(
      'div',
      { className: 'flex gap-2' },
      inputEl,
      h(
        Button || 'button',
        {
          type: 'button',
          variant: 'outline',
          onMouseDown: event => event?.preventDefault?.(),
          onClick: handleConfirm,
        },
        confirmLabel
      )
    ),
    error && h('p', { role: 'alert', className: 'text-xs text-red-600' }, error)
  );
}
