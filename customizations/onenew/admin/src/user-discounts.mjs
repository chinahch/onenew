const API_BASE = '/api/onenew/admin/user-discounts';

let activeListener = null;

export function openUserDiscountModal(user) {
  if (typeof activeListener === 'function') {
    activeListener(user);
  }
}

const STATUS_META = {
  unused: { label: '未使用', bg: 'rgba(16,185,129,0.12)', color: '#059669' },
  pending: { label: '审核锁定', bg: 'rgba(245,158,11,0.12)', color: '#d97706' },
  used: { label: '已使用', bg: 'rgba(100,116,139,0.14)', color: '#475569' },
  expired: { label: '已过期', bg: 'rgba(239,68,68,0.10)', color: '#dc2626' },
  revoked: { label: '已作废', bg: 'rgba(148,163,184,0.14)', color: '#64748b' },
};

function fmtTime(iso) {
  if (!iso) return '长期有效';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString('zh-CN', { hour12: false });
}

function copyText(text, toast) {
  const done = () => toast?.success ? toast.success(`已复制折扣码：${text}`) : toast?.({ title: '已复制折扣码', description: text });
  if (navigator?.clipboard?.writeText) {
    navigator.clipboard.writeText(text).then(done).catch(() => {});
  }
}

export function UserDiscountCodeMenuItem({ react: R, MenuItem, Button, user }) {
  const h = R.createElement;
  return h(
    MenuItem,
    {
      onSelect: () => openUserDiscountModal(user),
      className: 'p-0',
    },
    h(
      Button,
      {
        variant: 'ghost',
        className: 'w-full justify-start px-2 py-1.5',
      },
      h('span', { className: 'mr-2 inline-flex items-center justify-center text-sm', 'aria-hidden': 'true' }, '🏷️'),
      '发放折扣码'
    )
  );
}

