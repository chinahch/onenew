<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { NAlert, NButton, NIcon, NInput, NInputNumber, NSelect, NTag, useMessage } from 'naive-ui'
import { Clock, Photo, Receipt, Send, Upload } from '@vicons/tabler'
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
const channel = ref('wechat')
const transactionId = ref('')
const note = ref('')
const discountCode = ref('')
const discountChecking = ref(false)
const discountPreview = ref<any>(null)
const discountError = ref('')
const previewUrl = ref('')
const dragOver = ref(false)
const error = ref('')
const successMsg = ref('')
const fileInput = ref<HTMLInputElement | null>(null)

const channelOptions = [
  { label: '微信支付', value: 'wechat' },
  { label: '支付宝', value: 'alipay' },
  { label: '银行转账', value: 'bank' },
  { label: '其他渠道', value: 'other' }
]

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

const payableCents = computed(() =>
  discountPreview.value ? Number(discountPreview.value.final_cents) : selectedPriceCents.value
)

const periodOptions = computed(() => {
  const opts = (plan.value?.periods || []).map((p: any) => ({
    label: `${p.period_label} · ${energy(p.price_cents)}`,
    value: p.period
  }))
  if (monthlyPeriod.value) {
    opts.push({
      label: `自定义月数（月付 ${energy(monthlyPeriod.value.price_cents)}/月）`,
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
    if (!(monthlyPeriod.value && Number.isInteger(m) && m >= 1 && m <= 36)) return false
  }
  return Boolean(previewUrl.value || transactionId.value.trim() || note.value.trim())
})

const recordStatusMeta = (status?: string) => {
  if (status === 'pending_review') return { label: '待确认', type: 'warning' as const }
  if (status === 'rejected') return { label: '已拒绝', type: 'error' as const }
  return { label: '已确认续期', type: 'success' as const }
}

const channelLabel = (c?: string) =>
  c === 'wechat' ? '微信支付' : c === 'alipay' ? '支付宝' : c === 'bank' ? '银行转账' : '其他渠道'

async function checkDiscount() {
  const code = discountCode.value.trim()
  discountError.value = ''
  discountPreview.value = null
  if (!code || !period.value) return
  discountChecking.value = true
  try {
    const body: Record<string, any> = { code, period: period.value }
    if (period.value === 'custom_months') {
      body.months = Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1)))
    }
    const res = await api('/api/me/ai-renew/discount-preview', {
      method: 'POST',
      body: JSON.stringify(body)
    })
    discountPreview.value = res
    discountCode.value = res.code || code.toUpperCase()
    message.success(`折扣码 ${discountCode.value} 可用：${res.label}`)
  } catch (e) {
    discountError.value = (e as Error).message || '折扣码无效'
  } finally {
    discountChecking.value = false
  }
}

function clearDiscount() {
  discountCode.value = ''
  discountPreview.value = null
  discountError.value = ''
}

watch([period, customMonths], () => {
  discountPreview.value = null
  discountError.value = ''
})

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

function readAsDataUrl(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result || ''))
    reader.onerror = () => reject(new Error('读取图片失败'))
    reader.readAsDataURL(file)
  })
}

function compressImage(dataUrl: string): Promise<string> {
  return new Promise((resolve) => {
    const img = new Image()
    img.onload = () => {
      const maxDim = 1600
      let { width, height } = img
      if (width <= maxDim && height <= maxDim && dataUrl.length < 1_500_000) {
        resolve(dataUrl)
        return
      }
      const scale = Math.min(1, maxDim / Math.max(width, height))
      width = Math.max(1, Math.round(width * scale))
      height = Math.max(1, Math.round(height * scale))
      const canvas = document.createElement('canvas')
      canvas.width = width
      canvas.height = height
      const ctx = canvas.getContext('2d')
      if (!ctx) {
        resolve(dataUrl)
        return
      }
      ctx.drawImage(img, 0, 0, width, height)
      resolve(canvas.toDataURL('image/jpeg', 0.86))
    }
    img.onerror = () => resolve(dataUrl)
    img.src = dataUrl
  })
}

async function handleFile(file: File | undefined | null) {
  if (!file) return
  if (!/^image\/(png|jpeg|jpg|webp)$/i.test(file.type)) {
    message.error('仅支持 PNG、JPG、WEBP 格式的付款截图')
    return
  }
  if (file.size > 12 * 1024 * 1024) {
    message.error('图片文件过大，请选择 12 MB 以内的截图')
    return
  }
  try {
    const raw = await readAsDataUrl(file)
    previewUrl.value = await compressImage(raw)
    error.value = ''
  } catch (e) {
    message.error((e as Error).message)
  }
}

function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  handleFile(input.files?.[0])
  input.value = ''
}

function onDrop(event: DragEvent) {
  dragOver.value = false
  handleFile(event.dataTransfer?.files?.[0])
}

