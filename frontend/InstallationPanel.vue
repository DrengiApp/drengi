<script setup lang="ts">
import {computed,onUnmounted,ref} from 'vue'
import {api,Failure,installationInvitePassword,local,passkeyMode,registration,telegramRequired,useSession,type AiConfig,type InstallationInvites,type InstallationRights,type InstallationStats,type TelegramConfig} from './model'
import Icon from './Icon.vue'
import AiConnection from './AiConnection.vue'
import InstallationStatsView from './InstallationStats.vue'
import InstallationInvitesView from './InstallationInvites.vue'
import InstallationUsersView from './InstallationUsers.vue'
import UserRights from './UserRights.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'
import TelegramSettings from './TelegramSettings.vue'
import {extension} from './extension'

const props=defineProps<{title:string;screen:'installation'|'users'|'telegram'|'installationAi'|'resourceAdmin';back:()=>void}>()
const resources=ref<{remainingMs:number}>()
const emit=defineEmits<{close:[];users:[]}>()
const stats=ref<InstallationStats>(),config=ref<TelegramConfig>()
const rights=ref<InstallationRights>(),ai=ref<AiConfig>()
const invites=ref<InstallationInvites>()
const directory=ref(false)
function closeDirectory(){directory.value=false}
function forgetProfile(id:string){
  const user=rights.value?.users.find(u=>u.id===id)
  if(user)delete user.telegramProfile
}
function closeInvite(){invites.value=undefined}
async function invite(){
  if(busy.value)return
  busy.value=true;error.value=''
  const start=Date.now()
  try{
    const data=await api('installationInvites',{},controller.signal)
    if(controller.signal.aborted||reauth.value)return
    invites.value=data
    until=Math.min(until,start+data.remainingMs)
    tick()
  }catch(e){
    if(e instanceof Failure && e.status===403)expire()
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
const mode=ref<TelegramConfig['registration']>('invite'),saved=ref(false)
const keys=ref<TelegramConfig['passkeys']>('off')
const changed=computed(()=>config.value && (mode.value!==config.value.registration || keys.value!==config.value.passkeys))
async function save(){
  if(busy.value || !config.value || !changed.value)return
  busy.value=true;saved.value=false;error.value=''
  try{
    const result=await api('registrationSave',{registration:mode.value,passkeys:keys.value,version:config.value.version})
    config.value=result
    registration.value=result.registration
    if(!local && passkeyMode.value!==result.passkeys)useSession(await api('session'))
    if(!result.remainingMs)return props.back()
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
  closeDirectory()
  stats.value=config.value=rights.value=invites.value=ai.value=resources.value=undefined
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
    if(props.screen==='resourceAdmin'){
      const result=await api('resourceAdmin',{},controller.signal)
      if(controller.signal.aborted||reauth.value)return
      resources.value=result
      until=start+result.remainingMs
      return tick()
    }
    const actions={installation:'installationStats',installationAi:'installationAi',users:'telegramSettings',telegram:'telegramSettings'} as const
    const [data,policy]=await Promise.all([
      api(actions[props.screen],{},controller.signal),
      props.screen==='users'?api('installationRights',{},controller.signal):undefined
    ])
    if(controller.signal.aborted||reauth.value)return
    rights.value=policy
    if('bot' in data){config.value=data;registration.value=mode.value=data.registration;keys.value=data.passkeys;saved.value=false}
    else if('model' in data)ai.value=data
    else stats.value=data
    // Measure the server's remaining time from request start. Opening a screen never restarts it.
    until=start+Math.min(data.remainingMs,policy?.remainingMs??Infinity)
    tick()
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')expire()
    else error.value=(e as Error).message
  }
}
async function refreshStats(){
  if(busy.value)return
  busy.value=true
  try{await load()}finally{busy.value=false}
}
function resume(){if(!document.hidden && (stats.value||config.value||ai.value||resources.value))tick()}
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
    Для управления установкой подтверди вход ключом доступа или с кодом из приложения.
  </Reauthenticate>
  <Modal v-else class="installation" :title="title" :back="back" :wide="screen==='installation'||screen==='users'||screen==='resourceAdmin'" :busy="busy" @close="emit('close')">
    <template v-if="error && !config">
      <Notice :error="error"/>
      <button class="soft" @click="load">Повторить</button>
    </template>
    <template v-else-if="stats||config||ai||resources">
      <component v-if="extension && resources" :is="extension.admin" :initial="resources" v-model:busy="busy" @expired="expire"/>
      <InstallationStatsView v-else-if="stats" :stats="stats" :busy="busy" @refresh="refreshStats" @users="emit('users')"/>
      <AiConnection v-else-if="ai" installation :initial="ai" v-model:busy="busy" @expired="expire"/>
      <template v-else-if="config && rights">
        <button class="soft directory" :disabled="busy" @click="directory=true">
          <Icon name="people"/>Обзор пользователей<Icon name="next" :size="16"/>
        </button>
        <div class="between wrap">
          <h3>Регистрация</h3>
          <button class="link" :aria-disabled="busy" @click="invite"><Icon name="add"/>Пригласить пользователя</button>
        </div>
        <form class="stack" method="post" @submit.prevent="save" @change="saved=false">
          <fieldset class="radio-options" aria-label="Режим регистрации" :disabled="busy">
            <label><input v-model="mode" type="radio" name="registration" value="invite">Только по приглашениям</label>
            <label>
              <input v-model="mode" type="radio" name="registration" value="telegram" :disabled="!config.enabled">
              <span>Свободная через Telegram<small v-if="!config.enabled">Сначала настрой вход в разделе «Telegram-бот».</small></span>
            </label>
            <label v-if="!telegramRequired"><input v-model="mode" type="radio" name="registration" value="open">Свободная любым доступным способом</label>
          </fieldset>
          <small v-if="installationInvitePassword">По ссылке «Пригласить пользователя» можно создать аккаунт с паролем. Без ссылки или по приглашению в бюджет нужен Telegram. Самостоятельно отвязать его нельзя.</small>
          <small v-else-if="telegramRequired">Для регистрации, в том числе по приглашению, нужен Telegram. Самостоятельно отвязать его нельзя.</small>
          <small v-else-if="mode==='open'" class="warn">Любой посетитель сможет создать аккаунт с паролем без проверки почты или Telegram.</small>
          <fieldset v-if="!local" class="radio-options" :disabled="busy">
            <legend>Ключи доступа</legend>
            <label><input v-model="keys" type="radio" name="passkeys" value="off">Выключены</label>
            <label><input v-model="keys" type="radio" name="passkeys" value="login">Вход и подтверждение действий</label>
            <label v-if="!telegramRequired"><input v-model="keys" type="radio" name="passkeys" value="signup">Вход, подтверждение и регистрация</label>
            <small v-if="keys==='off'">Сохранённые ключи останутся в аккаунтах. Для входа понадобится другой способ.</small>
            <small v-else-if="keys==='login'">Добавить ключ можно после входа в свой аккаунт.</small>
            <small v-else>{{mode==='open'?'С ключом можно зарегистрироваться и без приглашения.':'С ключом можно зарегистрироваться только по приглашению, разрешающему новый аккаунт.'}}</small>
          </fieldset>
          <Notice :error="error"/>
          <small v-if="saved && !changed" role="status" class="mint">Режим регистрации сохранён</small>
          <button v-if="changed" class="primary" :disabled="busy">Сохранить регистрацию</button>
        </form>
        <h3>Права пользователей</h3>
        <UserRights v-model="rights" v-model:busy="busy" @expired="expire"/>
        <Modal v-if="directory" class="installation" wide title="Обзор пользователей" :back="closeDirectory" back-label="Назад к пользователям" :busy="busy" @close="closeDirectory">
          <InstallationUsersView v-model:busy="busy" @expired="expire" @unlinked="forgetProfile"/>
          <small class="deadline inline" :class="{soon:seconds<=60}">
            <Icon name="shield" :size="16"/>До повторного подтверждения <span>{{remaining}}</span>
          </small>
        </Modal>
        <Modal v-if="invites" title="Пригласить пользователя" :back="closeInvite" back-label="Назад к пользователям" :busy="busy" @close="closeInvite">
          <InstallationInvitesView :initial="invites" v-model:busy="busy" @expired="expire"/>
          <small :class="{soon:seconds<=60}">До повторного подтверждения {{remaining}}</small>
        </Modal>
      </template>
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
.directory {justify-content:flex-start}
.directory :last-child {margin-left:auto}
.deadline {position:sticky;bottom:0;background:var(--surface);border-top:1px solid var(--rule);padding:10px 0;margin-bottom:-10px}
.deadline span {margin-left:auto;flex:none}
.soon {color:var(--gold)}
</style>
