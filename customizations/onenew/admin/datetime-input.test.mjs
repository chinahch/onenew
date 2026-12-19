import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';
import { formatDateTimeInput, parseDateTimeInput, SafeDateTimeInput } from './src/datetime-input.mjs';

test('parseDateTimeInput and formatDateTimeInput handle full dates, slashes, date-only, and reject partial years', () => {
  const ts = parseDateTimeInput('2027-01-15 23:59:59');
  assert.equal(typeof ts, 'number');
  assert.equal(formatDateTimeInput(ts), '2027-01-15 23:59:59');
  assert.equal(parseDateTimeInput('2027/01/15 23:59:59'), ts);
  assert.equal(parseDateTimeInput('2027-01-15  23：59：59'), ts);
  assert.equal(parseDateTimeInput('2027年01月15日 23:59:59'), ts);
  assert.equal(parseDateTimeInput('2027-01-15'), ts);
  const pastTs = parseDateTimeInput('2024-01-20 13:59:59');
  assert.equal(typeof pastTs, 'number');
  assert.equal(formatDateTimeInput(pastTs), '2024-01-20 13:59:59');
  assert.equal(parseDateTimeInput('\u200b2024\u201101\u221220\u300013\u223659\ufe5559\ufeff'), pastTs);
  assert.equal(parseDateTimeInput('2024\u201301\u201420 13:59:59'), pastTs);
  assert.equal(parseDateTimeInput('0002-12-10 23:59:59'), null);
  assert.equal(parseDateTimeInput('2027-02-30 12:00:00'), null);
  assert.equal(parseDateTimeInput('202'), null);
  assert.equal(formatDateTimeInput(0), '');
  assert.equal(formatDateTimeInput(null), '');
});

test('SafeDateTimeInput preserves partial draft while typing and commits valid datetime on blur', () => {
  const state = [];
  let cursor = 0;
  const react = {
    createElement: (type, props) => ({ type, props }),
    useState(init) {
      const i = cursor++;
      if (!(i in state)) state[i] = typeof init === 'function' ? init() : init;
      return [state[i], next => { state[i] = typeof next === 'function' ? next(state[i]) : next; }];
    },
    useRef(init) {
      const i = cursor++;
      if (!(i in state)) state[i] = { current: init };
      return state[i];
    },
    useEffect(fn, deps) {
      const i = cursor++;
      const prev = state[i];
      if (!prev || deps.some((v, idx) => v !== prev.deps[idx])) {
        state[i] = { deps };
        fn();
      }
    },
  };
  const render = props => { cursor = 0; return SafeDateTimeInput({ react, ...props }); };
  const initial = parseDateTimeInput('2026-12-10 23:59:59');
  const changes = [];
  let node = render({ value: initial, onChange: v => changes.push(v) });
  assert.equal(node.props.type, 'text');
  assert.equal(node.props.value, '2026-12-10 23:59:59');

  node.props.onFocus();
  node.props.onChange({ target: { value: '2' } });
  node = render({ value: initial, onChange: v => changes.push(v) });
  assert.equal(node.props.value, '2');
  assert.equal(changes.length, 0);

  node.props.onChange({ target: { value: '2027-03-15 12:30:00' } });
  node = render({ value: changes.at(-1), onChange: v => changes.push(v) });
  assert.equal(changes.length, 1);
  assert.equal(formatDateTimeInput(changes[0]), '2027-03-15 12:30:00');
  node.props.onBlur({ target: { value: '2027-03-15 12:30:00' } });
  node = render({ value: changes.at(-1), onChange: v => changes.push(v) });
  assert.equal(node.props.value, '2027-03-15 12:30:00');
});

test('patchBundle replaces both controlled datetime-local inputs with SafeDateTimeInput', () => {
  const upstreamPath = process.env.ONENEW_ADMIN_UPSTREAM
    ? path.join(process.env.ONENEW_ADMIN_UPSTREAM, 'assets/index-CEIYH7i8.js')
    : new URL('../../../../xboard-admin-dist/assets/index-CEIYH7i8.js', import.meta.url);
  const source = fs.readFileSync(upstreamPath, 'utf8').replaceAll('\r\n', '\n');
  const patched = patchBundle(source, '');
  assert.equal(patched.includes('OnenewAdmin.SafeDateTimeInput'), true);
  assert.equal(patched.includes('type:"datetime-local"'), false);
});
