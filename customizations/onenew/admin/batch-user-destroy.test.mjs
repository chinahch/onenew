import test from 'node:test';
import assert from 'node:assert/strict';
import {BatchUserDeleteDialog,BatchUserDeleteItem,batchDestroyPayload} from './src/batch-user-destroy.mjs';

test('batchDestroyPayload validates 1-200 unique positive user IDs',()=>{
  assert.deepEqual(batchDestroyPayload([10,'11',10]),{user_ids:[10,11]});
  assert.throws(()=>batchDestroyPayload([]),/勾选/);
  assert.throws(()=>batchDestroyPayload([0]),/勾选/);
  assert.throws(()=>batchDestroyPayload(Array.from({length:201},(_,i)=>i+1)),/勾选/);
});

test('BatchUserDeleteItem disables when selection is empty and opens dialog when selected',()=>{
  const h=(type,props,...children)=>({type,props:props||{},children:children.flat(Infinity)});
  const R={createElement:h};
  let opened=false;
  const empty=BatchUserDeleteItem({react:R,MenuItem:'item',ids:[],onOpen:()=>{opened=true}});
  assert.equal(empty.props.disabled,true);
  empty.props.onClick();
  assert.equal(opened,false);
  const ready=BatchUserDeleteItem({react:R,MenuItem:'item',ids:[1,2],onOpen:()=>{opened=true}});
  assert.equal(ready.props.disabled,false);
  ready.props.onClick();
  assert.equal(opened,true);
});

test('BatchUserDeleteDialog submits batch destroy, resets selection, and refreshes table',async()=>{
  const states=[],calls=[],toasts=[];let cursor=0,closed=false,refreshed=false,cleared=false;
  const R={
    createElement:(type,props,...children)=>({type,props:props||{},children:children.flat(Infinity)}),
    useState:init=>{const s=cursor++;if(!(s in states))states[s]=init;return [states[s],n=>{states[s]=typeof n==='function'?n(states[s]):n}]},
    useEffect:()=>{}
  };
  const render=()=>BatchUserDeleteDialog({
    react:R,
    post:async(...args)=>{calls.push(args);return {data:{deleted:2,skipped_admins:1}}},
    ids:[102,336,1],
    open:true,
    onClose:()=>{closed=true},
    onSuccess:()=>{refreshed=true},
    toast:t=>toasts.push(t),
    resetSelection:()=>{cleared=true}
  });
  const nodes=t=>{const out=[];const walk=n=>{if(!n||typeof n!=='object')return;out.push(n);n.children?.forEach(walk)};walk(t);return out};
  cursor=0;
  const tree=render();
  const confirmBtn=nodes(tree).find(n=>n.type==='button'&&n.children.some(c=>String(c).includes('确认删除')));
  assert.ok(confirmBtn);
  await confirmBtn.props.onClick();
  assert.deepEqual(calls[0],['/api/onenew/admin/users/batch-destroy',{user_ids:[102,336,1]},{baseURL:'/'}]);
  assert.equal(cleared,true);
  assert.equal(refreshed,true);
  assert.equal(closed,true);
  assert.match(toasts[0].description,/跳过 1 个管理员/);
});
