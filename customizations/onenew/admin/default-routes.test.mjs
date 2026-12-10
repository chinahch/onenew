import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { patchBundle } from './patch.mjs';

test('patchBundle pre-selects 新闻/敏感/BT routes in create-node modal', () => {
  const upstreamPath = process.env.ONENEW_ADMIN_UPSTREAM
    ? path.join(process.env.ONENEW_ADMIN_UPSTREAM, 'assets/index-CEIYH7i8.js')
    : new URL('../../../../xboard-admin-dist/assets/index-CEIYH7i8.js', import.meta.url);
  const source = fs.readFileSync(upstreamPath, 'utf8').replaceAll('\r\n', '\n');
  const patched = patchBundle(source, '');
  assert.equal(patched.includes('["新闻","敏感","BT"].includes(e.label)'), true);
  assert.equal(patched.includes('x.setValue("route_ids",t)'), true);
});
