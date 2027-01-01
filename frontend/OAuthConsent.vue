<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,accountLabel,api,Failure,telegramLogin,useSession,type ApiKey,type OAuthRequest} from './model'
import PasskeyLogin from './PasskeyLogin.vue'
import Credentials from './Credentials.vue'
import KeyRights from './KeyRights.vue'
import Notice from './Notice.vue'
import OAuthDuration from './OAuthDuration.vue'
import Reauthenticate from './Reauthenticate.vue'

const props=defineProps<{ticket:string}>()
const request=ref<OAuthRequest>()
const needsPassword=computed(()=>!account.value?.login && !account.value?.telegram && !account.value?.passkey || account.value?.passwordReset)
const origin=computed(()=>request.value?new URL(request.value.redirect).origin:'')
const busy=ref(false),loading=ref(true),error=ref('')
const reauth=ref<{passwordOnly:boolean}>()
const scope=ref<ApiKey['scope']>('identity')
const writes=ref<ApiKey['writes']>([])
const catalogWrites=ref<ApiKey['catalogWrites']>([])
const duration=ref('once')
const noAccess=ref(false)

function failed(e:unknown){
  if(e instanceof Failure && e.status===403 && e.extras.unavailable){
    request.value=undefined
    noAccess.value=true
  }else error.value=(e as Error).message
}
async function load(){
  loading.value=true
  error.value=''
  noAccess.value=false
  request.value=undefined
  scope.value='identity'
  writes.value=[]
  catalogWrites.value=[]
  try{
    if(!account.value)useSession(await api('session'))
    if(account.value)request.value=await api('oauthPreview',{ticket:props.ticket})
    duration.value=request.value?.offline?'30d':'once'
  }catch(e){failed(e)}
  finally{loading.value=false}
}
void load()
async function changeUser(){
  if(busy.value||!account.value)return
  busy.value=true;error.value=''
  try{await api('logout');await load()}
  catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function approve(){
  if(!request.value||busy.value)return
  busy.value=true
  reauth.value=undefined
  error.value=''
  try{
    const answer=await api('oauthApprove',{ticket:props.ticket,...request.value.context,
      scope:scope.value,writes:writes.value,catalogWrites:catalogWrites.value,duration:duration.value})
    location.replace(answer.redirect)
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else failed(e)
    busy.value=false
  }
}
function deny(){
  if(request.value&&!busy.value)location.replace(request.value.deny)
}
</script>

<template>
  <h1>Подключение MCP</h1>
  <p v-if="loading" role="status">Проверяю запрос…</p>
  <Credentials v-else-if="!account" mode="signIn" @busy="busy=$event" @done="load">
    <p>Войди, чтобы проверить запрос и выбрать права. Вход сам по себе не даёт доступ к бюджету.</p>
    <PasskeyLogin v-model:busy="busy" autofill @done="load"/>
    <template v-if="telegramLogin">
      <a class="soft" href="/" target="_blank" rel="noopener noreferrer">Войти через Telegram в новой вкладке</a>
      <button type="button" class="link" @click="load">Я вошёл, продолжить</button>
    </template>
  </Credentials>
  <template v-else-if="noAccess">
    <p role="alert">У аккаунта «<strong><bdi>{{accountLabel}}</bdi></strong>» нет доступа к этому бюджету.</p>
    <p>Войди в аккаунт участника бюджета, чтобы продолжить подключение.</p>
    <small>Выход завершит текущий сеанс Дренег во всех вкладках этого профиля браузера.</small>
    <button type="button" class="primary" :disabled="busy" @click="changeUser">Выйти и сменить аккаунт</button>
  </template>
  <template v-else-if="request">
    <div class="stack client">
      <p>Приложение <strong><bdi>{{request.client}}</bdi></strong> запрашивает доступ к бюджету
        <strong>«<bdi>{{request.budget}}</bdi>»</strong> от имени «<bdi>{{request.profile}}</bdi>».</p>
      <details class="field">
        <summary>Ответ получит <bdi dir="ltr">{{origin}}</bdi></summary>
        <code dir="ltr" translate="no">{{request.redirect}}</code>
      </details>
      <small>Название указало само приложение. Проверь адрес и разрешай доступ, только если сам начал подключение.</small>
    </div>
    <p v-if="needsPassword" class="warn">Сначала задай логин и пароль в настройках аккаунта. Затем начни подключение заново.</p>
    <form v-else class="stack" method="post" action="/api/oauthApprove" :aria-busy="busy" @submit.prevent="approve">
      <KeyRights mcp v-model:scope="scope" v-model:writes="writes" v-model:catalog-writes="catalogWrites" :busy="busy"/>
      <OAuthDuration v-if="request.refresh" v-model="duration" :request="request" :busy="busy"/>
      <small v-else>Доступ на 15 минут. Приложение не поддерживает продление.</small>
      <div class="flex wrap setup-actions">
        <button type="button" class="soft" :disabled="busy" @click="deny">Отклонить</button>
        <button type="submit" class="primary" :disabled="busy">Разрешить доступ</button>
      </div>
    </form>
    <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="approve" @cancel="reauth=undefined">
      Подтверди подключение к бюджету «{{request.budget}}» для {{origin}}.
    </Reauthenticate>
  </template>
  <Notice :error="error"/>
  <a v-if="!loading&&(!request||needsPassword)" class="link" href="/">Вернуться в Дреньги</a>
</template>

<style scoped>
.client {padding-block:14px;border-block:1px solid var(--rule);gap:8px}
.client,form {min-width:0}
summary {font-weight:600}
</style>