export function UserDiscountCodeDialog({ react: R, get, post, toast }) {
  const h = R.createElement;
  const [user, setUser] = R.useState(null);
  const [items, setItems] = R.useState([]);
  const [loading, setLoading] = R.useState(false);
  const [submitting, setSubmitting] = R.useState(false);
  const [error, setError] = R.useState('');
  const [type, setType] = R.useState('percent');
  const [value, setValue] = R.useState('20');
  const [expiresDays, setExpiresDays] = R.useState('30');
  const [customCode, setCustomCode] = R.useState('');
  const [remark, setRemark] = R.useState('');
  const [createdItem, setCreatedItem] = R.useState(null);

  const loadList = R.useCallback(async (uid) => {
    if (!uid) return;
    setLoading(true);
    setError('');
    try {
      const res = await get(`${API_BASE}?user_id=${encodeURIComponent(uid)}`, { baseURL: '/' });
      const data = res?.data ?? res;
      setItems(Array.isArray(data?.items) ? data.items : []);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || '加载折扣码列表失败');
    } finally {
      setLoading(false);
    }
  }, [get]);

  R.useEffect(() => {
    activeListener = (targetUser) => {
      setUser(targetUser || null);
      setCreatedItem(null);
      setError('');
      setCustomCode('');
      setRemark('');
      if (targetUser?.id) {
        loadList(targetUser.id);
      }
    };
    return () => {
      if (activeListener) activeListener = null;
    };
  }, [loadList]);

  if (!user) return null;

  const close = () => {
    if (!submitting) {
      setUser(null);
      setCreatedItem(null);
    }
  };

  const handleCreate = async (e) => {
    e?.preventDefault?.();
    const numVal = Number(value);
    if (!Number.isFinite(numVal) || numVal <= 0) {
      setError(type === 'percent' ? '请输入 1–99 之间的折扣百分比' : '请输入大于 0 的减免金额（元）');
      return;
    }
    setSubmitting(true);
    setError('');
    try {
      const res = await post(
        API_BASE,
        {
          user_id: user.id,
          type,
          value: numVal,
          expires_days: expiresDays === '' ? 0 : Number(expiresDays),
          code: customCode.trim() || undefined,
          remark: remark.trim() || undefined,
        },
        { baseURL: '/' }
      );
      const data = res?.data ?? res;
      const item = data?.item || null;
      setCreatedItem(item);
      setCustomCode('');
      setRemark('');
      if (item?.code) {
        copyText(item.code, toast);
      }
      await loadList(user.id);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || '生成折扣码失败');
    } finally {
      setSubmitting(false);
    }
  };

  const handleRevoke = async (id) => {
    setError('');
    try {
      await post(`${API_BASE}/${id}/revoke`, {}, { baseURL: '/' });
      toast?.success ? toast.success('折扣码已作废') : toast?.({ title: '已作废' });
      await loadList(user.id);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || '作废失败');
    }
  };

  const inputStyle = {
    width: '100%',
    height: '34px',
    padding: '0 10px',
    borderRadius: '6px',
    border: '1px solid #d1d5db',
    fontSize: '13px',
    background: '#fff',
    color: '#111827',
  };

  return h(
    'div',
    {
      className: 'onenew-up-overlay',
      onClick: (e) => {
        if (e.target === e.currentTarget) close();
      },
    },
    h(
      'section',
      {
        role: 'dialog',
        'aria-modal': true,
        'aria-label': '发放指定用户一次性折扣码',
        className: 'onenew-up-modal',
        style: { maxWidth: '580px', width: '94vw' },
      },
      h(
        'header',
        { className: 'onenew-up-header' },
        h(
          'div',
          { className: 'onenew-up-title-group' },
          h('strong', { className: 'onenew-up-title' }, '发放指定用户一次性折扣码'),
          h(
            'span',
            { style: { fontSize: '12px', color: '#6b7280', marginLeft: '8px' } },
            `UID #${user.id} · ${user.email || ''}`
          )
        ),
        h('button', { type: 'button', className: 'onenew-up-btn onenew-up-btn-ghost', onClick: close }, '关闭')
      ),
      h(
        'div',
        { className: 'onenew-up-body', style: { display: 'flex', flexDirection: 'column', gap: '14px', maxHeight: '78vh', overflowY: 'auto' } },
        h(
          'form',
          {
            onSubmit: handleCreate,
            style: {
              display: 'grid',
              gridTemplateColumns: '1fr 1fr',
              gap: '10px',
              padding: '12px',
              borderRadius: '8px',
              background: '#f9fafb',
              border: '1px solid #e5e7eb',
            },
          },
          h(
            'label',
            { style: { display: 'flex', flexDirection: 'column', gap: '4px', fontSize: '12px', color: '#374151' } },
            '折扣类型',
            h(
              'select',
              { value: type, onChange: (e) => { setType(e.target.value); setValue(e.target.value === 'percent' ? '20' : '5'); }, style: inputStyle },
              h('option', { value: 'percent' }, '按比例减免（%）'),
              h('option', { value: 'amount' }, '固定金额减免（元）')
            )
          ),
          h(
            'label',
            { style: { display: 'flex', flexDirection: 'column', gap: '4px', fontSize: '12px', color: '#374151' } },
            type === 'percent' ? '减免比例（1–99%，如 20 = 8折）' : '减免金额（人民币元，如 5）',
            h('input', {
              type: 'number',
              min: type === 'percent' ? '1' : '0.01',
              max: type === 'percent' ? '99' : '10000',
              step: type === 'percent' ? '1' : '0.01',
              value,
              onChange: (e) => setValue(e.target.value),
              style: inputStyle,
            })
          ),
          h(
            'label',
            { style: { display: 'flex', flexDirection: 'column', gap: '4px', fontSize: '12px', color: '#374151' } },
            '有效期（天，0 或留空为长期）',
            h('input', {
              type: 'number',
              min: '0',
              max: '3650',
              step: '1',
              value: expiresDays,
              onChange: (e) => setExpiresDays(e.target.value),
              style: inputStyle,
            })
          ),
          h(
            'label',
            { style: { display: 'flex', flexDirection: 'column', gap: '4px', fontSize: '12px', color: '#374151' } },
            '自定义码（留空自动生成）',
            h('input', {
              type: 'text',
              placeholder: '如 VIP2026（留空自动生成）',
              maxLength: 32,
              value: customCode,
              onChange: (e) => setCustomCode(e.target.value),
              style: inputStyle,
            })
          ),
          h(
            'label',
            { style: { gridColumn: '1 / -1', display: 'flex', flexDirection: 'column', gap: '4px', fontSize: '12px', color: '#374151' } },
            '备注（可选）',
            h('input', {
              type: 'text',
              placeholder: '如：老客补偿 / 续费优惠',
              maxLength: 120,
              value: remark,
              onChange: (e) => setRemark(e.target.value),
              style: inputStyle,
            })
          ),
          h(
            'div',
            { style: { gridColumn: '1 / -1', display: 'flex', justifyContent: 'flex-end', gap: '8px' } },
            h(
              'button',
              { type: 'submit', className: 'onenew-up-btn onenew-up-btn-primary', disabled: submitting },
              submitting ? '生成中…' : '生成一次性折扣码'
            )
          )
        ),
        createdItem &&
          h(
            'div',
            {
              style: {
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                gap: '10px',
                padding: '10px 12px',
                borderRadius: '8px',
                background: 'rgba(16,185,129,0.1)',
                border: '1px solid rgba(16,185,129,0.35)',
                fontSize: '13px',
              },
            },
            h(
              'div',
              null,
              h('strong', { style: { fontFamily: 'monospace', fontSize: '15px', color: '#047857' } }, createdItem.code),
              h('span', { style: { marginLeft: '8px', color: '#065f46' } }, `${createdItem.label} · 仅限该用户使用 1 次`)
            ),
            h(
              'button',
              {
                type: 'button',
                className: 'onenew-up-btn onenew-up-btn-ghost',
                onClick: () => copyText(createdItem.code, toast),
              },
              '复制'
            )
          ),
        error && h('p', { role: 'alert', className: 'onenew-up-alert' }, error),
        h(
          'div',
          null,
          h(
            'div',
            { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' } },
            h('strong', { style: { fontSize: '13px', color: '#111827' } }, `已发放记录（${items.length}）`),
            h(
              'button',
              { type: 'button', className: 'onenew-up-btn onenew-up-btn-ghost', disabled: loading, onClick: () => loadList(user.id) },
              loading ? '刷新中…' : '刷新'
            )
          ),
          !items.length
            ? h('p', { style: { fontSize: '12px', color: '#6b7280', margin: '8px 0' } }, loading ? '加载中…' : '暂未给该用户发放过折扣码')
            : h(
                'div',
                { style: { display: 'flex', flexDirection: 'column', gap: '8px' } },
                items.map((item) => {
                  const meta = STATUS_META[item.status] || STATUS_META.unused;
                  return h(
                    'div',
                    {
                      key: item.id,
                      style: {
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        gap: '10px',
                        padding: '8px 10px',
                        borderRadius: '8px',
                        border: '1px solid #e5e7eb',
                        background: '#fff',
                        fontSize: '12px',
                      },
                    },
                    h(
                      'div',
                      { style: { display: 'flex', flexDirection: 'column', gap: '2px', minWidth: 0 } },
                      h(
                        'div',
                        { style: { display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
                        h('strong', { style: { fontFamily: 'monospace', fontSize: '13px' } }, item.code),
                        h('span', { style: { color: '#374151', fontWeight: 600 } }, item.label),
                        h(
                          'span',
                          {
                            style: {
                              padding: '1px 7px',
                              borderRadius: '999px',
                              fontSize: '11px',
                              fontWeight: 600,
                              background: meta.bg,
                              color: meta.color,
                            },
                          },
                          meta.label
                        )
                      ),
                      h(
                        'div',
                        { style: { color: '#6b7280', fontSize: '11px' } },
                        `有效期：${fmtTime(item.expires_at)}` +
                          (item.used_at ? ` · 已用于 ${fmtTime(item.used_at)}` : '') +
                          (item.used_trade_no ? ` · 订单 ${item.used_trade_no}` : '') +
                          (item.remark ? ` · ${item.remark}` : '')
                      )
                    ),
                    h(
                      'div',
                      { style: { display: 'flex', gap: '6px', flexShrink: 0 } },
                      item.status === 'unused' &&
                        h(
                          'button',
                          {
                            type: 'button',
                            className: 'onenew-up-btn onenew-up-btn-ghost',
                            onClick: () => copyText(item.code, toast),
                          },
                          '复制'
                        ),
                      item.status === 'unused' &&
                        h(
                          'button',
                          {
                            type: 'button',
                            className: 'onenew-up-btn onenew-up-btn-danger',
                            onClick: () => handleRevoke(item.id),
                          },
                          '作废'
                        )
                    )
                  );
                })
              )
        )
      )
    )
  );
}
