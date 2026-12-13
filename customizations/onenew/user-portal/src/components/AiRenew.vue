<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { NAlert, NButton, NIcon, NInput, NInputNumber, NSelect, NTag, useMessage } from 'naive-ui'
import { Check, Clock, Photo, Receipt, Send, Upload } from '@vicons/tabler'
import { api, stamp } from '../api'
import { energy, energyName } from '../energy'

interface ChatItem {
  id: number
  role: 'ai' | 'user'
  status?: 'success' | 'pending' | 'error' | 'loading'
  text: string
  image?: string
  meta?: Record<string, string>
}

defineProps<{ me: any }>()
const emit = defineEmits<{ changed: []; navigate: [string] }>()
const message = useMessage()

const loading = ref(true)
const submitting = ref(false)
const enabled = ref(true)
const plan = ref<any>(null)
const expiresAt = ref<string | null>(null)
const records = ref<any[]>([])
const period = ref('auto')
const customMonths = ref<number>(2)
const discountCode = ref('')
const discountChecking = ref(false)
const discountPreview = ref<any>(null)
const discountError = ref('')
const previewUrl = ref('')
const dragOver = ref(false)
const error = ref('')
const fileInput = ref<HTMLInputElement | null>(null)

let msgSeq = 1
const messages = ref<ChatItem[]>([
  {
    id: msgSeq++,
    role: 'ai',
    text: '你好！我是 AI 自助续费助手（仅具备当前账号的续费核验权限）。请上传 30 分钟内（北京时间）的付款成功截图，我将自动识别付款时间与金额并为你完成续费。'
  }
])

const monthlyPeriod = computed(() =>
  (plan.value?.periods || []).find((p: any) => p.period === 'monthly' && Number(p.price_cents) > 0) || null
)

const customExpectedCents = computed(() => {
  if (!monthlyPeriod.value) return 0
  const m = Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1)))
  return Number(monthlyPeriod.value.price_cents) * m
})

const periodOptions = computed(() => {
  const base = [{ label: '自动按金额匹配周期', value: 'auto' }]
  if (!plan.value?.periods?.length) return base
  const opts = [
    ...base,
    ...plan.value.periods.map((p: any) => ({
      label: `${p.period_label} · ${energy(p.price_cents)}`,
      value: p.period
    }))
  ]
  if (monthlyPeriod.value) {
    opts.push({
      label: `自定义月数（月付 ${energy(monthlyPeriod.value.price_cents)}/月）`,
      value: 'custom_months'
    })
  }
  return opts
})

const canSubmit = computed(() => {
  if (!(enabled.value && plan.value?.renew && expiresAt.value && previewUrl.value && !submitting.value)) {
    return false
  }
  if (period.value === 'custom_months') {
    const m = Number(customMonths.value)
    return Boolean(monthlyPeriod.value && Number.isInteger(m) && m >= 1 && m <= 36)
  }
  return true
})

const recordStatusMeta = (status?: string) => {
  if (status === 'pending_review') return { label: '待人工确认', type: 'warning' as const }
  if (status === 'rejected') return { label: '已拒绝', type: 'error' as const }
  return { label: '已续费', type: 'success' as const }
}