function onPaste(event: ClipboardEvent) {
  const items = event.clipboardData?.items
  if (!items) return
  for (let i = 0; i < items.length; i++) {
    const item = items[i]
    if (item && item.type.startsWith('image/')) {
      handleFile(item.getAsFile())
      break
    }
  }
}

async function submit() {
  if (!canSubmit.value) return
  submitting.value = true
  error.value = ''
  successMsg.value = ''
  try {
    const payload: Record<string, any> = {
      period: period.value,
      channel: channel.value
    }
    if (period.value === 'custom_months') {
      payload.months = Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1)))
    }
    if (previewUrl.value) payload.image = previewUrl.value
    if (transactionId.value.trim()) payload.transaction_id = transactionId.value.trim()
    if (note.value.trim()) payload.note = note.value.trim()
    if (discountCode.value.trim()) payload.discount_code = discountCode.value.trim().toUpperCase()

    const res = await api('/api/me/ai-renew', {
      method: 'POST',
      body: JSON.stringify(payload)
    })
    successMsg.value = res.message || '续费申请已提交，等待管理员在面板或 Telegram 确认收款。'
    previewUrl.value = ''
    transactionId.value = ''
    note.value = ''
    clearDiscount()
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

onMounted(() => {
  load()
  window.addEventListener('paste', onPaste)
})
onUnmounted(() => {
  window.removeEventListener('paste', onPaste)
})
</script>

<template>
  <div class="page-heading">
    <div>
      <span class="eyebrow">MANUAL RENEWAL</span>
      <h1>续费申请</h1>
      <p>选择续期周期并上传付款截图（或填写交易单号），管理员将在面板或 Telegram 确认收款后为你开通。</p>
    </div>
    <n-tag round :bordered="false" type="success">
      <template #icon><n-icon :component="Receipt" /></template>
      面板 / TG 人工确认
    </n-tag>
  </div>

  <n-alert v-if="!loading && (!plan?.renew || !expiresAt)" type="info" class="space-bottom">
    {{ plan ? '当前套餐暂不支持自助续期，请联系管理员处理。' : '当前尚未分配可续期套餐，请联系管理员开通。' }}
  </n-alert>
  <n-alert v-if="successMsg" type="success" closable class="space-bottom" @close="successMsg = ''">
    {{ successMsg }}
  </n-alert>
  <n-alert v-if="error" type="error" closable class="space-bottom" @close="error = ''">
    {{ error }}
  </n-alert>

  <section class="ai-layout">
    <article class="surface ai-chat-card">
      <div class="ai-plan-strip">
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
          <strong style="color:var(--green)">{{ energy(payableCents) }}</strong>
        </div>
      </div>

      <div class="renew-form-grid">
        <div class="renew-field">
          <span class="small muted">续期周期</span>
          <n-select
            v-model:value="period"
            :options="periodOptions"
            placeholder="请选择续期周期"
            :disabled="submitting || !plan?.renew"
          />
        </div>
        <div class="renew-field">
          <span class="small muted">付款渠道</span>
          <n-select
            v-model:value="channel"
            :options="channelOptions"
            :disabled="submitting || !plan?.renew"
          />
        </div>
        <div v-if="period === 'custom_months' && monthlyPeriod" class="renew-field">
          <span class="small muted">自定义月数</span>
          <n-input-number
            v-model:value="customMonths"
            :min="1"
            :max="36"
            :precision="0"
            :disabled="submitting || !plan?.renew"
          >
            <template #suffix>个月</template>
          </n-input-number>
        </div>
        <div class="renew-field">
          <span class="small muted">交易单号（选填）</span>
          <n-input
            v-model:value="transactionId"
            clearable
            placeholder="微信/支付宝订单号"
            :disabled="submitting || !plan?.renew"
          />
        </div>
        <div class="renew-field renew-field--full">
          <span class="small muted">一次性折扣码（选填）</span>
          <div class="ai-discount-row">
            <n-input
              v-model:value="discountCode"
              clearable
              placeholder="输入折扣码后点验证"
              :disabled="submitting || !plan?.renew"
              style="max-width:240px"
              @keyup.enter="checkDiscount"
              @clear="clearDiscount"
            />
            <n-button secondary :loading="discountChecking" :disabled="submitting || !plan?.renew || !discountCode.trim()" @click="checkDiscount">验证</n-button>
          </div>
          <span v-if="discountPreview" class="small ai-discount-ok">
            已享 {{ discountPreview.label }}（减 {{ energy(discountPreview.discount_cents) }}），折后应付 <strong>{{ energy(discountPreview.final_cents) }}</strong>
          </span>
          <span v-else-if="discountError" class="small ai-discount-err">{{ discountError }}</span>
        </div>
        <div class="renew-field renew-field--full">
          <span class="small muted">备注（选填）</span>
          <n-input
            v-model:value="note"
            clearable
            placeholder="如付款人昵称、转账时间等，方便管理员核对"
            :disabled="submitting || !plan?.renew"
          />
        </div>
      </div>

      <div
        class="ai-dropzone"
        :class="{ 'is-over': dragOver, 'has-preview': !!previewUrl }"
        @dragover.prevent="dragOver = true"
        @dragleave.prevent="dragOver = false"
        @drop.prevent="onDrop"
        @click="!previewUrl && fileInput?.click()"
      >
        <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/webp" hidden @change="onFileChange" />
        <template v-if="previewUrl">
          <img :src="previewUrl" alt="付款截图预览" class="ai-preview-img" />
          <div class="ai-preview-actions">
            <n-button size="small" secondary :disabled="submitting" @click.stop="fileInput?.click()">
              <template #icon><n-icon :component="Photo" /></template>
              更换截图
            </n-button>
            <n-button size="small" secondary :disabled="submitting" @click.stop="previewUrl = ''">移除</n-button>
          </div>
        </template>
        <template v-else>
          <n-icon :component="Upload" size="26" class="ai-upload-icon" />
          <strong>点击选择、拖拽或 Ctrl+V 粘贴付款截图（推荐）</strong>
          <span class="small muted">支持 PNG / JPG / WEBP，截图将同步推送至管理员面板与 Telegram 供人工核对</span>
        </template>
      </div>

      <div style="display:flex;justify-content:flex-end">
        <n-button type="primary" size="large" :loading="submitting" :disabled="!canSubmit" @click="submit">
          <template #icon><n-icon :component="Send" /></template>
          提交续费申请
        </n-button>
      </div>
    </article>

    <article class="surface ai-history-card">
      <div class="section-heading">
        <div>
          <h2>续费申请记录</h2>
          <p class="muted">展示最近 20 条申请与确认状态</p>
        </div>
        <n-button size="small" :loading="loading" @click="load">刷新</n-button>
      </div>
      <div v-if="!records.length" class="small muted" style="padding:18px 0">暂无续费申请记录</div>
      <div v-else class="ai-record-list">
        <div v-for="rec in records" :key="rec.id" class="ai-record-item">
          <div>
            <strong>{{ energy(rec.amount_cents) }} · {{ channelLabel(rec.channel) }}</strong>
            <small v-if="rec.period_label" class="muted">周期：{{ rec.period_label }}<template v-if="rec.discount_code"> · 折扣码 {{ rec.discount_code }}</template></small>
            <small class="muted"><n-icon :component="Clock" size="12" /> {{ rec.payment_time_beijing }}</small>
            <small v-if="rec.trade_no" class="muted">订单号：{{ rec.trade_no }}</small>
            <small v-else-if="rec.transaction_id" class="muted">交易单号：{{ rec.transaction_id }}</small>
            <small v-else-if="rec.ai_summary" class="muted">{{ rec.ai_summary }}</small>
          </div>
          <n-tag size="small" round :bordered="false" :type="recordStatusMeta(rec.status).type">{{ recordStatusMeta(rec.status).label }}</n-tag>
        </div>
      </div>
    </article>
  </section>
