<script setup lang="ts">
import {computed,onMounted,onUnmounted,ref} from 'vue'
import {NAlert,NButton,NEmpty,NIcon,NModal,NTag} from 'naive-ui'
import {Server} from '@vicons/tabler'
import {api,stamp} from '../api'
import {nodeAvailability} from '../serverCards'
import {probeEntryDetail,probeLandingSummary} from '../featureState'
const rows=ref<any[]>([]),busy=ref(false),error=ref(''),now=ref(Date.now()),checkingId=ref<number|null>(null),modalVisible=ref(false),selectedNode=ref<any>(null),checkResult=ref<any>(null),checkError=ref('')
let timer:ReturnType<typeof setTimeout>|undefined,pollTimer:ReturnType<typeof setTimeout>|undefined,active=true,checkGen=0
const exitErrors:Record<string,string>={probe_busy:'节点正在执行其他检测，请稍后重试'}
function countryLabel(code?:string|null){if(!code)return '';try{return `${new Intl.DisplayNames(['zh-CN'],{type:'region'}).of(code)} (${code})`}catch{return code}}
function exitStatusText(item:any){if(!item)return '待检测';if(item.state==='pending'||item.state==='running')return '检测中';if(item.state==='blocked'||item.mode==='block')return '已拦截';if(item.state==='succeeded')return '正常';return exitErrors[item.error_code]||errors[item.error_code]||item.error_code||'检测失败'}
function exitTagType(item:any):'success'|'error'|'warning'|'default'{if(!item||item.state==='pending'||item.state==='running')return 'warning';if(item.state==='succeeded')return 'success';return 'error'}
function stopPoll(){clearTimeout(pollTimer);pollTimer=undefined}
async function pollCheck(nodeId:number,checkId:string,gen:number){
 if(!active||gen!==checkGen||!modalVisible.value)return
 try{
  const res=await api(`/api/me/nodes/${nodeId}/ai-exit-check/${checkId}`)
  if(!active||gen!==checkGen)return
  checkResult.value=res
  if(res.state==='running')pollTimer=setTimeout(()=>pollCheck(nodeId,checkId,gen),1500)
 }catch(e){if(active&&gen===checkGen)checkError.value=(e as Error).message}
}
async function checkNode(node:any,refresh=false){
 stopPoll();const gen=++checkGen
 checkingId.value=node.id;checkError.value='';selectedNode.value=node;checkResult.value=null;modalVisible.value=true
 try{
  const res=await api(`/api/me/nodes/${node.id}/ai-exit-check${refresh?'?refresh=1':''}`,{method:'POST'})
  if(!active||gen!==checkGen)return
  checkResult.value=res
  if(res.state==='running')pollTimer=setTimeout(()=>pollCheck(node.id,res.id,gen),1500)
 }catch(e){if(active&&gen===checkGen)checkError.value=(e as Error).message}
 finally{if(active&&gen===checkGen)checkingId.value=null}
}
const summary=computed(()=>rows.value.reduce((s,n)=>{s[nodeAvailability(n,now.value).group]++;return s},{online:0,abnormal:0,pending:0}))
const errors:Record<string,string>={timeout:'真实代理请求超时',transport_failed:'连接失败，无法确定入口/目标',proxy_failed:'代理链路连接失败',target_failed:'测试目标访问失败',configuration_unavailable:'节点配置暂不可用',no_eligible_users:'暂无满足套餐、额度及有效期条件的账号，未执行代理自测',account_unavailable:'自测账号已不可用，将在下一轮重新选择',machine_unavailable:'服务器未连接',upgrade_required:'请升级原生节点服务',connector_only:'此连接器请查看下方实际运行状态',expired:'自测任务已过期，服务器下次轮询将自动重试'}
const probeSources:Record<string,string>={public_roundtrip:'公开入口完整路径检测',cdn_roundtrip:'CDN入口完整路径检测',local_listener_roundtrip:'本地监听自测，未验证公网回程'}
const connectorLabels:Record<string,string>={ready:'连接器就绪',starting:'正在连接',unhealthy:'检查失败',stopped:'已停止',queue_blocked:'上报队列阻塞'}
async function load(){busy.value=true;try{const data=await api('/api/me/nodes');if(active){rows.value=data;now.value=Date.now();error.value=''}}catch(e){if(active){now.value=Date.now();error.value=(e as Error).message}}finally{busy.value=false;if(active)timer=setTimeout(load,15000)}}
onMounted(load);onUnmounted(()=>{active=false;clearTimeout(timer);stopPoll()})
</script>
<template>
 <div class="page-heading"><div><span class="eyebrow">NODE STATUS</span><h1>节点在线情况</h1></div><span class="small muted">自动更新 · 每 15 秒刷新</span></div>
 <n-alert v-if="error" type="error" class="space-bottom">{{error}}</n-alert>
 <article class="surface status-surface" :aria-busy="busy">
  <div class="status-summary"><strong>全部节点 <span class="muted">{{rows.length}}</span></strong><div class="status-counts"><span><i class="status-dot good"></i>正常 <b>{{summary.online}}</b></span><span><i class="status-dot bad"></i>异常 <b>{{summary.abnormal}}</b></span><span><i class="status-dot waiting"></i>待检测 <b>{{summary.pending}}</b></span></div></div>
  <n-empty v-if="!busy&&!rows.length&&!error" description="暂无可用节点" style="padding:32px 0"/>
  <div v-if="rows.length" class="status-columns"><span>节点</span><span>状态</span><span>服务器</span><span>最近检测</span><span>操作</span></div>
  <div v-for="node in rows" :key="node.id" class="status-row">
   <div class="node-name"><span class="node-symbol"><n-icon :component="Server" size="19"/></span><div><strong>{{node.name}}</strong><small class="muted">{{(node.type||node.protocol||'节点').toUpperCase()}} · #{{node.id}}</small></div></div>
    <div><span class="status-dot node-status-dot" :class="nodeAvailability(node,now).group==='online'?'good':nodeAvailability(node,now).group==='abnormal'?'bad':'waiting'" role="img" :aria-label="nodeAvailability(node,now).text" :title="nodeAvailability(node,now).text"/></div>
   <div class="host-state"><i class="status-dot" :class="node.machine_online?'good':'waiting'"></i>{{node.machine_online?'在线':'未连接'}}</div>
    <div class="probe-time"><span>{{node.latest_probe?stamp(node.latest_probe.finished_at||node.latest_probe.created_at):'等待自动检测'}}</span><small v-if="node.latest_probe?.error_code" class="muted">{{errors[node.latest_probe.error_code]||node.latest_probe.error_code}}</small><small v-if="node.latest_probe?.stages?.entry?.source" class="muted">{{node.latest_probe.stages.version===2?probeEntryDetail(node.latest_probe):probeSources[node.latest_probe.stages.entry.source]}}</small><small v-if="node.latest_probe?.stages?.version!==2 && node.latest_probe?.stages?.entry?.state && node.latest_probe.stages.entry.state!=='succeeded'" class="muted">节点完整链路未验证</small><small v-if="node.latest_probe?.stage_error==='upgrade_required'" class="muted">请升级节点以支持分阶段检测</small><small v-if="probeLandingSummary(node.latest_probe)" class="muted">{{probeLandingSummary(node.latest_probe)}}</small><small v-if="node.connector_status" class="muted">{{node.connector_status.kind}} · {{connectorLabels[node.connector_status.state]||'状态未知'}}</small></div>
   <div class="node-action"><n-button size="small" secondary :loading="checkingId===node.id" @click="checkNode(node)">Ai检测</n-button></div>
  </div>
 </article>
 <n-modal v-model:show="modalVisible" preset="card" :title="selectedNode?`${selectedNode.name} · Ai检测`:'Ai检测'" style="max-width:480px;width:92vw" @after-leave="stopPoll">
  <n-alert v-if="checkError" type="error" class="space-bottom">{{checkError}}</n-alert>
  <div v-if="selectedNode" class="ai-modal-body">
   <div class="ai-modal-meta"><span>状态：<b>{{nodeAvailability(selectedNode,now).text}}</b></span><span>服务器：<b>{{selectedNode.machine_online?'在线':'未连接'}}</b></span><span v-if="selectedNode.latest_probe?.ping_ms">延迟：<b>{{selectedNode.latest_probe.ping_ms}} ms</b></span></div>
   <div class="ai-exit-card">
    <div><strong>GPT（ChatGPT / OpenAI）</strong><small class="muted">出口方式：{{checkResult?.gpt?.label||(checkingId===selectedNode.id?'正在读取…':'—')}}</small><div class="ai-exit-ip">{{checkResult?.gpt?.exit_ip?`${checkResult.gpt.exit_ip}${checkResult.gpt.country?' · '+countryLabel(checkResult.gpt.country):''}`:(checkResult?.gpt?.state==='running'||checkResult?.gpt?.state==='pending'?'正在探测出口 IP…':(checkResult?.gpt?.state==='blocked'?'已拦截':(checkResult?.gpt?'未获取到出口 IP':'等待检测')))}}</div></div>
    <n-tag size="small" :type="exitTagType(checkResult?.gpt)">{{exitStatusText(checkResult?.gpt)}}</n-tag>
   </div>
   <div class="ai-exit-card">
    <div><strong>Claude（克劳德 / Anthropic）</strong><small class="muted">出口方式：{{checkResult?.claude?.label||(checkingId===selectedNode.id?'正在读取…':'—')}}</small><div class="ai-exit-ip">{{checkResult?.claude?.exit_ip?`${checkResult.claude.exit_ip}${checkResult.claude.country?' · '+countryLabel(checkResult.claude.country):''}`:(checkResult?.claude?.state==='running'||checkResult?.claude?.state==='pending'?'正在探测出口 IP…':(checkResult?.claude?.state==='blocked'?'已拦截':(checkResult?.claude?'未获取到出口 IP':'等待检测')))}}</div></div>
    <n-tag size="small" :type="exitTagType(checkResult?.claude)">{{exitStatusText(checkResult?.claude)}}</n-tag>
   </div>
   <small v-if="checkResult?.checked_at" class="muted">检测时间：{{stamp(checkResult.checked_at)}}</small>
  </div>
  <template #footer><div class="ai-modal-footer"><n-button secondary :loading="checkingId===selectedNode?.id||checkResult?.state==='running'" @click="selectedNode&&checkNode(selectedNode,true)">重新检测</n-button><n-button type="primary" @click="modalVisible=false">关闭</n-button></div></template>
 </n-modal>
