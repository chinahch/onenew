<script setup lang="ts">
import {computed,onMounted,ref} from 'vue'
import {NAlert,NButton,NIcon} from 'naive-ui'
import {Link} from '@vicons/tabler'
import {api,bytes,stamp} from '../api'
import {cycleStamp} from '../featureState'
import CopyField from './CopyField.vue'
defineEmits<{renew:[]}>();defineProps<{me:any;zone?:string}>()
const rawPaths=ref<string[]>([]),loading=ref(false),error=ref('')
const links=computed(()=>{const out:string[]=[];for(const item of rawPaths.value){if(!item)continue;try{const url=new URL(item,location.origin);if(['https:','http:'].includes(url.protocol)&&!out.includes(url.href))out.push(url.href)}catch{}}return out})
async function load(){loading.value=true;error.value='';try{const data=await api<{path?:string;paths?:string[]}>('/api/me/subscription');rawPaths.value=Array.isArray(data.paths)&&data.paths.length?data.paths:(data.path?[data.path]:[])}catch(e){error.value=(e as Error).message}finally{loading.value=false}}
onMounted(load)
</script>
<template><div class="page-heading"><div><span class="eyebrow">SUBSCRIPTION</span><h1>我的订阅</h1><p>原订阅链接会在刷新、重新登录后保持显示。</p></div><div class="button-row"><n-button type="primary" @click="$emit('renew')">续期套餐</n-button><n-button :loading="loading" @click="load">刷新</n-button></div></div><section class="stat-grid three"><article class="stat-card"><span class="stat-label">本周期已用</span><strong>{{bytes(me.used_bytes)}}</strong><small>已应用节点计费倍率</small></article><article class="stat-card"><span class="stat-label">剩余额度</span><strong>{{bytes(Math.max(me.quota_bytes-me.used_bytes,0))}}</strong><small>本周期额度 {{bytes(me.quota_bytes)}}</small></article><article class="stat-card"><span class="stat-label">下次流量重置</span><strong class="date-stat">{{me.next_reset_at?cycleStamp(me.next_reset_at,zone||'UTC'):'无计划重置'}}</strong><small>{{zone||'面板时区'}} · 到期 {{me.expires_at?stamp(me.expires_at):'不限'}}</small></article></section><article class="surface subscription-card"><span class="subscription-icon"><n-icon :component="Link" size="30"/></span><h2>客户端订阅链接</h2><p class="muted">支持面板已配置的协议，请使用支持对应协议及版本的客户端。</p><n-alert type="info" class="space-bottom">订阅链接等同于访问凭据，请勿转发。可用节点由套餐、有效期、剩余流量和管理员配置决定。</n-alert><n-alert v-if="error" type="error" class="space-bottom">{{error}}</n-alert><template v-if="links.length"><CopyField v-for="(item,idx) in links" :key="item" :value="item" :label="links.length>1?`客户端订阅链接 ${idx+1}`:'客户端订阅链接'"/></template><p v-else-if="!loading" class="muted">暂无可用订阅链接，请联系管理员。</p><p class="small muted">如订阅链接泄露需要更换，请联系管理员处理。</p></article></template>