</template>

<style scoped>
.ai-layout{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(260px,1fr);gap:20px;align-items:start}
.ai-chat-card{display:flex;flex-direction:column;gap:16px}
.ai-plan-strip{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:12px 16px;border-radius:12px;background:var(--canvas);border:1px solid var(--line)}
.ai-plan-strip>div{display:flex;flex-direction:column;gap:3px}
.ai-plan-strip strong{font-size:13px;color:var(--text)}
.renew-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.renew-field{display:flex;flex-direction:column;gap:6px}
.renew-field--full{grid-column:1/-1}
.ai-discount-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.ai-discount-ok{color:#059669}
.ai-discount-err{color:#dd5b67}
.ai-dropzone{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:22px 16px;border:1.5px dashed var(--line);border-radius:14px;background:var(--canvas);text-align:center;cursor:pointer;transition:border-color .2s,background .2s}
.ai-dropzone:hover,.ai-dropzone.is-over{border-color:var(--green);background:var(--soft)}
.ai-dropzone.has-preview{cursor:default}
.ai-upload-icon{color:var(--green)}
.ai-preview-img{max-width:100%;max-height:220px;border-radius:10px;border:1px solid var(--line)}
.ai-preview-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-top:6px}
.ai-history-card .section-heading{margin-bottom:14px}
.ai-record-list{display:flex;flex-direction:column;gap:12px}
.ai-record-item{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;padding-bottom:12px;border-bottom:1px solid var(--line)}
.ai-record-item:last-child{padding-bottom:0;border-bottom:0}
.ai-record-item strong,.ai-record-item small{display:block}
.ai-record-item small{margin-top:4px;display:flex;align-items:center;gap:4px}
@media(max-width:900px){.ai-layout,.renew-form-grid{grid-template-columns:1fr}}
</style>
