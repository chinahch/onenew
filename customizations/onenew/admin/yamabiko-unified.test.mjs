import test from 'node:test';
import assert from 'node:assert/strict';
import {
  applyYamabikoPreset,
  filterYamabikoNodes,
  peerLoadTone,
  buildYamabikoNodePayload,
  buildCombinedCommandClient,
} from './src/yamabiko-unified.mjs';

test('peerLoadTone reflects 250-peer capacity thresholds', () => {
  assert.equal(peerLoadTone(0, 250), 'ok');
  assert.equal(peerLoadTone(199, 250), 'ok');
  assert.equal(peerLoadTone(200, 250), 'warn');
  assert.equal(peerLoadTone(237, 250), 'warn');
  assert.equal(peerLoadTone(238, 250), 'err');
  assert.equal(peerLoadTone(250, 250), 'err');
});

test('applyYamabikoPreset sets UDP+QUIC and FakeTCP presets and applies suggested ports', () => {
  const base = { name: 'HK', look_name: '', look_site: '', hop_interval: '0', paths: 1 };
  const udp = applyYamabikoPreset(base, 'udp-quic', {
    host: '203.0.113.5',
    udp_port_start: 31000,
    udp_port_end: 31009,
    tcp_listen_port: 31000,
  });
  assert.equal(udp.ymbk_transport, 'udp');
  assert.equal(udp.look_mode, 'quic');
  assert.equal(udp.look_name, 'www.dell.com');
  assert.equal(udp.paths, 4);
  assert.equal(udp.hop_interval, '3m');
  assert.equal(udp.udp_port_start, 31000);
  assert.equal(udp.udp_port_end, 31009);

  const ft = applyYamabikoPreset(udp, 'faketcp', null);
  assert.equal(ft.ymbk_transport, 'faketcp');
  assert.equal(ft.look_mode, 'obfs');
  assert.equal(ft.paths, 2);
  assert.equal(ft.hop_interval, '0');
  assert.equal(ft.tcp_listen_port, 31000);
});

test('filterYamabikoNodes filters by query, server, mode, and group', () => {
  const servers = new Map([
    [1, { id: 1, name: 'isvoro-HK', host: '8.138.255.100' }],
    [2, { id: 2, name: 'DMIT', host: '198.51.100.7' }],
  ]);
  const nodes = [
    { id: 10, name: 'HK UDP', server_id: 1, ymbk_transport: 'udp', group_ids: [1, 2], look_name: 'www.bing.com' },
    { id: 11, name: 'HK FakeTCP', server_id: 1, ymbk_transport: 'faketcp', group_ids: [2], look_name: 'www.dell.com' },
    { id: 12, name: 'US Alias', server_id: 2, alias_of: 10, ymbk_transport: 'udp', group_ids: [3], alias_target_name: 'HK UDP' },
  ];
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { query: 'dmit' }).map((n) => n.id), [12]);
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { query: 'bing' }).map((n) => n.id), [10]);
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { serverId: '1', mode: 'faketcp' }).map((n) => n.id), [11]);
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { mode: 'alias' }).map((n) => n.id), [12]);
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { mode: 'udp' }).map((n) => n.id), [10]);
  assert.deepEqual(filterYamabikoNodes(nodes, servers, { groupId: '2' }).map((n) => n.id), [10, 11]);
});

test('buildYamabikoNodePayload shapes standalone and alias payloads cleanly', () => {
  const standalone = buildYamabikoNodePayload({
    mode: 'standalone',
    name: '  HK-1  ',
    server_id: '13',
    group_ids: ['1', 2],
    route_ids: ['3', 4],
    udp_port_start: '32000',
    udp_port_end: '32009',
    landing_enabled: true,
    landing_id: '67',
    landing_backup_id: '67',
    landing_rules: [
      { landing_id: '68', backup_landing_id: '69', domainsText: 'OpenAI.com, chatgpt.com\nopenai.com' },
      { landing_id: '70', domainsText: '   ' },
    ],
    ip_prefer: 'v4',
    enabled: true,
  });
  assert.equal(standalone.name, 'HK-1');
  assert.equal(standalone.server_id, 13);
  assert.deepEqual(standalone.group_ids, [1, 2]);
  assert.deepEqual(standalone.route_ids, [3, 4]);
  assert.equal(standalone.landing_enabled, true);
  assert.equal(standalone.landing_id, 67);
  assert.equal(standalone.landing_backup_id, null);
  assert.deepEqual(standalone.landing_rules, [
    { landing_id: 68, backup_landing_id: 69, domains: ['openai.com', 'chatgpt.com'] },
  ]);
  assert.equal(standalone.ip_prefer, 'v4');

  const alias = buildYamabikoNodePayload({
    mode: 'alias',
    alias_of: '10',
    name: 'HK-VIP',
    server_id: 1,
    group_ids: [5],
    enabled: false,
  });
  assert.equal(alias.alias_of, 10);
  assert.equal(alias.name, 'HK-VIP');
  assert.deepEqual(alias.group_ids, [5]);
  assert.equal(alias.enabled, false);
  assert.equal('landing_rules' in alias, false);
});

test('buildCombinedCommandClient chains Caddy and Yamabiko without duplicate HISTFILE', () => {
  const combined = buildCombinedCommandClient(
    ' unset HISTFILE; printf "%s\\n" tok | bash install.sh --token-stdin;',
    'unset HISTFILE; curl -fsSL "https://panel.example.test/api/onenew/yamabiko/server/1/master-sync.sh?token=abc" | bash'
  );
  assert.equal(
    combined,
    ' unset HISTFILE; { printf "%s\\n" tok | bash install.sh --token-stdin; } && { curl -fsSL "https://panel.example.test/api/onenew/yamabiko/server/1/master-sync.sh?token=abc" | bash; }'
  );
  assert.equal(
    buildCombinedCommandClient('', 'unset HISTFILE; curl -fsSL https://x | bash'),
    ' unset HISTFILE; curl -fsSL https://x | bash'
  );
  assert.equal(buildCombinedCommandClient('printf tok | bash', ''), '');
});
