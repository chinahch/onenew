import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';
import {
  normalizeNodeIds,
  filterScopeNodes,
  buildNodeScopePayload,
} from './src/user-node-scope.mjs';

test('normalizeNodeIds deduplicates, filters invalid values, and sorts numerically', () => {
  assert.deepEqual(normalizeNodeIds([10, '2', 2, 0, -5, 'abc', 7, null]), [2, 7, 10]);
  assert.deepEqual(normalizeNodeIds(null), []);
});

test('filterScopeNodes matches id, name, type, and server_name case-insensitively', () => {
  const nodes = [
    { id: 8, name: 'DMIT', server_name: 'DMIT', channel: 'yamabiko' },
    { id: 21, name: 'ATT-住宅 ①', type: 'vless', host: '104.233.228.56' },
  ];
  assert.equal(filterScopeNodes(nodes, '').length, 2);
  assert.deepEqual(filterScopeNodes(nodes, 'dmit').map(n => n.id), [8]);
  assert.deepEqual(filterScopeNodes(nodes, '#21').map(n => n.id), [21]);
  assert.deepEqual(filterScopeNodes(nodes, 'VLESS').map(n => n.id), [21]);
});

test('buildNodeScopePayload coerces boolean and normalizes node ID lists', () => {
  assert.deepEqual(buildNodeScopePayload(1, ['21', 6, 21], ['8', 8]), {
    enabled: true,
    caddy_node_ids: [6, 21],
    yamabiko_node_ids: [8],
  });
});

test('patchBundle mounts UserNodeScopeDialog and adds UserNodeScopeMenuItem', () => {
  const upstream = process.env.ONENEW_ADMIN_UPSTREAM || '../../../../xboard-admin-dist';
  const source = fs.readFileSync(path.join(upstream, 'assets/index-CEIYH7i8.js'), 'utf8');
  const patched = patchBundle(source, '');
  assert.ok(patched.includes('OnenewAdmin.UserNodeScopeDialog,{react:H,get:IL,post:RL,toast:gE}'));
  assert.ok(patched.includes('OnenewAdmin.UserNodeScopeMenuItem,{react:H,MenuItem:$st,Button:xtt,user:t.original}'));
});
