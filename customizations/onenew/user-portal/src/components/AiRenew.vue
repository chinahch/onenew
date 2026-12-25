<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { NAlert, NButton, NIcon, NInputNumber, NSelect, NTag, useMessage } from 'naive-ui'
import { Clock, Receipt, Send } from '@vicons/tabler'
import { api, stamp } from '../api'
import { energy, energyName } from '../energy'

defineProps<{ me: any }>()
const emit = defineEmits<{ changed: []; navigate: [string] }>()
const message = useMessage()

const loading = ref(true)
const submitting = ref(false)
const plan = ref<any>(null)
const expiresAt = ref<string | null>(null)
const records = ref<any[]>([])
const period = ref('')
const customMonths = ref<number>(1)
const error = ref('')
const successMsg = ref('')

const monthlyPeriod = computed(() =>
  (plan.value?.periods || []).find((p: any) => p.period === 'monthly' && Number(p.price_cents) > 0) || null
)

const customExpectedCents = computed(() => {
  if (!monthlyPeriod.value) return 0
  const m = Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1)))
  return Number(monthlyPeriod.value.price_cents) * m
})

const selectedPriceCents = computed(() => {
  if (period.value === 'custom_months') return customExpectedCents.value
  const match = (plan.value?.periods || []).find((p: any) => p.period === period.value)
  return match ? Number(match.price_cents) : 0
})

const periodOptions = computed(() => {
  const opts = (plan.value?.periods || []).map((p: any) => ({
    label: `${p.period_label} · ${energy(p.price_cents)}`,
    value: p.period
  }))
  if (monthlyPeriod.value) {
    opts.push({
      label: `自定义月数（${energy(monthlyPeriod.value.price_cents)}/月）`,
      value: 'custom_months'
    })
  }
  return opts
})

const canSubmit = computed(() => {
  if (!(plan.value?.renew && expiresAt.value && period.value && !submitting.value)) {
    return false
  }
  if (period.value === 'custom_months') {
    const m = Number(customMonths.value)
    return Boolean(monthlyPeriod.value && Number.isInteger(m) && m >= 1 && m <= 36)
  }
  return true
})

const recordStatusMeta = (status?: string) => {
  if (status === 'pending_review') return { label: '待确认', type: 'warning' as const }
  if (status === 'rejected') return { label: '已拒绝', type: 'error' as const }
  return { label: '已确认续期', type: 'success' as const }
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api('/api/me/ai-renew')
    plan.value = data.plan || null
    expiresAt.value = data.expires_at || null
    records.value = Array.isArray(data.records) ? data.records : []
    if (!period.value && data.plan?.periods?.length) {
      period.value = data.plan.periods[0].period
    }
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    loading.value = false
  }
}