</template>
<style scoped>
.status-surface{padding:0 24px;overflow:hidden}.status-summary{display:flex;align-items:center;justify-content:space-between;gap:20px;padding:20px 0}.status-summary strong{font-size:15px}.status-summary strong span{margin-left:8px;font-weight:500}.status-counts{display:flex;gap:22px;font-size:13px}.status-counts>span{display:flex;align-items:center;gap:7px}.status-counts b{font-weight:600}.status-dot{flex:none;width:7px;height:7px;box-shadow:none;margin:0}.good{background:#279b75}.bad{background:#dd5b67}.waiting{background:#a2acb5}.status-columns,.status-row{display:grid;grid-template-columns:minmax(140px,1.3fr) minmax(70px,.45fr) minmax(85px,.65fr) minmax(175px,1fr) 82px;gap:18px;align-items:center}.status-columns{padding:11px 0;border-top:1px solid var(--line);font-size:12px;color:var(--muted)}.status-row{padding:17px 0;border-top:1px solid var(--line)}.node-name{display:flex;gap:12px;align-items:center;min-width:0}.node-name strong{font-size:14px;overflow-wrap:anywhere}.node-name small,.probe-time small{display:block;font-size:12px;line-height:1.7}.node-symbol{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:10px;background:rgba(39,155,117,.08);color:var(--green);flex:none}.host-state{display:flex;gap:7px;align-items:center;font-size:13px}.ai-exits{display:flex;flex-direction:column;gap:4px;min-width:0;font-size:12px}.ai-exit-item{display:flex;align-items:center;gap:6px;min-width:0}.ai-exit-item small{flex:none}.ai-exit-item span:last-child{overflow-wrap:anywhere}.node-action{display:flex;justify-content:flex-end}.ai-modal-body{display:flex;flex-direction:column;gap:12px}.ai-modal-meta{display:flex;flex-wrap:wrap;gap:14px;font-size:13px}.ai-exit-card{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px;border:1px solid var(--line);border-radius:10px;background:var(--canvas)}.ai-exit-card strong{display:block;font-size:13px;margin-bottom:2px}.ai-exit-card small{display:block;font-size:12px}.ai-exit-ip{margin-top:4px;font:600 13px/1.5 Consolas,monospace;color:var(--text);overflow-wrap:anywhere}.ai-modal-footer{display:flex;justify-content:flex-end;gap:10px}.probe-time{font-size:12px;overflow-wrap:anywhere}@media(max-width:760px){.status-surface{padding:0 16px}.status-summary{align-items:flex-start;gap:12px;flex-direction:column}.status-counts{gap:18px}.status-columns{display:none}.status-row{grid-template-columns:minmax(0,1fr) auto;gap:10px 14px}.probe-time{text-align:right}.page-heading{align-items:stretch;flex-direction:column;gap:8px}}
.status-row .node-status-dot{width:9px;height:9px;vertical-align:middle}
</style>
