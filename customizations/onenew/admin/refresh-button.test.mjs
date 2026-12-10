import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';
import { RefreshButton } from './src/refresh-button.mjs';

test('RefreshButton triggers onRefresh and invalidates queryKeys while showing loading state', async () => {
  const state = [];
  let cursor = 0;
  const react = {
    createElement: (type, props, ...children) => ({ type, props: { ...props, children } }),
    useState(init) {
      const i = cursor++;
      if (!(i in state)) state[i] = typeof init === 'function' ? init() : init;
      return [state[i], next => { state[i] = typeof next === 'function' ? next(state[i]) : next; }];
    },
  };
  let refreshed = 0;
  const invalidated = [];
  const render = () => {
    cursor = 0;
    return RefreshButton({
      react,
      onRefresh: async () => { refreshed += 1; },
      useQueryClient: () => ({ invalidateQueries: opts => { invalidated.push(opts.queryKey); } }),
      queryKeys: [['nodeList'], ['machineList']],
    });
  };
  const btn = render();
  assert.equal(btn.type, 'button');
  await btn.props.onClick();
  assert.equal(refreshed, 1);
  assert.deepEqual(invalidated, [['nodeList'], ['machineList']]);
});

test('patchBundle disables auto-refresh and adds RefreshButton on Node and Server management pages', () => {
  const upstreamPath = process.env.ONENEW_ADMIN_UPSTREAM
    ? path.join(process.env.ONENEW_ADMIN_UPSTREAM, 'assets/index-CEIYH7i8.js')
    : new URL('../../../../xboard-admin-dist/assets/index-CEIYH7i8.js', import.meta.url);
  const source = fs.readFileSync(upstreamPath, 'utf8').replaceAll('\r\n', '\n');
  const patched = patchBundle(source, '');
  assert.equal(patched.includes('refetchInterval:!g&&3e4'), false);
  assert.equal(patched.includes('refetchInterval:6e4,refetchOnMount:"always",refetchOnWindowFocus:"always"'), false);
  assert.equal(patched.includes('OnenewAdmin.RefreshButton,{react:H,onRefresh:h'), true);
  assert.equal(patched.includes('OnenewAdmin.RefreshButton,{react:H,onRefresh:t}'), true);
});
