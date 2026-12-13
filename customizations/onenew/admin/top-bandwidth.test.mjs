import test from 'node:test';
import assert from 'node:assert/strict';
import { formatBps, TopBandwidthBar } from './src/top-bandwidth.mjs';

test('formatBps formats bps, Kbps, Mbps, and Gbps cleanly', () => {
  assert.equal(formatBps(0), '0 bps');
  assert.equal(formatBps(850), '850 bps');
  assert.equal(formatBps(12500), '12.5 Kbps');
  assert.equal(formatBps(15_400_000), '15.40 Mbps');
  assert.equal(formatBps(1_250_000_000), '1.25 Gbps');
});

test('TopBandwidthBar fetches top-bandwidth and renders top 3 users with nodes', async () => {
  const states = [];
  const effects = [];
  const react = {
    createElement: (type, props, ...children) => ({ type, props: { ...(props || {}), children } }),
    useState: (init) => {
      const idx = states.length;
      states.push(typeof init === 'function' ? init() : init);
      return [states[idx], (v) => { states[idx] = typeof v === 'function' ? v(states[idx]) : v; }];
    },
    useEffect: (fn) => { effects.push(fn); },
  };
  let calledUrl = '';
  const get = async (url) => {
    calledUrl = url;
    return {
      data: [
        { user_id: 10, email: 'alice@test.com', total_bps: 12_500_000, nodes: [{ server_id: 1, name: 'US-1', bps: 10_000_000 }, { server_id: 2, name: 'HK-1', bps: 2_500_000 }] },
        { user_id: 20, email: 'bob@test.com', total_bps: 3_200_000, nodes: [{ server_id: 1, name: 'US-1', bps: 3_200_000 }] },
      ],
    };
  };

  const render = () => {
    let cursor = 0;
    const r = {
      ...react,
      useState: (init) => {
        const idx = cursor++;
        if (idx >= states.length) states.push(typeof init === 'function' ? init() : init);
        return [states[idx], (v) => { states[idx] = typeof v === 'function' ? v(states[idx]) : v; }];
      },
    };
    return TopBandwidthBar({ react: r, get });
  };

  render();
  assert.equal(effects.length, 2);
  effects[0]();
  await new Promise((r) => setTimeout(r, 10));

  assert.equal(calledUrl, '/api/onenew/admin/traffic/top-bandwidth');
  const text = JSON.stringify(render());
  assert.ok(text.includes('alice@test.com'));
  assert.ok(text.includes('12.50 Mbps'));
  assert.ok(text.includes('US-1 (10.00 Mbps)'));
  assert.ok(text.includes('bob@test.com'));
});
