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

/**
 * Local-draft text datetime input replacing controlled <input type="datetime-local">
 * so typing partial years/months never resets the field or jumps the cursor.
 */
export function SafeDateTimeInput({ react: React, Input, value, onChange, className = '' }) {
  const h = React.createElement;
  const formatted = formatDateTimeInput(value);
  const [draft, setDraft] = React.useState(formatted);
  const focusedRef = React.useRef(false);

  React.useEffect(() => {
    if (!focusedRef.current) {
      setDraft(formatted);
    }
  }, [formatted]);

  const commit = text => {
    const parsed = parseDateTimeInput(text);
    if (parsed !== null) {
      onChange?.(parsed);
      setDraft(formatDateTimeInput(parsed));
      return true;
    }
    setDraft(formatted);
    return false;
  };

  return h(Input || 'input', {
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
      const parsed = parseDateTimeInput(next);
      if (parsed !== null) {
        onChange?.(parsed);
      }
    },
    onBlur: event => {
      focusedRef.current = false;
      commit(event?.target?.value ?? draft);
    },
    onKeyDown: event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        commit(draft);
      }
    },
  });
}
