import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';
import { formatDateTimeInput, parseDateTimeInput, SafeDateTimeInput } from './src/datetime-input.mjs';

function makeHarness() {
  const state = [];
  let cursor = 0;
  const react = {
    createElement: (type, props, ...children) => ({ type, props: { ...props, children } }),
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
  return {
    render(props) {
      cursor = 0;
      return SafeDateTimeInput({ react, ...props });
    },
  };
}

test('parseDateTimeInput and formatDateTimeInput handle full dates, slashes, date-only, and reject partial years', () => {
  const ts = parseDateTimeInput('2027-01-15 23:59:59');
  assert.equal(typeof ts, 'number');
  assert.equal(formatDateTimeInput(ts), '2027-01-15 23:59:59');
  assert.equal(parseDateTimeInput('2027/01/15 23:59:59'), ts);
  assert.equal(parseDateTimeInput('2027-01-15'), ts);
  assert.equal(parseDateTimeInput('0002-12-10 23:59:59'), null);
  assert.equal(parseDateTimeInput('2027-02-30 12:00:00'), null);
  assert.equal(parseDateTimeInput('202'), null);
  assert.equal(formatDateTimeInput(0), '');
  assert.equal(formatDateTimeInput(null), '');
});

test('SafeDateTimeInput renders 6 auto-select segments, auto-advances, and preserves partial input', () => {
  const harness = makeHarness();
  const initial = parseDateTimeInput('2026-12-10 23:59:59');
  const changes = [];
  let tree = harness.render({ value: initial, onChange: v => changes.push(v) });
  const inputs = () => tree.props.children.filter(c => c.type === 'input');
  assert.equal(inputs().length, 6);
  assert.deepEqual(inputs().map(i => i.props.value), ['2026', '12', '10', '23', '59', '59']);

  // Wire mock refs to verify focus + select on click and auto-advance.
  const events = [];
  inputs().forEach((inp, idx) => inp.props.ref({
    focus: () => events.push(`focus:${idx}`),
    select: () => events.push(`select:${idx}`),
  }));

  let selectedOnFocus = false;
  inputs()[0].props.onFocus({ target: { select: () => { selectedOnFocus = true; } } });
  assert.equal(selectedOnFocus, true);

  // Typing partial year '2' does NOT fire onChange or reset to 1968.
  inputs()[0].props.onChange({ target: { value: '2' } });
  tree = harness.render({ value: initial, onChange: v => changes.push(v) });
  assert.equal(inputs()[0].props.value, '2');
  assert.equal(changes.length, 0);

  // Completing 4-digit year commits and auto-advances focus+select to month segment (index 1).
  inputs()[0].props.onChange({ target: { value: '2027' } });
  tree = harness.render({ value: changes.at(-1), onChange: v => changes.push(v) });
  assert.equal(changes.length, 1);
  assert.equal(formatDateTimeInput(changes[0]), '2027-12-10 23:59:59');
  assert.ok(events.includes('focus:1') && events.includes('select:1'));

  // Pasting full datetime updates all 6 segments at once.
  inputs()[1].props.onPaste({
    preventDefault() {},
    clipboardData: { getData: () => '2028-03-15 08:30:00' },
  });
  tree = harness.render({ value: changes.at(-1), onChange: v => changes.push(v) });
  assert.deepEqual(inputs().map(i => i.props.value), ['2028', '03', '15', '08', '30', '00']);
  assert.equal(formatDateTimeInput(changes.at(-1)), '2028-03-15 08:30:00');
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
