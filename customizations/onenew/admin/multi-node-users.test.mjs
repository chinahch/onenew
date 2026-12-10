import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';
import { fetchMultiNodeUsers, MultiNodeUsersButton } from './src/multi-node-users.mjs';

const element = (type, props, ...children) => ({ type, props: { ...props, ...(children.length ? { children } : {}) } });
function nodes(tree) {
  const out = [];
  const walk = n => {
    if (!n || typeof n !== 'object') return;
    if (Array.isArray(n)) { n.forEach(walk); return; }
    out.push(n);
    walk(n.props?.children);
  };
  walk(tree);
  return out;
}
function text(tree) {
  if (tree === null || tree === undefined || tree === false) return '';
  if (typeof tree !== 'object') return String(tree);
  if (Array.isArray(tree)) return tree.map(text).join(' ');
  return text(tree.props?.children);
}
function hooks() {
  const state = [], pending = [];
  let cursor = 0;
  const react = {
    Fragment: 'Fragment',
    createElement: element,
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
    useEffect(effect, deps) {
      const i = cursor++;
      const prev = state[i];
      if (!prev || deps.some((v, idx) => v !== prev.deps[idx])) {
        state[i] = { deps, cleanup: prev?.cleanup };
        pending.push(() => { state[i].cleanup?.(); state[i].cleanup = effect(); });
      }
    },
  };
  return {
    react,
    render(comp, props) { cursor = 0; return comp({ ...props, react }); },
    effects() { while (pending.length) pending.shift()(); },
    cleanup() { for (const entry of state) entry?.cleanup?.(); },
  };
}
const tick = () => new Promise(resolve => setImmediate(resolve));

test('fetchMultiNodeUsers validates threshold and sends min_nodes query param', async () => {
  const calls = [];
  await fetchMultiNodeUsers({ get: async (...args) => { calls.push(args); return {}; }, minNodes: 3 });
  assert.deepEqual(calls, [['/api/onenew/admin/traffic/multi-node', { baseURL: '/', params: { min_nodes: 3 } }]]);
  assert.throws(() => fetchMultiNodeUsers({ get: async () => ({}), minNodes: 1 }));
});

test('MultiNodeUsersButton opens modal, renders multi-node users, and cleans up auto-refresh', async () => {
  const runner = hooks();
  const requests = [];
  const get = async (url, opts) => {
    requests.push([url, opts]);
    return {
      min_nodes: opts.params.min_nodes,
      active_users: 12,
      multi_node_users: 1,
      checked_at: '2026-12-10T09:45:00Z',
      timezone: 'Asia/Shanghai',
      data: [{
        user_id: 397,
        email: '1937239302@qq.com',
        remarks: 'VIP',
        node_count: 2,
        ip_count: 2,
        nodes: [
          { server_id: 34, name: 'US 1', type: 'vless', ips: ['1.1.1.1'], device_count: 1 },
          { server_id: 31, name: 'US Stream', type: 'vless', ips: ['2.2.2.2'], device_count: 1 },
        ],
      }],
    };
  };
  let tree = runner.render(MultiNodeUsersButton, { get });
  const btn = nodes(tree).find(n => n.type === 'button' && text(n) === '多节点并发');
  assert.ok(btn);
  btn.props.onClick();
  tree = runner.render(MultiNodeUsersButton, { get });
  runner.effects();
  await tick();
  tree = runner.render(MultiNodeUsersButton, { get });
  assert.equal(requests.length, 1);
  assert.equal(requests[0][1].params.min_nodes, 2);
  assert.match(text(tree), /1937239302@qq\.com/);
  assert.match(text(tree), /2 个节点/);
  assert.match(text(tree), /US 1/);
  assert.match(text(tree), /US Stream/);
  runner.cleanup();
});

test('patchBundle mounts MultiNodeUsersButton in node management toolbar', () => {
  const upstreamPath = process.env.ONENEW_ADMIN_UPSTREAM
    ? path.join(process.env.ONENEW_ADMIN_UPSTREAM, 'assets/index-CEIYH7i8.js')
    : new URL('../../../../xboard-admin-dist/assets/index-CEIYH7i8.js', import.meta.url);
  const source = fs.readFileSync(upstreamPath, 'utf8').replaceAll('\r\n', '\n');
  const patched = patchBundle(source, '');
  assert.equal(patched.includes('OnenewAdmin.MultiNodeUsersButton'), true);
});
