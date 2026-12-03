import test from 'node:test';
import assert from 'node:assert/strict';
import {createExitProbe,fetchExitProbe,formatCreateError,formatClockSkewWarning} from './src/landing-probe.mjs';
test('draft test uses selected machine and parsed credentials only in POST body',async()=>{
  const calls=[];await createExitProbe({post:(...args)=>{calls.push(args)},machineId:12,core:'singbox',outbound:{tag:'landing',protocol:'socks',settings:{password:'private'}}});
  assert.equal(calls[0][0],'/api/onenew/admin/exit-probes');assert.equal(calls[0][1].machine_id,12);assert.equal(calls[0][1].outbound.settings.password,'private');assert.deepEqual(calls[0][2],{baseURL:'/'});
});
test('missing machine/node and unsupported kernel refuse without network',()=>{
  const post=()=>{throw Error('network called')};
  assert.throws(()=>createExitProbe({post,core:'singbox',outbound:{}}),/选择/);
  assert.throws(()=>createExitProbe({post,nodeId:1,core:'unknown',outbound:{}}),/预览/);
  assert.throws(()=>fetchExitProbe(post,'../credential'),/编号/);
});
test('formatCreateError maps 429, 409, and 422 reasons clearly',()=>{
  assert.match(formatCreateError({response:{status:429}}),/过于频繁/);
  assert.match(formatCreateError({response:{status:409}}),/正在进行/);
  assert.match(formatCreateError({response:{status:422,data:{message:'Select a node with a current matching runtime report'}}}),/上报运行内核/);
  assert.match(formatCreateError({response:{status:422,data:{message:'Node machine unavailable'}}}),/不可用/);
  assert.match(formatCreateError({response:{status:422,data:{message:'Unsupported proxy'}}}),/不支持/);
  assert.match(formatCreateError(new Error('network')),/测试未创建/);
});
test('formatClockSkewWarning warns only when skew reaches threshold',()=>{
  assert.equal(formatClockSkewWarning(null),'');
  assert.equal(formatClockSkewWarning(-19),'');
  assert.match(formatClockSkewWarning(-172),/偏慢 172 秒.*NTP/);
  assert.match(formatClockSkewWarning(45),/偏快 45 秒.*NTP/);
});
