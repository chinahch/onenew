<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'
import {NAlert,NButton,NIcon,NModal,NProgress,NSkeleton,NTag} from 'naive-ui'
import {ArrowRight,Bell,ChartBar,ChevronRight,Link,Receipt,Server,Users,Wallet,Calendar,Package} from '@vicons/tabler'
import {api,bytes} from '../api'
import {energyName} from '../energy'
import {cycleStamp} from '../featureState'
import {nodeAvailability} from '../serverCards'
const props=defineProps<{me:any;zone:string}>(),emit=defineEmits<{navigate:[string]}>()
const plan=ref<any>(null),notices=ref<any[]>([]),nodes=ref<any[]>([]),loading=ref(true),error=ref('')
const noticeOpen=ref(false),progressReady=ref(false)
const remaining=computed(()=>Math.max(Number(props.me.quota_bytes)-Number(props.me.used_bytes),0))
const percentage=computed(()=>props.me.quota_bytes?Math.max(0,Math.min(Number(props.me.used_bytes)/Number(props.me.quota_bytes)*100,100)):0)
const displayPercentage=computed(()=>progressReady.value?percentage.value:0)
const expired=computed(()=>props.me.expires_at&&Date.parse(props.me.expires_at)<=Date.now())
const expiringSoon=computed(()=>{if(!props.me.expires_at||expired.value)return false;const left=Date.parse(props.me.expires_at)-Date.now();return left>0&&left<=3*86400*1000})
const lowTraffic=computed(()=>Number(props.me.quota_bytes)>0&&!expired.value&&(remaining.value/Number(props.me.quota_bytes))<=0.15)
const progressStatus=computed<'default'|'warning'|'error'>(()=>expired.value||percentage.value>=95?'error':percentage.value>=80?'warning':'default')
const nodeSummary=computed(()=>{if(!nodes.value.length)return null;const now=Date.now();let online=0,abnormal=0;for(const n of nodes.value){const g=nodeAvailability(n,now).group;if(g==='online')online++;else if(g==='abnormal')abnormal++}return{total:nodes.value.length,online,abnormal}})
const shortcuts=[{key:'subscription',title:'我的订阅',text:'获取客户端订阅链接',icon:Link},{key:'connectivity',title:'节点在线情况',text:'查看节点运行状态',icon:Server},{key:'usage',title:'流量明细',text:'查看流量使用记录',icon:ChartBar},{key:'invite',title:'邀请好友',text:'分享专属邀请链接',icon:Users}]
const noticeText=(notice:any)=>String(notice?.content||'').replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim()
const noticeBody=(notice:any)=>String(notice?.content||'').replace(/<\s*br\s*\/?>/gi,'\n').replace(/<\/(p|div|li|h[1-6])>/gi,'\n').replace(/<[^>]*>/g,'').replace(/\n{3,}/g,'\n\n').trim()
const noticeDate=(notice:any)=>{const ts=notice?.updated_at||notice?.created_at;if(!ts)return '';const d=typeof ts==='number'?new Date(ts*1000):new Date(ts);return Number.isNaN(d.getTime())?'':d.toLocaleString('zh-CN',{hour12:false})}
onMounted(async()=>{requestAnimationFrame(()=>{progressReady.value=true});const [planResult,noticeResult,nodeResult]=await Promise.allSettled([api('/api/me/renewal-plan'),api('/api/v1/user/notice/fetch?current=1'),api('/api/me/nodes')]);if(planResult.status==='fulfilled')plan.value=planResult.value.plan;else error.value=(planResult.reason as Error).message;if(noticeResult.status==='fulfilled')notices.value=Array.isArray(noticeResult.value)?noticeResult.value:[];if(nodeResult.status==='fulfilled')nodes.value=Array.isArray(nodeResult.value)?nodeResult.value:[];loading.value=false})
</script>
<template>
 <section class="surface user-welcome"><div><span class="eyebrow">YOUR SPACE</span><h1>欢迎回来</h1><p class="muted">{{me.email}}</p></div><div class="welcome-badges"><button v-if="nodeSummary" type="button" class="node-pill" :class="{warn:nodeSummary.abnormal>0}" @click="emit('navigate','connectivity')" title="点击查看节点在线情况"><i class="pill-dot"></i><span>节点在线 {{nodeSummary.online}}/{{nodeSummary.total}}</span><n-icon :component="ChevronRight" size="14"/></button><n-tag round :bordered="false" :type="me.banned||expired?'warning':remaining>0?'success':'default'">{{me.banned?'服务已停用':expired?'套餐已到期':remaining>0?'服务使用中':'暂无可用流量'}}</n-tag></div></section>
 <section v-if="notices.length" class="surface announcement-bar announcement-clickable" role="button" tabindex="0" aria-label="公告，点击查看完整内容" @click="noticeOpen=true" @keydown.enter.prevent="noticeOpen=true" @keydown.space.prevent="noticeOpen=true"><span class="announcement-label"><n-icon :component="Bell" size="18"/><strong>公告</strong></span><div class="announcement-viewport"><div class="announcement-track" :class="{'announcement-track--static':notices.length===1}"><span v-for="(notice,index) in notices" :key="notice.id||index" class="announcement-item"><b>{{notice.title}}</b><span v-if="noticeText(notice)">：{{noticeText(notice)}}</span></span><span v-for="(notice,index) in notices" :key="'repeat-'+(notice.id||index)" class="announcement-item" aria-hidden="true"><b>{{notice.title}}</b><span v-if="noticeText(notice)">：{{noticeText(notice)}}</span></span></div></div><span class="announcement-more">详情<n-icon :component="ChevronRight" size="14"/></span></section>
 <n-alert v-if="!me.banned&&(expired||expiringSoon||lowTraffic)" type="warning" class="space-bottom renewal-alert"><div class="renewal-alert-row"><span>{{expired?'您的套餐已到期，续期后即可恢复服务。':expiringSoon?'您的套餐即将到期，建议提前续期以免影响使用。':'当前剩余流量不足 15%，建议及时续期或关注用量。'}}</span><n-button size="small" type="primary" @click="emit('navigate','ai-renew')">立即续期</n-button></div></n-alert>
 <n-alert v-if="error" type="error" class="space-bottom">{{error}}</n-alert>
 <section class="user-stat-grid">
  <article class="surface user-metric"><span class="metric-symbol"><n-icon :component="Wallet" size="23"/></span><span class="muted">剩余流量</span><strong>{{bytes(remaining)}}</strong><small class="muted">本周期额度 {{bytes(me.quota_bytes)}}</small></article>
  <article class="surface user-metric"><span class="metric-symbol"><n-icon :component="Calendar" size="23"/></span><span class="muted">有效期</span><strong class="metric-date">{{me.expires_at?new Date(me.expires_at).toLocaleDateString('zh-CN'):'长期有效'}}</strong><small class="muted">{{expired?'续期后即可恢复服务':me.expires_at?'按账号有效期使用':'未设置到期时间'}}</small></article>
  <article class="surface user-metric"><span class="metric-symbol"><n-icon :component="Package" size="23"/></span><span class="muted">当前套餐</span><n-skeleton v-if="loading" text :repeat="2" style="width:72%;margin-top:4px"/><template v-else><strong class="metric-plan">{{energyName(plan?.name)||'尚未分配'}}</strong><small class="muted">{{plan?bytes(plan.quota_bytes)+(plan.period_label?' / '+plan.period_label:''):'请联系管理员开通'}}</small></template></article>
 </section>
 <section class="surface service-overview"><div class="section-heading"><div><h2>我的服务</h2><p class="muted">流量与订阅，一目了然</p></div><n-button secondary size="small" @click="emit('navigate','ai-renew')"><template #icon><n-icon :component="Receipt"/></template>AI 续费</n-button></div><div class="traffic-labels"><span>本周期已用 <strong>{{bytes(me.used_bytes)}}</strong></span><span class="muted">{{percentage.toFixed(1)}}%</span></div><n-progress class="traffic-progress" type="line" :status="progressStatus" :percentage="displayPercentage" :show-indicator="false" :height="9" border-radius="8"/><div class="service-bottom"><span class="small muted">{{me.next_reset_at?'下次流量重置：'+cycleStamp(me.next_reset_at,zone):(me.quota_bytes?'无计划重置':'尚未开通')}}</span><n-button type="primary" @click="emit('navigate','subscription')">查看我的订阅 <template #icon><n-icon :component="ArrowRight"/></template></n-button></div></section>
 <section class="user-shortcuts"><button v-for="item in shortcuts" :key="item.key" class="surface user-shortcut" @click="emit('navigate',item.key)"><span class="metric-symbol"><n-icon :component="item.icon" size="24"/></span><span><strong>{{item.title}}</strong><small class="muted">{{item.text}}</small></span><n-icon class="shortcut-arrow" :component="ArrowRight" size="18"/></button></section>
 <n-modal v-model:show="noticeOpen" preset="card" class="resource-modal" title="系统公告">
  <div class="notice-modal-list">
   <article v-for="(notice,index) in notices" :key="notice.id||index" class="notice-modal-item">
    <div class="notice-modal-head"><h3>{{notice.title}}</h3><span v-if="noticeDate(notice)" class="small muted">{{noticeDate(notice)}}</span></div>
    <p v-if="noticeBody(notice)" class="notice-modal-body">{{noticeBody(notice)}}</p>
    <p v-else class="small muted">暂无详细内容</p>
   </article>
  </div>
 </n-modal>