async function submit() {
  if (!canSubmit.value) return
  submitting.value = true
  error.value = ''
  successMsg.value = ''
  try {
    const payload: Record<string, any> = { period: period.value }
    if (period.value === 'custom_months') {
      payload.months = Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1)))
    }
    const res = await api('/api/me/ai-renew', {
      method: 'POST',
      body: JSON.stringify(payload)
    })
    successMsg.value = res.message || '续费申请已提交，等待管理员确认。'
    message.success('续费申请已提交，等待管理员确认')
    await load()
    emit('changed')
  } catch (e) {
    error.value = (e as Error).message || '提交失败'
    message.error(error.value)
  } finally {
    submitting.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">RENEWAL</span>
      <h1>续费申请</h1>
      <p>选择续期时间后提交申请，管理员确认后即可开通。</p>
    </div>
    <n-tag round :bordered="false" type="success">
      <template #icon><n-icon :component="Receipt" /></template>
      面板 / TG 确认
    </n-tag>
  </div>

  <n-alert v-if="!loading && (!plan?.renew || !expiresAt)" type="info" class="space-bottom">
    {{ plan ? '当前套餐暂不支持续期申请，请联系管理员处理。' : '当前尚未分配可续期套餐，请联系管理员开通。' }}
  </n-alert>
  <n-alert v-if="successMsg" type="success" closable class="space-bottom" @close="successMsg = ''">
    {{ successMsg }}
  </n-alert>
  <n-alert v-if="error" type="error" closable class="space-bottom" @close="error = ''">
    {{ error }}
  </n-alert>

  <section class="renew-layout">
    <article class="surface renew-card">
      <div class="renew-plan-strip">
        <div>
          <span class="small muted">当前套餐</span>
          <strong>{{ energyName(plan?.name) || '未分配' }}</strong>
        </div>
        <div>
          <span class="small muted">当前到期时间</span>
          <strong>{{ expiresAt ? stamp(expiresAt) : '无到期时间' }}</strong>
        </div>
        <div>
          <span class="small muted">本次应付金额</span>
          <strong style="color:var(--green)">{{ energy(selectedPriceCents) }}</strong>
        </div>
      </div>

      <div class="renew-field">
        <span class="small muted">选择续期时间</span>
        <n-select
          v-model:value="period"
          size="large"
          :options="periodOptions"
          placeholder="请选择续期时间"
          :disabled="submitting || !plan?.renew"
        />
      </div>

      <div v-if="period === 'custom_months' && monthlyPeriod" class="renew-field">
        <span class="small muted">自定义月数</span>
        <n-input-number
          v-model:value="customMonths"
          size="large"
          :min="1"
          :max="36"
          :precision="0"
          :disabled="submitting || !plan?.renew"
          style="max-width:220px"
        >
          <template #suffix>个月</template>
        </n-input-number>
      </div>

      <div class="renew-submit-row">
        <n-button type="primary" size="large" :loading="submitting" :disabled="!canSubmit" @click="submit">
          <template #icon><n-icon :component="Send" /></template>
          提交续费申请
        </n-button>
      </div>
    </article>

    <article class="surface renew-history-card">
      <div class="section-heading">
        <div>
          <h2>续费记录</h2>
          <p class="muted">展示最近 20 条申请与确认状态</p>
        </div>
        <n-button size="small" :loading="loading" @click="load">刷新</n-button>
      </div>
      <div v-if="!records.length" class="small muted" style="padding:18px 0">暂无续费申请记录</div>
      <div v-else class="renew-record-list">
        <div v-for="rec in records" :key="rec.id" class="renew-record-item">
          <div>
            <strong>{{ rec.period_label || '续费' }} · {{ energy(rec.amount_cents) }}</strong>
            <small class="muted"><n-icon :component="Clock" size="12" /> {{ rec.payment_time_beijing }}</small>
            <small v-if="rec.trade_no" class="muted">订单号：{{ rec.trade_no }}</small>
          </div>
          <n-tag size="small" round :bordered="false" :type="recordStatusMeta(rec.status).type">{{ recordStatusMeta(rec.status).label }}</n-tag>
        </div>
      </div>
    </article>
  </section>
</template>

<style scoped>
.renew-layout{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(260px,1fr);gap:20px;align-items:start}
.renew-card{display:flex;flex-direction:column;gap:18px}
.renew-plan-strip{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:12px 16px;border-radius:12px;background:var(--canvas);border:1px solid var(--line)}
.renew-plan-strip>div{display:flex;flex-direction:column;gap:3px}
.renew-plan-strip strong{font-size:13px;color:var(--text)}
.renew-field{display:flex;flex-direction:column;gap:8px}
.renew-submit-row{display:flex;justify-content:flex-end;padding-top:4px}
.renew-history-card .section-heading{margin-bottom:14px}
.renew-record-list{display:flex;flex-direction:column;gap:12px}
.renew-record-item{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;padding-bottom:12px;border-bottom:1px solid var(--line)}
.renew-record-item:last-child{padding-bottom:0;border-bottom:0}
.renew-record-item strong,.renew-record-item small{display:block}
.renew-record-item small{margin-top:4px;display:flex;align-items:center;gap:4px}
@media(max-width:900px){.renew-layout{grid-template-columns:1fr}}
</style>
