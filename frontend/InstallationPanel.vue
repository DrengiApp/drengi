<script setup lang="ts">
import {computed,onUnmounted,ref} from 'vue'
import {api,Failure,type InstallationStats,type TelegramConfig} from './model'
import Icon from './Icon.vue'
import InstallationStatsView from './InstallationStats.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'
import TelegramSettings from './TelegramSettings.vue'

const props=defineProps<{title:string;telegram:boolean;back:()=>void}>()
const emit=defineEmits<{close:[]}>()
const stats=ref<InstallationStats>(),config=ref<TelegramConfig>()
const busy=ref(false),error=ref(''),reauth=ref(false)
const seconds=ref(0)
const remaining=computed(()=>Math.floor(seconds.value/60)+':'+String(seconds.value%60).padStart(2,'0'))
let until=0,timer=0
const controller=new AbortController()
function expire(){
  clearTimeout(timer)
  stats.value=config.value=undefined
  busy.value=false
  reauth.value=true
}
function tick(){
  clearTimeout(timer)
  const ms=until-Date.now()
  if(ms<=0)return expire()
  seconds.value=Math.ceil(ms/1000)
  timer=window.setTimeout(tick,ms%1000||1000)
}
async function load(){
  reauth.value=false
  error.value=''
  const start=Date.now()
  try{
    const data=await api(props.telegram?'telegramSettings':'installationStats',{},controller.signal)
    if(controller.signal.aborted)return
    if('bot' in data)config.value=data
    else stats.value=data
    // Measure the server's remaining time from request start. Opening a screen never restarts it.
    until=start+data.remainingMs
    tick()
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')expire()
    else error.value=(e as Error).message
  }
}
function resume(){if(!document.hidden && (stats.value||config.value))tick()}
document.addEventListener('visibilitychange',resume)
onUnmounted(()=>{
  controller.abort()
  clearTimeout(timer)
  document.removeEventListener('visibilitychange',resume)
})
void load()
</script>
<template>
  <Reauthenticate v-if="reauth" app-only @verified="load" @cancel="back">
    Для управления установкой введи пароль и свежий код из приложения.
  </Reauthenticate>
  <Modal v-else class="installation" :title="title" :back="back" :wide="!telegram" :busy="busy" @close="emit('close')">
    <template v-if="error">
      <Notice :error="error"/>
      <button class="soft" @click="load">Повторить</button>
    </template>
    <template v-else-if="stats||config">
      <InstallationStatsView v-if="stats" :stats="stats"/>
      <TelegramSettings v-else-if="config" :config="config" v-model:busy="busy" @expired="expire"/>
      <small class="deadline inline" :class="{soon:seconds<=60}">
        <Icon name="shield" :size="16"/>До повторного подтверждения <span role="timer">{{remaining}}</span>
      </small>
    </template>
    <small v-else>Загрузка…</small>
  </Modal>
</template>

<style scoped>
.installation {scroll-padding-bottom:3rem}
.deadline {position:sticky;bottom:0;background:var(--surface);border-top:1px solid var(--rule);padding:10px 0;margin-bottom:-10px}
.deadline span {margin-left:auto;flex:none}
.soon {color:var(--gold)}
</style>
