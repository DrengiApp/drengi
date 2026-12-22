<script setup lang="ts">
import {ref} from 'vue'
import {account,api,books,bookUrl,Failure,inviteToken,local,useSession,type InviteInfo} from './model'
import Credentials from './Credentials.vue'
import Notice from './Notice.vue'

const invite=ref<InviteInfo>(), error=ref(''), profile=ref(''), busy=ref(false), register=ref(true)
function openIfMember(book:string){
  if(!books.value.some(b=>b.book===book))return false
  invite.value=undefined
  location.replace(bookUrl(book))
  return true
}
async function preview(){
  error.value='';invite.value=undefined
  try{
    const info=await api('inviteInfo',{token:inviteToken})
    if(openIfMember(info.book))return
    invite.value=info
    profile.value=info.profile||''
    register.value=!info.returning_member
  }catch(e){error.value=(e as Error).message}
}
if(inviteToken!==null)void preview()
async function signedIn(){
  if(inviteToken!==null){
    // The invitation can already have been accepted in another tab.
    if(!invite.value || !openIfMember(invite.value.book))await preview()
    return
  }
  const book=new URLSearchParams(location.search).get('book')
  if(book&&!books.value.some(b=>b.book===book))location.replace('/')
  else location.reload()
}
async function join(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    const result=await api('join',{token:inviteToken,profile:profile.value})
    location.replace(bookUrl(result.book))
  }catch(e){
    if(e instanceof Failure && [409,410].includes(e.status) && invite.value){
      const session=await api('session').catch(()=>null)
      if(session?.user){
        useSession(session)
        if(openIfMember(invite.value.book))return
      }
      if(e.status===410)invite.value=undefined
    }
    error.value=(e as Error).message
  }finally{busy.value=false}
}
async function existingAccount(){
  busy.value=true;error.value=''
  try{
    const session=await api('session')
    if(session.user){useSession(session);await signedIn()}
    else register.value=false
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function changeUser(){
  busy.value=true;error.value=''
  try{await api('logout');await preview()}
  catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <template v-if="inviteToken!==null">
    <template v-if="invite">
      <div class="field">
        <small>Приглашение в бюджет</small>
        <h1>{{invite.name}}</h1>
      </div>
      <p v-if="invite.assigned">Твой профиль — <strong>{{invite.profile}}</strong>. Он сохранит авторство прежних операций.</p>
      <small>Участники видят все счета и могут менять операции.</small>
      <template v-if="account">
        <form class="stack" method="post" @submit.prevent="join">
          <p>Аккаунт · <strong>{{account.login||'Локальный владелец'}}</strong></p>
          <label v-if="!invite.assigned" class="field">Имя в этом бюджете
            <input v-model="profile" autocomplete="nickname" name="profile" required maxlength="80">
          </label>
          <button class="primary" type="submit" :disabled="busy">Присоединиться</button>
        </form>
        <button class="link" :disabled="busy" @click="changeUser">Выйти и сменить аккаунт</button>
      </template>
      <template v-else>
        <p v-if="invite.returning_member">Чтобы вернуть доступ, войди в прежний аккаунт этого участника.</p>
        <div v-else class="flex auth-tabs">
          <button class="soft" :aria-pressed="register" :disabled="busy" @click="register=true">Новый аккаунт</button>
          <button class="soft" :aria-pressed="!register" :disabled="busy" @click="existingAccount">Уже есть аккаунт</button>
        </div>
        <Credentials :key="String(register)" :mode="register?'register':'signIn'" :invite="invite" @busy="busy=$event" @done="signedIn"/>
      </template>
    </template>
    <p v-else-if="!error" role="status">Проверяю приглашение…</p>
    <h1 v-else>Приглашение недоступно</h1>
    <Notice :error="error"/>
    <a v-if="account || (!invite && error)" class="soft" href="/">{{account?'К моим бюджетам':'Ко входу'}}</a>
  </template>
  <template v-else>
    <h1>Вход в Дреньги</h1>
    <Credentials mode="signIn" @done="signedIn"/>
    <details v-if="local" class="rules">
      <summary>Первый вход и личный файл</summary>
      <p>Для регистрации открой ссылку от администратора бюджета.</p>
      <p>Владелец локальной установки может открыть файл <strong>Drengi.html</strong> в этом браузере и задать логин и пароль в настройках аккаунта.</p>
      <small>Файл содержит личный ключ. Не пересылай его.</small>
    </details>
    <small v-else>Для регистрации открой ссылку от администратора бюджета.</small>
  </template>
</template>
