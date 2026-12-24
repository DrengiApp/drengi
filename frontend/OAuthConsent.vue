<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,api,Failure,useSession,type ApiKey,type OAuthRequest} from './model'
import Credentials from './Credentials.vue'
import KeyRights from './KeyRights.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const props=defineProps<{ticket:string}>()
const request=ref<OAuthRequest>()
const origin=computed(()=>request.value?new URL(request.value.redirect).origin:'')
const busy=ref(false),loading=ref(true),error=ref('')
const reauth=ref<{passwordOnly:boolean}>()
const scope=ref<ApiKey['scope']>('identity')
const writes=ref<ApiKey['writes']>([])
const catalogWrites=ref<ApiKey['catalogWrites']>([])
const renew=ref(false)

async function load(){
  loading.value=true
  error.value=''
  request.value=undefined
  scope.value='identity'
  writes.value=[]
  catalogWrites.value=[]
  renew.value=false
  try{
    if(!account.value)useSession(await api('session'))
    if(account.value)request.value=await api('oauthPreview',{ticket:props.ticket})
  }catch(e){error.value=(e as Error).message}
  finally{loading.value=false}
}
void load()
async function approve(){
  if(!request.value||busy.value)return
  busy.value=true
  reauth.value=undefined
  error.value=''
  try{
    const answer=await api('oauthApprove',{ticket:props.ticket,...request.value.context,
      scope:scope.value,writes:writes.value,catalogWrites:catalogWrites.value,renew:renew.value})
    location.replace(answer.redirect)
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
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
  <Credentials v-else-if="!account" mode="signIn" @done="load">
    <p>Войди, чтобы проверить запрос и выбрать права. Вход сам по себе не даёт доступ к бюджету.</p>
  </Credentials>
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
    <p v-if="!account.login||account.passwordReset" class="warn">Сначала задай логин и пароль в настройках аккаунта. Затем начни подключение заново.</p>
    <form v-else class="stack" method="post" action="/api/oauthApprove" :aria-busy="busy" @submit.prevent="approve">
      <KeyRights mcp v-model:scope="scope" v-model:writes="writes" v-model:catalog-writes="catalogWrites" :busy="busy"/>
      <label v-if="request.refresh&&!request.offline" class="flex renew">
        <input type="checkbox" v-model="renew" :disabled="busy">Разрешить продление до 30 дней
      </label>
      <small aria-live="polite">{{request.offline||renew?'Приложение сможет обновлять доступ без твоего участия в течение 30 дней.':'Доступ на 15 минут.'}}
        Отозвать его можно в настройках бюджета в разделе «API-ключи».</small>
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
  <a v-if="!loading&&(!request||!account?.login||account.passwordReset)" class="link" href="/">Вернуться в Дреньги</a>
</template>

<style scoped>
.client {padding-block:14px;border-block:1px solid var(--rule);gap:8px}
.client,form {min-width:0}
summary {font-weight:600}
.renew {min-height:44px}
</style>
