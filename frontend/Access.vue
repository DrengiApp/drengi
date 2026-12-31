<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,api,bookUrl,Failure,findBook,installationInvitePassword,inviteToken,local,offerFirstBook,passkeyMode,operationLink,viewLink,registration,startTelegram,telegramLogin,telegramRequired,useSession,type InstallationInvite,type InviteInfo} from './model'
import Credentials from './Credentials.vue'
import RegistrationInvite from './RegistrationInvite.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import PasskeyLogin from './PasskeyLogin.vue'
import PasskeySignup from './PasskeySignup.vue'
import {supportsKeys} from './passkeys'
import {debtInvite} from './debts'

const invite=ref<InviteInfo>(), error=ref(''), profile=ref(''), busy=ref(false), register=ref(false)
const signup=ref(false),installation=ref<InstallationInvite>()
const telegramFirst=computed(()=>registration.value==='telegram' && telegramLogin.value)
const passwordInvite=computed(()=>invite.value?.canRegister && !telegramRequired.value)
const keySignup=ref(false)
const canSignupWithKey=computed(()=>supportsKeys && passkeyMode.value==='signup' && !telegramRequired.value)
const password=ref(location.hash==='#change-password')
const who=computed(()=>account.value?.login||(account.value?.telegram?account.value.telegramProfile?.name||'Telegram':account.value?.passkey?'Ключ доступа · '+account.value.id.slice(0,8):'Локальный владелец'))
async function telegram(intent:'login'|'recover'){
  busy.value=true;error.value=''
  try{await startTelegram(intent)}
  catch(e){error.value=(e as Error).message;busy.value=false}
}
function openIfMember(book:string){
  if(!findBook(book))return false
  invite.value=undefined
  location.replace(bookUrl(book))
  return true
}
async function preview(){
  error.value='';invite.value=installation.value=undefined
  try{
    const info=await api('inviteInfo',{token:inviteToken})
    if(!('book' in info)){installation.value=info;return}
    if(openIfMember(info.book))return
    invite.value=info
    profile.value=info.profile||''
    register.value=!!passwordInvite.value
  }catch(e){error.value=(e as Error).message}
}
if(inviteToken!==null)void preview()
async function signedIn(){
  if(debtInvite.value){history.replaceState(null,'',debtInvite.value);location.reload();return}
  if(inviteToken!==null){
    // The invitation can already have been accepted in another tab.
    if(!invite.value || !openIfMember(invite.value.book))await preview()
    return
  }
  const book=new URLSearchParams(location.search).get('book')
  if(book&&!findBook(book)&&!operationLink()&&!viewLink())location.replace('/')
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
    <template v-if="installation">
      <RegistrationInvite :invite="installation"/>
      <template v-if="account">
        <p>Ты уже вошёл в аккаунт <strong><bdi>{{who}}</bdi></strong>. Ссылка предназначена для нового аккаунта. Твои права не изменились.</p>
        <button class="link" :disabled="busy" @click="changeUser">Выйти и создать новый аккаунт</button>
      </template>
      <PasskeySignup v-else-if="keySignup && canSignupWithKey" v-model:busy="busy" @cancel="keySignup=false"/>
      <template v-else>
        <button v-if="canSignupWithKey" class="soft" :disabled="busy" @click="keySignup=true"><Icon name="key"/>Создать аккаунт с ключом</button>
        <button v-if="telegramLogin" class="primary" :disabled="busy" @click="telegram('login')">
          <Icon name="send"/>Создать аккаунт через Telegram
        </button>
        <template v-if="!telegramRequired || installationInvitePassword">
          <button v-if="telegramLogin && !password" class="link" :disabled="busy" @click="password=true">Создать аккаунт с паролем</button>
          <Credentials v-else mode="signup" @busy="busy=$event"/>
        </template>
        <a class="link" href="/">Войти в свой аккаунт без изменения прав</a>
      </template>
    </template>
    <template v-else-if="invite">
      <div class="field">
        <small>Приглашение в бюджет</small>
        <h1>{{invite.name}}</h1>
      </div>
      <p v-if="invite.assigned">Твой профиль — <strong>{{invite.profile}}</strong>. Он сохранит авторство прежних операций.</p>
      <small>Участники видят все счета и могут менять операции.</small>
      <template v-if="account">
        <form class="stack" method="post" @submit.prevent="join">
          <p>Аккаунт · <strong><bdi>{{who}}</bdi></strong></p>
          <label v-if="!invite.assigned" class="field">Имя в этом бюджете
            <input v-model="profile" autocomplete="nickname" name="profile" required maxlength="80">
          </label>
          <button class="primary" type="submit" :disabled="busy">Присоединиться</button>
        </form>
        <button class="link" :disabled="busy" @click="changeUser">Выйти и сменить аккаунт</button>
      </template>
      <PasskeySignup v-else-if="keySignup && canSignupWithKey && invite.canRegister" :invite="invite" v-model:busy="busy" @cancel="keySignup=false"/>
      <template v-else>
        <p v-if="invite.returning_member">Чтобы вернуть доступ, войди в прежний аккаунт этого участника.</p>
        <p v-else-if="!invite.canRegister">По этой ссылке можно присоединиться только с существующим аккаунтом. Войди в него.</p>
        <button v-if="telegramLogin" class="primary" :disabled="busy" @click="telegram('login')">
          <Icon name="send"/>Присоединиться через Telegram
        </button>
        <PasskeyLogin v-model:busy="busy" :autofill="!register && (!telegramLogin || password)" @done="signedIn"/>
        <button v-if="canSignupWithKey && invite.canRegister" class="link" :disabled="busy" @click="keySignup=true">Создать аккаунт с ключом</button>
        <button v-if="telegramLogin && !password" class="link" :disabled="busy" @click="password=true">
          {{passwordInvite?'Войти или зарегистрироваться с паролем':'Войти с паролем'}}
        </button>
        <template v-else>
          <div v-if="passwordInvite" class="flex auth-tabs">
            <button class="soft" :aria-pressed="register" :disabled="busy" @click="register=true">Новый аккаунт</button>
            <button class="soft" :aria-pressed="!register" :disabled="busy" @click="existingAccount">Уже есть аккаунт</button>
          </div>
          <Credentials :key="String(register)" :mode="register?'register':'signIn'" :invite="invite" @busy="busy=$event" @done="signedIn"/>
        </template>
      </template>
    </template>
    <p v-else-if="!error" role="status">Проверяю приглашение…</p>
    <h1 v-else>Приглашение недоступно</h1>
    <p v-if="!account && telegramRequired && !telegramLogin && (invite?.canRegister || (installation && !installationInvitePassword))" class="warn">
      Для регистрации нужен Telegram. Сейчас вход через него выключен. Обратись к владельцу установки.
    </p>
    <Notice :error="error"/>
    <a v-if="account || (!invite && !installation && error)" class="soft" href="/">{{account?'К моим бюджетам':'Ко входу'}}</a>
  </template>
  <template v-else-if="keySignup && canSignupWithKey && registration==='open'">
    <h1>Новый аккаунт с ключом</h1>
    <PasskeySignup v-model:busy="busy" @cancel="keySignup=false"/>
  </template>
  <template v-else>
    <h1>{{signup?'Новый аккаунт':'Вход в Дреньги'}}</h1>
    <p v-if="telegramFirst" class="muted">{{offerFirstBook?'Впервые здесь? Через Telegram можно зарегистрироваться и сразу создать свой бюджет.':'Через Telegram можно войти или создать аккаунт без приглашения.'}}</p>
    <button v-if="telegramLogin" :class="telegramFirst?'primary':'soft'" :disabled="busy" @click="telegram('login')">
      <Icon name="send"/>Продолжить через Telegram
    </button>
    <PasskeyLogin v-if="!signup" v-model:busy="busy" :autofill="!telegramFirst || password" @done="signedIn"/>
    <Notice :error="error"/>
    <button v-if="telegramFirst && !password" type="button" class="link" :disabled="busy" @click="password=true">Войти с паролем</button>
    <Credentials v-else :key="String(signup)" :mode="signup?'signup':'signIn'" @busy="busy=$event" @done="signedIn"/>
    <button v-if="!signup && registration==='open' && canSignupWithKey" class="link" :disabled="busy" @click="keySignup=true">Создать аккаунт с ключом</button>
    <button v-if="registration==='open' && !telegramRequired" class="link" :disabled="busy" @click="signup=!signup">
      {{signup?'Уже есть аккаунт':'Зарегистрироваться с паролем'}}
    </button>
    <small v-else-if="installationInvitePassword && !telegramLogin">Вход через Telegram выключен. Для регистрации открой приглашение в Дреньги от владельца установки.</small>
    <small v-else-if="telegramRequired && !telegramLogin">Регистрация временно недоступна. Для неё нужен вход через Telegram.</small>
    <small v-else-if="!local && !telegramFirst">Для регистрации открой приглашение в Дреньги или в бюджет.</small>
    <button v-if="telegramLogin && !signup && (!telegramFirst || password)" class="link" :disabled="busy" @click="telegram('recover')">
      Восстановить пароль через Telegram и код приложения
    </button>
    <details v-if="local" class="rules">
      <summary>Первый вход и личный файл</summary>
      <p v-if="registration==='invite'">Для регистрации открой приглашение в Дреньги или в бюджет.</p>
      <p>Владелец локальной установки может открыть файл <strong>Drengi.html</strong> в этом браузере и задать логин и пароль в настройках аккаунта.</p>
      <small>Файл содержит личный ключ. Не пересылай его.</small>
    </details>
    <section v-if="!signup" class="setup-heading about">
      <h2>Что это?</h2>
      <p class="muted">Дреньги — учёт денег для себя, семьи или команды. Записывай доходы и расходы, сверяй остатки и смотри, куда уходят деньги.</p>
      <a class="link" href="https://about.drengi.app/" target="_blank" rel="noopener noreferrer">Подробнее о Дреньгах <span aria-hidden="true">↗</span></a>
    </section>
  </template>
</template>

<style scoped>
.about h2 {font-size:1rem}
.about p {margin:6px 0;font-size:.92rem}
</style>
