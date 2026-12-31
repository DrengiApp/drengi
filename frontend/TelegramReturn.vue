<script setup lang="ts">
import {computed,onBeforeUnmount,onMounted,ref} from 'vue'
import {api,bookUrl,Failure,findBook,firstBookFields,openNewAccount,operationLink,viewLink,passwordRules,telegramConfirmation} from './model'
import FirstBook from './FirstBook.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'
import RegistrationInvite from './RegistrationInvite.vue'

const {callback}=defineProps<{callback:URLSearchParams}>()
const state=callback.get('state')
const host=location.host
const flow=ref<Awaited<ReturnType<typeof api<'telegramExchange'>>>>()
const done=ref<Awaited<ReturnType<typeof api<'telegramComplete'>>>>()
const choice=ref<'login'|'link'|'recover'|'register'|'connect'|'choose'>('login')
let book='',section=''
try{
  const saved=sessionStorage.getItem('drengi:telegramReturn')
  sessionStorage.removeItem('drengi:telegramReturn')
  if(saved)[book,section]=saved.split('#')
}catch{ /* The default page also works without storage. */ }
const chatBooks=computed(()=>{
  const books=done.value?.session?.books||[]
  const target=done.value?.book||book
  const current=target && findBook(target,books)
  return current?[current]:books
})
const preferences=(id:string)=>bookUrl(id)+'#settings/preferences'
const profile=ref(''),login=ref(''),password=ref(''),otp=ref(''),error=ref('')
const agreed=ref(false),challenge=ref(false),visible=ref(false),busy=ref(false)
const invite=computed(()=>flow.value?.invite)
const firstBook=computed(()=>choice.value==='register'&&flow.value?.firstBook)
const budget=ref(firstBookFields())
const linking=computed(()=>choice.value==='link'||choice.value==='connect')
const newPassword=computed(()=>choice.value==='recover')
const tooLong=computed(()=>password.value.length>256 && [...password.value].length>256)
const action=computed(()=>{
  if(choice.value==='recover')return 'Сменить пароль'
  if(firstBook.value)return 'Создать аккаунт и бюджет'
  if(choice.value==='connect'&&!invite.value)return 'Подключить Telegram и войти'
  const verb=linking.value?'Подключить Telegram':choice.value==='register'?'Создать аккаунт':'Войти'
  return invite.value?verb+' и присоединиться':verb
})
function clearCredentials(){
  login.value=password.value=otp.value=error.value=''
  agreed.value=challenge.value=visible.value=false
}
function choose(create:boolean){
  clearCredentials()
  choice.value=create?'register':'connect'
}
async function leave(){
  let target=done.value?.book?bookUrl(done.value.book):'/'
  try{
    if(done.value && !done.value.book && choice.value!=='register'){
      const current=book && findBook(book,(done.value.session??await api('session')).books)
      if(section && operationLink('#'+section))target='/#'+section
      else if(book)target=bookUrl(current?current.ids[0]:book)
      if(section && (viewLink('#'+section)||section==='change-password'||(current && section==='preferences')))target+='#'+section
    }
  }catch{ /* Fall back to the default page if the session cannot be refreshed. */ }
  if(done.value && choice.value==='register')return openNewAccount(done.value.book)
  // Even a hash-only return must leave the callback and load the new session.
  history.replaceState(null,'',target)
  location.reload()
}
async function submit(){
  if(!flow.value||choice.value==='choose'||busy.value||tooLong.value||(linking.value&&!agreed.value))return
  busy.value=true;visible.value=false;error.value=''
  try{
    const data=choice.value==='link'?{currentPassword:password.value}:
      choice.value==='recover'?{password:password.value}:
      choice.value==='connect'?{login:login.value,password:password.value}:{}
    done.value=await api('telegramComplete',{state,choice:choice.value,...data,otp:otp.value||undefined,
      firstBook:firstBook.value?budget.value:undefined,
      profile:invite.value&&!invite.value.assigned?profile.value:undefined})
    clearCredentials()
    if(!linking.value && choice.value!=='recover')await leave()
  }catch(e){
    if(e instanceof Failure && e.extras.step==='otp')challenge.value=true
    else{
      if(e instanceof Failure && (e.status===410||e.extras.step==='passwordReset')){
        clearCredentials()
        flow.value=undefined
      }
      error.value=(e as Error).message
    }
  }finally{otp.value='';busy.value=false}
}
async function exchange(){
  const code=callback.get('code')
  if(!state||!code||callback.has('error')||callback.getAll('state').length!==1||callback.getAll('code').length!==1){
    error.value='Telegram не подтвердил вход. Начни заново.'
    return
  }
  try{
    const result=await api('telegramExchange',{state,code})
    flow.value=result
    if(result.step==='reauth'){
      // Only the original tab can submit the pending form. Don't send credentials across tabs.
      const channel=telegramConfirmation(state)
      channel.postMessage('ready')
      channel.close()
      window.close()
      return
    }
    if(result.firstBook)budget.value.profile=result.firstName||'Я'
    profile.value=result.invite?.profile||(result.step==='choose'?result.firstName:result.name)
    if(result.step==='choose' && result.canCreate)choose(true)
    else choice.value=result.step
    if(result.step==='login'&&!result.invite&&!result.otp)await submit()
  }catch(e){error.value=(e as Error).message}
}
function forget(){
  clearCredentials()
  done.value=flow.value=undefined
  error.value='Начни вход заново.'
}
onMounted(()=>{
  window.addEventListener('pagehide',forget)
  void exchange()
})
onBeforeUnmount(()=>window.removeEventListener('pagehide',forget))
</script>

