const endpoint='/api/onenew/admin/users/batch-destroy';

export function batchDestroyPayload(ids){
  const user_ids=[...new Set((ids||[]).map(Number))];
  if(!user_ids.length||user_ids.length>200||user_ids.some(id=>!Number.isSafeInteger(id)||id<1)){
    throw new Error('请先勾选 1–200 个有效用户');
  }
  return {user_ids};
}

export function BatchUserDeleteItem({react:R,MenuItem,ids,onOpen}){
  const h=R.createElement;
  const count=(ids||[]).length;
  return h(MenuItem,{
    disabled:count===0,
    onClick:()=>{if(count>0)onOpen?.()},
    className:'text-red-600 focus:text-red-600'
  },'批量删除',h('span',{className:count>0?'ml-2 animate-pulse font-mono text-[10px] opacity-80':'ml-2 font-mono text-[10px] opacity-80'},count>0?`(${count})`:'(请先勾选)'));
}

export function BatchUserDeleteDialog({react:R,post,ids,open,onClose,onSuccess,toast,resetSelection}){
  const h=R.createElement;
  const [busy,setBusy]=R.useState(false);
  const [error,setError]=R.useState('');
  const count=(ids||[]).length;
  R.useEffect(()=>{if(open)setError('')},[open]);
  if(!open)return null;

  const confirm=async()=>{
    setBusy(true);
    setError('');
    try{
      const payload=batchDestroyPayload(ids);
      const res=await post(endpoint,payload,{baseURL:'/'});
      const data=res?.data??res;
      const deleted=Number(data?.deleted??payload.user_ids.length);
      const skipped=Number(data?.skipped_admins??0);
      toast?.({
        title:'批量删除成功',
        description:skipped>0?`已永久删除 ${deleted} 个用户，自动跳过 ${skipped} 个管理员账号`:`已永久删除 ${deleted} 个用户`
      });
      resetSelection?.();
      onSuccess?.();
      onClose?.();
    }catch(err){
      const msg=err?.response?.data?.message||err?.message||'批量删除失败，请重试';
      setError(msg);
      toast?.({title:'批量删除失败',description:msg,variant:'destructive'});
    }finally{
      setBusy(false);
    }
  };

  return h('div',{className:'onenew-up-overlay',onClick:e=>{if(e.target===e.currentTarget&&!busy)onClose?.()}},
    h('section',{role:'alertdialog','aria-modal':true,'aria-label':'确认批量删除用户',className:'onenew-up-modal onenew-up-modal-sm'},
      h('header',{className:'onenew-up-header'},
        h('div',{className:'onenew-up-title-group'},
          h('strong',{className:'onenew-up-title'},'确认批量删除用户')),
        h('button',{type:'button',className:'onenew-up-btn onenew-up-btn-ghost',disabled:busy,onClick:onClose},'关闭')),
      h('div',{className:'onenew-up-body'},
        h('p',{className:'onenew-up-tip'},`确定要永久删除已选中的 ${count} 个用户吗？此操作不可恢复，将同步清理订单、邀请码、流量统计与工单记录（管理员账号会自动跳过）。`),
        error&&h('p',{role:'alert',className:'onenew-up-alert'},error),
        h('div',{className:'onenew-up-confirm-actions',style:{justifyContent:'flex-end'}},
          h('button',{type:'button',className:'onenew-up-btn onenew-up-btn-ghost',disabled:busy,onClick:onClose},'取消'),
          h('button',{type:'button',className:'onenew-up-btn onenew-up-btn-danger',disabled:busy||count===0,onClick:confirm},busy?'正在删除…':`确认删除 (${count})`)) )));
}