async function checkDiscount() {
  const code = discountCode.value.trim()
  discountError.value = ''
  discountPreview.value = null
  if (!code) return
  if (period.value === 'auto') {
    discountError.value = '使用折扣码时请先选择具体的续期周期或「自定义月数」'
    return
  }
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

const channelLabel = (c?: string) =>
  c === 'wechat' ? '微信支付' : c === 'alipay' ? '支付宝' : c === 'bank' ? '银行转账' : '其他渠道'

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api('/api/me/ai-renew')
    enabled.value = data.enabled !== false
    plan.value = data.plan || null
    expiresAt.value = data.expires_at || null
    records.value = Array.isArray(data.records) ? data.records : []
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
  const img = previewUrl.value
  const chosen = period.value
  const monthsVal = chosen === 'custom_months' ? Math.max(1, Math.min(36, Math.round(Number(customMonths.value) || 1))) : undefined
  const activeCode = discountCode.value.trim().toUpperCase()
  const labelBase = chosen === 'custom_months'
    ? `自定义 ${monthsVal} 个月 · 预计 ${energy(customExpectedCents.value)}`
    : (periodOptions.value.find((o) => o.value === chosen)?.label || '自动匹配')
  const label = activeCode ? `${labelBase} · 折扣码 ${activeCode}` : labelBase

  messages.value.push({
    id: msgSeq++,
    role: 'user',
    text: `提交付款截图（${label}）`,
    image: img
  })

  const pendingId = msgSeq++
  messages.value.push({
    id: pendingId,
    role: 'ai',
    status: 'loading',
    text: '正在识别截图中的北京时间与付款金额，请稍候…'
  })

  submitting.value = true
  error.value = ''
  try {
    const payload: Record<string, any> = { image: img, period: chosen }
    if (monthsVal !== undefined) payload.months = monthsVal
    if (activeCode) payload.discount_code = activeCode
    const res = await api('/api/me/ai-renew', {
      method: 'POST',
      body: JSON.stringify(payload)
    })
    const rec = res.recognition || {}
    const idx = messages.value.findIndex((m) => m.id === pendingId)
    if (res.status === 'pending_review') {
      if (idx !== -1) {
        messages.value[idx] = {
          id: pendingId,
          role: 'ai',
          status: 'pending',
          text: res.message || '金额与所选周期预计金额不一致，已提交管理员人工确认。',
          meta: {
            '北京时间': rec.payment_time_beijing || '—',
            '实付金额': energy(rec.amount_cents),
            ...(rec.expected_amount_cents ? { '预计金额': energy(rec.expected_amount_cents) } : {}),
            ...(rec.discount_code ? { '折扣码': `${rec.discount_code}${rec.discount_amount_cents ? `（已减 ${energy(rec.discount_amount_cents)}）` : ''}` } : {}),
            '申请周期': rec.period_label || label,
            '支付渠道': channelLabel(rec.channel),
            ...(rec.transaction_id ? { '交易单号': rec.transaction_id } : {}),
            '当前状态': '待管理员人工确认'
          }
        }
      }
      previewUrl.value = ''
      clearDiscount()
      message.warning('金额与预计不一致，已提交管理员人工确认')
      await load()
    } else {
      if (idx !== -1) {
        messages.value[idx] = {
          id: pendingId,
          role: 'ai',
          status: 'success',
          text: `核验通过，已为你自动续期（${rec.period_label || ''}）！`,
          meta: {
            '北京时间': rec.payment_time_beijing || '—',
            '付款金额': energy(rec.amount_cents),
            ...(rec.discount_code ? { '折扣码': `${rec.discount_code}${rec.discount_amount_cents ? `（已减 ${energy(rec.discount_amount_cents)}）` : ''}` } : {}),
            '支付渠道': channelLabel(rec.channel),
            ...(rec.transaction_id ? { '交易单号': rec.transaction_id } : {}),
            '订单号': res.order?.id || '—',
            '最新到期': res.expires_at ? stamp(res.expires_at) : '—'
          }
        }
      }
      previewUrl.value = ''
      clearDiscount()
      message.success('AI 核验通过，续期已生效')
      await load()
      emit('changed')
    }
  } catch (e) {
    const msg = (e as Error).message || '核验失败'
    const idx = messages.value.findIndex((m) => m.id === pendingId)
    if (idx !== -1) {
      messages.value[idx] = {
        id: pendingId,
        role: 'ai',
        status: 'error',
        text: msg
      }
    }
    error.value = msg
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
      <span class="eyebrow">AI SELF-RENEWAL</span>
      <h1>AI 自助续费</h1>
      <p>上传 30 分钟内（北京时间）的付款截图，自动核验时间与金额并完成续费。</p>
    </div>
    <n-tag round :bordered="false" type="success">
      <template #icon><n-icon :component="Receipt" /></template>
      仅限续费权限
    </n-tag>
  </div>

  <n-alert v-if="!loading && !enabled" type="warning" class="space-bottom">
    管理员暂未启用 AI 识图服务，请前往“套餐续期”页面提交或联系管理员。
  </n-alert>
  <n-alert v-else-if="!loading && (!plan?.renew || !expiresAt)" type="info" class="space-bottom">
    {{ plan ? '当前套餐暂不支持自助续期，请联系管理员处理。' : '当前尚未分配可续期套餐，请联系管理员开通。' }}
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
        <div class="ai-period-picker">
          <n-select
            v-model:value="period"
            size="small"
            :options="periodOptions"
            :disabled="submitting || !plan?.renew"
          />
          <div v-if="period === 'custom_months' && monthlyPeriod" class="ai-custom-months">
            <n-input-number
              v-model:value="customMonths"
              size="small"
              :min="1"
              :max="36"
              :precision="0"
              :disabled="submitting || !plan?.renew"
              style="width:110px"
            >
              <template #suffix>个月</template>
            </n-input-number>
            <span class="small muted">预计 {{ energy(customExpectedCents) }}</span>
          </div>
          <div class="ai-discount-row">
            <n-input
              v-model:value="discountCode"
              size="small"
              clearable
              placeholder="一次性折扣码（选填）"
              :disabled="submitting || !plan?.renew"
              style="width:165px"
              @keyup.enter="checkDiscount"
              @clear="clearDiscount"
            />
            <n-button size="small" secondary :loading="discountChecking" :disabled="submitting || !plan?.renew || !discountCode.trim()" @click="checkDiscount">验证</n-button>
          </div>
          <span v-if="discountPreview" class="small ai-discount-ok">
            已享 {{ discountPreview.label }}（减 {{ energy(discountPreview.discount_cents) }}），折后预计 <strong>{{ energy(discountPreview.final_cents) }}</strong>
          </span>
          <span v-else-if="discountError" class="small ai-discount-err">{{ discountError }}</span>
        </div>
      </div>

      <div class="ai-messages">
        <div
          v-for="item in messages"
          :key="item.id"
          class="ai-msg"
          :class="[`ai-msg--${item.role}`, item.status ? `ai-msg--${item.status}` : '']"
        >
          <div class="ai-bubble">
            <div class="ai-bubble-head">
              <n-icon v-if="item.role === 'ai'" :component="item.status === 'success' ? Check : Receipt" size="15" />
              <span>{{ item.role === 'ai' ? 'AI 续费助手' : '我' }}</span>
            </div>
            <p class="ai-bubble-text">{{ item.text }}</p>
            <img v-if="item.image" :src="item.image" alt="付款截图预览" class="ai-thumb" />
            <dl v-if="item.meta" class="ai-meta-grid">
              <template v-for="(val, key) in item.meta" :key="key">
                <dt>{{ key }}</dt>
                <dd>{{ val }}</dd>
              </template>
            </dl>
          </div>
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
          <img :src="previewUrl" alt="待发送付款截图" class="ai-preview-img" />
          <div class="ai-preview-actions">
            <n-button size="small" secondary :disabled="submitting" @click.stop="fileInput?.click()">
              <template #icon><n-icon :component="Photo" /></template>
              更换截图
            </n-button>
            <n-button type="primary" :loading="submitting" :disabled="!canSubmit" @click.stop="submit">
              <template #icon><n-icon :component="Send" /></template>
              发送截图并续费
            </n-button>
          </div>
        </template>
        <template v-else>
          <n-icon :component="Upload" size="26" class="ai-upload-icon" />
          <strong>点击选择、拖拽或 Ctrl+V 粘贴付款截图</strong>
          <span class="small muted">支持微信 / 支付宝付款成功截图 · 需包含 30 分钟内北京时间与金额</span>
        </template>
      </div>
    </article>

    <article class="surface ai-history-card">
      <div class="section-heading">
        <div>
          <h2>AI 续费记录</h2>
          <p class="muted">仅展示最近 20 条自助核验记录</p>
        </div>
        <n-button size="small" :loading="loading" @click="load">刷新</n-button>
      </div>
      <div v-if="!records.length" class="small muted" style="padding:18px 0">暂无 AI 自助续费记录</div>
      <div v-else class="ai-record-list">
        <div v-for="rec in records" :key="rec.id" class="ai-record-item">
          <div>
            <strong>{{ energy(rec.amount_cents) }} · {{ channelLabel(rec.channel) }}</strong>
            <small v-if="rec.period_label" class="muted">周期：{{ rec.period_label }}<template v-if="rec.discount_code"> · 折扣码 {{ rec.discount_code }}</template><template v-if="rec.expected_amount_cents && rec.expected_amount_cents !== rec.amount_cents">（预计 {{ energy(rec.expected_amount_cents) }}）</template></small>
            <small class="muted"><n-icon :component="Clock" size="12" /> 北京时间 {{ rec.payment_time_beijing }}</small>
            <small v-if="rec.trade_no" class="muted">订单号：{{ rec.trade_no }}</small>
            <small v-else-if="rec.mismatch_reason" class="muted">{{ rec.mismatch_reason }}</small>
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
.ai-period-picker{min-width:230px;display:flex;flex-direction:column;gap:6px}
.ai-custom-months,.ai-discount-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.ai-discount-ok{color:#059669}
.ai-discount-err{color:#dd5b67}
.ai-messages{display:flex;flex-direction:column;gap:12px;max-height:420px;overflow-y:auto;padding:4px 2px}
.ai-msg{display:flex}
.ai-msg--user{justify-content:flex-end}
.ai-bubble{max-width:86%;padding:12px 15px;border-radius:14px;background:var(--canvas);border:1px solid var(--line);font-size:13px;line-height:1.65}
.ai-msg--user .ai-bubble{background:var(--soft);border-color:color-mix(in srgb,var(--green) 35%,var(--line))}
.ai-msg--success .ai-bubble{border-color:#279b75}
.ai-msg--pending .ai-bubble{border-color:#d99026}
.ai-msg--error .ai-bubble{border-color:#dd5b67}
.ai-bubble-head{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;color:var(--green);margin-bottom:4px}
.ai-msg--pending .ai-bubble-head{color:#c97b12}
.ai-msg--error .ai-bubble-head{color:#dd5b67}
.ai-bubble-text{margin:0;color:var(--text);overflow-wrap:anywhere}
.ai-thumb{display:block;max-width:220px;max-height:180px;border-radius:8px;margin-top:8px;border:1px solid var(--line)}
.ai-meta-grid{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:10px 0 0;padding-top:8px;border-top:1px solid var(--line);font-size:12px}
.ai-meta-grid dt{color:var(--muted)}
.ai-meta-grid dd{margin:0;color:var(--text);font-weight:600;overflow-wrap:anywhere}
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
@media(max-width:900px){.ai-layout{grid-template-columns:1fr}}
</style>
