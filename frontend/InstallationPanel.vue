<script setup lang="ts">
import {computed,onUnmounted,ref} from 'vue'
import {api,Failure,registration,type AiConfig,type InstallationInvites,type InstallationRights,type InstallationStats,type TelegramConfig} from './model'
import Icon from './Icon.vue'
import AiConnection from './AiConnection.vue'
import InstallationStatsView from './InstallationStats.vue'
import InstallationInvitesView from './InstallationInvites.vue'
import UserRights from './UserRights.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'
import TelegramSettings from './TelegramSettings.vue'

const props=defineProps<{title:string;screen:'installation'|'registration'|'telegram'|'rights'|'invites'|'installationAi';back:()=>void}>()
const emit=defineEmits<{close:[]}>()
const stats=ref<InstallationStats>(),config=ref<TelegramConfig>()
const rights=ref<InstallationRights>(),ai=ref<AiConfig>()
const invites=ref<InstallationInvites>()
const mode=ref<TelegramConfig['registration']>('invite'),saved=ref(false)
async function save(){
  if(busy.value || !config.value)return
  busy.value=true;saved.value=false;error.value=''
  try{
    config.value=await api('registrationSave',{registration:mode.value,version:config.value.version})
    registration.value=config.value.registration
    saved.value=true
  }catch(e){
    if(e instanceof Failure && e.status===403)expire()
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
const busy=ref(false),error=ref(''),reauth=ref(false)
const seconds=ref(0)
const remaining=computed(()=>Math.floor(seconds.value/60)+':'+String(seconds.value%60).padStart(2,'0'))
let until=0,timer=0
const controller=new AbortController()
function expire(){
  clearTimeout(timer)
  stats.value=config.value=rights.value=invites.value=ai.value=undefined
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
    const actions={installation:'installationStats',rights:'installationRights',invites:'installationInvites',
      installationAi:'installationAi',registration:'telegramSettings',telegram:'telegramSettings'} as const
    const data=await api(actions[props.screen],{},controller.signal)
    if(controller.signal.aborted)return
    if('bot' in data){config.value=data;mode.value=data.registration;saved.value=false}
    else if('createBooks' in data)rights.value=data
    else if('invitations' in data)invites.value=data
    else if('model' in data)ai.value=data
    else stats.value=data
    // Measure the server's remaining time from request start. Opening a screen never restarts it.
    until=start+data.remainingMs
    tick()
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')expire()
    else error.value=(e as Error).message
  }
}
function resume(){if(!document.hidden && (stats.value||config.value||rights.value||invites.value||ai.value))tick()}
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
  <Modal v-else class="installation" :title="title" :back="back" :wide="screen==='installation'||screen==='rights'" :busy="busy" @close="emit('close')">
    <template v-if="error && !config">
      <Notice :error="error"/>
      <button class="soft" @click="load">Повторить</button>
    </template>
    <template v-else-if="stats||config||rights||invites||ai">
      <InstallationStatsView v-if="stats" :stats="stats"/>
      <InstallationInvitesView v-else-if="invites" :initial="invites" v-model:busy="busy" @expired="expire"/>
      <AiConnection v-else-if="ai" installation :initial="ai" v-model:busy="busy" @expired="expire"/>
      <UserRights v-else-if="rights" :initial="rights" v-model:busy="busy" @expired="expire" @reload="rights=undefined;load()"/>
      <form v-else-if="config && screen==='registration'" class="stack" method="post" @submit.prevent="save">
        <fieldset class="radio-options" aria-label="Режим регистрации" :disabled="busy">
          <label><input v-model="mode" type="radio" name="registration" value="invite">Только по приглашениям</label>
          <label>
            <input v-model="mode" type="radio" name="registration" value="telegram" :disabled="!config.enabled">
            <span>Свободная через Telegram<small v-if="!config.enabled">Сначала настрой вход в разделе «Telegram-бот».</small></span>
          </label>
          <label><input v-model="mode" type="radio" name="registration" value="open">Свободная любым доступным способом</label>
        </fieldset>
        <small>Кто может создавать бюджеты и приглашать новых пользователей, выбираешь отдельно в «Правах пользователей». Для доступа к чужому бюджету нужно приглашение.</small>
        <small v-if="mode==='open'" class="warn">Любой посетитель сможет создать аккаунт с паролем без проверки почты или Telegram.</small>
        <Notice :error="error"/>
        <small v-if="saved && mode===config.registration" role="status" class="mint">Режим регистрации сохранён</small>
        <button class="primary" :disabled="busy||mode===config.registration">Сохранить</button>
      </form>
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