</template>
<style scoped>.user-welcome{display:flex;align-items:center;justify-content:space-between;gap:18px;margin-bottom:22px;padding:24px 28px}.user-welcome h1{font-size:25px;margin:7px 0}.user-welcome p{margin:0;font-size:13px;overflow-wrap:anywhere}.user-stat-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px;margin-bottom:22px}.user-metric{position:relative;display:flex;align-items:flex-start;flex-direction:column;padding:24px 26px;gap:10px}.metric-symbol{display:flex;align-items:center;justify-content:center;width:48px;height:48px;flex:none;border-radius:14px;color:var(--green);background:var(--soft)}.user-metric>.metric-symbol{position:absolute;right:22px;top:23px}.user-metric>span.muted{font-size:12px}.user-metric>strong{font-size:28px;letter-spacing:-.7px;color:var(--text);padding-right:38px;overflow-wrap:anywhere}.user-metric>small{font-size:12px}.user-metric>.metric-date,.user-metric>.metric-plan{font-size:23px}.service-overview{padding:27px 28px;margin-bottom:22px}.service-overview .section-heading{margin-bottom:24px}.section-heading p{font-size:12px;margin:7px 0 0}.traffic-labels,.service-bottom{display:flex;align-items:center;justify-content:space-between;gap:16px}.traffic-labels{font-size:13px;margin-bottom:12px}.traffic-labels strong{margin-left:7px}.service-bottom{margin-top:23px}.user-shortcuts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.user-shortcut{text-align:left;display:flex;align-items:center;gap:16px;padding:21px 24px;transition:border-color .2s,transform .2s}.user-shortcut:hover{border-color:#90a7ed;transform:translateY(-2px)}.user-shortcut strong,.user-shortcut small{display:block}.user-shortcut strong{color:var(--text);font-size:15px}.user-shortcut small{font-size:12px;margin-top:6px}.shortcut-arrow{margin-left:auto;color:#94a5d7}@media(max-width:800px){.user-stat-grid{gap:12px}.user-metric{padding:20px}.user-metric>.metric-symbol{width:35px;height:35px;right:15px;top:17px}.user-metric>strong{font-size:23px}.user-metric>.metric-date,.user-metric>.metric-plan{font-size:20px}.user-shortcuts{gap:12px}.user-shortcut{padding:18px}.user-welcome,.service-overview{padding:22px}}@media(max-width:560px){.user-stat-grid{grid-template-columns:1fr}.user-metric{gap:6px}.user-metric>.metric-symbol{top:23px;right:22px;width:42px;height:42px}.user-shortcuts{grid-template-columns:1fr}.user-welcome{align-items:flex-start}.service-bottom{align-items:flex-start;flex-direction:column}.section-heading{align-items:flex-start;flex-direction:column}.user-welcome .eyebrow{font-size:9px}}
</style>
<style scoped>
.user-welcome{margin-bottom:16px}
.announcement-bar{display:flex;align-items:center;gap:16px;min-width:0;margin-bottom:22px;padding:12px 18px}
.announcement-label{display:flex;align-items:center;gap:8px;flex:none;color:var(--green);font-size:13px}
.announcement-viewport{min-width:0;overflow:hidden;white-space:nowrap}
.announcement-track{display:inline-flex;align-items:center;min-width:max-content;animation:announcement-scroll 32s linear infinite}
.announcement-track--static{animation:none}
.announcement-track--static .announcement-item[aria-hidden="true"]{display:none}
.announcement-bar:hover .announcement-track{animation-play-state:paused}
.announcement-clickable{cursor:pointer;transition:border-color .2s,transform .2s}.announcement-clickable:hover{border-color:var(--green)}.announcement-clickable:focus-visible{outline:2px solid var(--green);outline-offset:2px}
.announcement-viewport{flex:1}
.announcement-more{display:inline-flex;align-items:center;gap:2px;flex:none;font-size:12px;color:var(--green);font-weight:600}
.welcome-badges{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.node-pill{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:999px;border:1px solid var(--line);background:var(--canvas);color:var(--text);font-size:12px;font-weight:600;transition:border-color .2s,background .2s}
.node-pill:hover{border-color:var(--green);background:var(--soft)}
.node-pill .pill-dot{width:7px;height:7px;border-radius:50%;background:#279b75;box-shadow:0 0 0 3px #279b7528}
.node-pill.warn .pill-dot{background:#e59524;box-shadow:0 0 0 3px #e5952428}
.renewal-alert-row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.user-metric{transition:border-color .2s,transform .2s}.user-metric:hover{border-color:color-mix(in srgb,var(--green) 42%,var(--line));transform:translateY(-1px)}
.user-shortcut:active{transform:scale(.99)}
.traffic-progress :deep(.n-progress-graph-line-fill){transition:width .7s cubic-bezier(.22,1,.36,1)}
.notice-modal-list{display:flex;flex-direction:column;gap:18px;max-height:65vh;overflow-y:auto;padding-right:4px}
.notice-modal-item{padding-bottom:16px;border-bottom:1px solid var(--line)}.notice-modal-item:last-child{padding-bottom:0;border-bottom:0}
.notice-modal-head{display:flex;align-items:baseline;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:8px}
.notice-modal-head h3{margin:0;font-size:16px;color:var(--text)}
.notice-modal-body{margin:0;font-size:14px;line-height:1.75;color:var(--text);white-space:pre-line;overflow-wrap:anywhere}
.announcement-item{display:inline-flex;align-items:center;padding-right:64px;color:var(--muted);font-size:13px}
.announcement-item b{color:var(--text);font-weight:700}
@keyframes announcement-scroll{from{transform:translateX(0)}to{transform:translateX(-50%)}}
@media(prefers-reduced-motion:reduce){.announcement-track{animation:none}}
@media(max-width:720px){.user-shortcuts{display:none}}
@media(max-width:560px){.announcement-bar{gap:10px;padding:11px 14px}.announcement-item{font-size:12px;padding-right:42px}}
</style>