<template>
  <template v-if="done && (linking || choice==='recover')">
    <h1 role="status">{{linking?'Telegram подключён':'Пароль изменён'}}</h1>
    <small>{{linking?'(А ещё остальные сеансы завершены)':'Остальные сеансы завершены.'}}</small>
    <template v-if="done.chat">
      <p>Бот <a class="mint" :href="'https://t.me/'+done.chat" target="_blank" rel="noopener noreferrer">@{{done.chat}}</a> узнает тебя в личке.</p>
      <template v-if="chatBooks.length">
        <p>Чтобы разрешить ему работать с твоим бюджетом, открой
          <a v-if="chatBooks.length===1" class="mint" :href="preferences(chatBooks[0].ids[0])">«Настройки → Я в бюджете → Предпочтения»</a><span v-else>«Настройки → Я в бюджете → Предпочтения»</span>.
          Поставь галочку «Разрешить управление бюджетом» и нажми «Разрешить доступ».</p>
        <div v-if="chatBooks.length>1" class="stack">
          <a v-for="b in chatBooks" :key="b.book" class="identity mint" :href="preferences(b.ids[0])">Предпочтения · <bdi>{{b.name}}</bdi></a>
        </div>
      </template>
      <p v-else>{{done.session?.user?.canCreateBook?'Создай бюджет или прими приглашение в чужой.':'Прими приглашение в бюджет.'}} Потом сможешь разрешить боту работать с ним в «Настройки → Я в бюджете → Предпочтения».</p>
    </template>
    <button class="primary" @click="leave">Готово</button>
  </template>
  <p v-else-if="done" role="status">Открываю Дреньги…</p>
  <template v-else-if="!flow">
    <p v-if="!error" role="status">Проверяю вход через Telegram…</p>
    <Notice v-else :error="error"/>
    <button v-if="error" class="soft" @click="leave">Вернуться в Дреньги</button>
  </template>
  <template v-else-if="flow.step==='reauth'">
    <h1>Telegram подтверждён</h1>
    <p>Вернись на вкладку Дренег, где ты начал подтверждение. Эту вкладку можно закрыть.</p>
  </template>
  <template v-else>
    <div class="field">
      <small>Telegram<span v-if="flow.name"> · <bdi>{{flow.name}}</bdi></span><bdi v-if="flow.username"> · @{{flow.username}}</bdi></small>
      <h1 v-if="firstBook">Первый бюджет</h1>
      <h1 v-else-if="invite">Приглашение в бюджет «{{invite.name}}»</h1>
      <h1 v-else-if="linking">Подключение Telegram</h1>
      <h1 v-else-if="!flow.installationInvite">{{choice==='recover'?'Восстановление пароля':choice==='login'?'Вход в Дреньги':'Telegram подтверждён'}}</h1>
    </div>
    <template v-if="invite">
      <p v-if="invite.assigned">Твой профиль — <strong>{{invite.profile}}</strong>. Он сохранит авторство прежних операций.</p>
      <small>Участники видят все счета и могут менять операции.</small>
    </template>
    <RegistrationInvite v-if="flow.installationInvite" :invite="flow.installationInvite"/>
    <template v-else-if="flow.step==='choose'">
      <div v-if="flow.canCreate" class="flex auth-tabs">
        <button class="soft" :aria-pressed="choice==='register'" :disabled="busy" @click="choose(true)">Новый аккаунт</button>
        <button class="soft" :aria-pressed="choice==='connect'" :disabled="busy" @click="choose(false)">Уже есть аккаунт</button>
      </div>
      <template v-else-if="choice==='choose'">
        <p>На <bdi>{{host}}</bdi> к этому Telegram пока не привязан аккаунт Дренег.</p>
        <p v-if="invite?.returning_member">Чтобы вернуть доступ, войди в прежний аккаунт этого участника.</p>
        <p v-else-if="invite">По этой ссылке можно присоединиться только с существующим аккаунтом.</p>
        <p v-else>Для регистрации открой ссылку из приглашения в Дреньги или в бюджет.</p>
        <button class="primary" @click="choose(false)">Уже есть аккаунт</button>
        <button class="soft" @click="leave">Отмена</button>
      </template>
    </template>
    <form v-if="choice!=='choose'" :id="'auth-telegram-'+choice" class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
      <input v-if="flow.login" type="hidden" name="username" autocomplete="username" :value="flow.login">
      <label v-if="invite && !invite.assigned" class="field">Имя в этом бюджете
        <input v-model="profile" name="profile" autocomplete="nickname" required maxlength="80" pattern=".*\S.*">
      </label>
      <template v-if="choice==='register'">
        <FirstBook v-if="firstBook" v-model="budget" :busy="busy"/>
        <small v-else>Логин и пароль можно добавить позже в настройках.</small>
      </template>
      <p v-if="choice==='link'">Аккаунт Дренег · <strong>{{flow.login}}</strong></p>
      <template v-if="choice==='connect'">
        <p>Введи логин и пароль от Дренег на <bdi>{{host}}</bdi>. В следующий раз сможешь войти через этот Telegram.</p>
        <small v-if="!flow.telegramRequired && flow.passkeys!=='off'">Входишь только с ключом? Нажми «Отмена», войди с ключом и задай логин и пароль в настройках аккаунта.</small>
      </template>
      <small v-if="linking || choice==='register'">Владелец установки увидит твоё имя, @username и ID в Telegram.</small>
      <small v-if="choice==='recover'">Введи новый пароль и код из приложения. После смены пароля остальные сеансы завершатся.</small>
      <label v-if="choice==='connect'" class="field">Логин
        <input v-model="login" name="username" autocomplete="username" autocapitalize="none" autocorrect="off" :spellcheck="false" required maxlength="64">
      </label>
      <div v-if="newPassword || linking" class="field">
        <label for="telegram-password">{{choice==='recover'?'Новый пароль':'Пароль от Дренег'}}</label>
        <small v-if="newPassword">Минимум 15 символов. Можно использовать фразу с пробелами.</small>
        <div class="password-field">
          <input id="telegram-password" v-model="password" :type="visible?'text':'password'" required name="password"
            :passwordrules="newPassword?passwordRules:undefined"
            :autocomplete="newPassword?'new-password':'current-password'" :minlength="newPassword?15:undefined"
            :spellcheck="false" autocorrect="off" autocapitalize="none" :aria-invalid="tooLong||undefined">
          <button type="button" class="iconbtn" :aria-label="visible?'Скрыть пароль':'Показать пароль'" :aria-pressed="visible" @click="visible=!visible">
            <Icon :name="visible?'mask':'eye'"/>
          </button>
        </div>
        <small v-if="tooLong" class="warn" role="alert">Пароль слишком длинный. Максимум 256 символов.</small>
      </div>
      <OtpField v-if="challenge||flow.otp||choice==='recover'" v-model="otp" :allow-recovery="choice==='login'" :focus="challenge||(choice==='login'&&!invite)"/>
      <small v-if="linking">Остальные сеансы Дренег завершатся. <strong v-if="flow.telegramRequired">Самостоятельно отвязать Telegram потом нельзя.</strong></small>
      <label v-if="linking" class="inline"><input type="checkbox" required v-model="agreed">Подтверждаю привязку к этой телеге</label>
      <Notice :error="error"/>
      <button class="primary" type="submit" :disabled="busy||tooLong">{{busy?'Подожди…':action}}</button>
      <button class="soft" type="button" :disabled="busy" @click="leave">Отмена</button>
    </form>
  </template>
</template>

<style scoped>
a {text-decoration:underline;text-underline-offset:3px}
</style>
