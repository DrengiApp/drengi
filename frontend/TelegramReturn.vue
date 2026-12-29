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
const flow=ref<Awaited<ReturnType<typeof api<'telegramExchange'>>>>()
const done=ref<Awaited<ReturnType<typeof api<'telegramComplete'>>>>()
const choice=ref<'login'|'link'|'recover'|'register'|'connect'>('login')
const profile=ref(''),login=ref(''),password=ref(''),otp=ref(''),error=ref('')
const manual=ref(false),agreed=ref(false),challenge=ref(false),visible=ref(false),busy=ref(false)
const invite=computed(()=>flow.value?.invite)
const firstBook=computed(()=>choice.value==='register'&&flow.value?.firstBook)
const budget=ref(firstBookFields())
const linking=computed(()=>choice.value==='link'||choice.value==='connect')
const newPassword=computed(()=>choice.value==='recover'||(choice.value==='register'&&manual.value))
const tooLong=computed(()=>password.value.length>256 && [...password.value].length>256)
const action=computed(()=>{
  if(choice.value==='recover')return 'Сменить пароль'
  if(firstBook.value)return 'Создать аккаунт и бюджет'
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
    const [book,section]=sessionStorage.getItem('drengi:telegramReturn')?.split('#')||[]
    sessionStorage.removeItem('drengi:telegramReturn')
    if(done.value && !done.value.book && choice.value!=='register'){
      const current=book && findBook(book,(await api('session')).books)
      if(section && operationLink('#'+section))target='/#'+section
      else if(book)target=bookUrl(current?current.ids[0]:book)
      if(section && (viewLink('#'+section)||section==='change-password'||(current && section==='preferences')))target+='#'+section
    }
  }catch{ /* The default page also works without storage or a saved budget. */ }
  if(done.value && choice.value==='register')return openNewAccount(done.value.book)
  // Even a hash-only return must leave the callback and load the new session.
  history.replaceState(null,'',target)
  location.reload()
}
async function submit(){
  if(!flow.value||busy.value||tooLong.value||(linking.value&&!agreed.value))return
  busy.value=true;visible.value=false;error.value=''
  try{
    const data=choice.value==='link'?{currentPassword:password.value}:
      choice.value==='recover'?{password:password.value}:
      choice.value==='connect'||newPassword.value?{login:login.value,password:password.value}:{}
    done.value=await api('telegramComplete',{state,choice:choice.value,...data,otp:otp.value||undefined,
      firstBook:firstBook.value?budget.value:undefined,
      profile:invite.value&&!invite.value.assigned?profile.value:undefined})
    clearCredentials()
    if(!done.value.backup && !linking.value && choice.value!=='recover')leave()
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
    if(result.firstBook)budget.value.profile=result.name||'Я'
    profile.value=result.invite?.profile||''
    if(result.step==='choose')choose(result.canCreate)
    else choice.value=result.step
    if(result.step==='login'&&!result.invite&&!result.otp)await submit()
  }catch(e){error.value=(e as Error).message}
}
const backup=ref<HTMLElement>(),message=ref('')
const backupText=computed(()=>{
  const data=done.value?.backup
  return data?location.origin+'\nЛогин · '+data.login+'\nПароль · '+data.password:''
})
async function copy(){
  try{
    await navigator.clipboard.writeText(backupText.value)
    message.value='Логин и пароль скопированы'
  }catch{
    if(!backup.value)return
    backup.value.focus()
    window.getSelection()?.selectAllChildren(backup.value)
    message.value='Скопируй выделенный текст вручную.'
  }
}
function download(){
  const link=document.createElement('a')
  link.download='Drengi-login.txt'
  link.href=URL.createObjectURL(new Blob([backupText.value+'\n'],{type:'text/plain;charset=utf-8'}))
  link.click()
  window.setTimeout(()=>URL.revokeObjectURL(link.href),30000)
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
  <template v-if="done">
    <template v-if="done.backup">
      <h1>Сохрани логин и пароль</h1>
      <p>Они понадобятся для подтверждения важных действий и входа без Telegram. Эти данные видны только сейчас.</p>
      <code id="telegram-backup" ref="backup" translate="no" tabindex="0">{{backupText}}</code>
      <div class="flex wrap actions">
        <button class="soft" @click="copy"><Icon name="copy"/>Скопировать</button>
        <button class="soft" @click="download"><Icon name="download"/>Скачать .txt</button>
      </div>
      <small v-if="message" role="status" class="mint">{{message}}</small>
      <small>В файле пароль хранится открытым текстом. Перенеси его в менеджер паролей.</small>
    </template>
    <template v-else-if="linking || choice==='recover'">
      <h1 role="status">{{linking?'Telegram подключён':'Пароль изменён'}}</h1>
      <p>Остальные сеансы завершены.</p>
      <p v-if="done.chat">Бот @{{done.chat}} уже узнает тебя в личном чате.
        Чтобы разрешить ему доступ, выбери бюджет и открой «Настройки → Я в бюджете → Предпочтения».</p>
    </template>
    <button class="primary" @click="leave">Готово</button>
  </template>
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
      <h1 v-else-if="!flow.installationInvite">{{invite?'Приглашение в бюджет «'+invite.name+'»':choice==='recover'?'Восстановление пароля':choice==='link'?'Подключение Telegram':'Вход в Дреньги'}}</h1>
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
      <p v-else-if="invite?.returning_member">Войди в прежний аккаунт этого участника.</p>
      <p v-else-if="invite">По этой ссылке можно присоединиться только с существующим аккаунтом. Войди в него, чтобы подключить Telegram.</p>
      <p v-else>Регистрация доступна по приглашению. Если у тебя уже есть аккаунт, подключи к нему Telegram.</p>
    </template>
    <form :id="'auth-telegram-'+choice" class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
      <input v-if="flow.login" type="hidden" name="username" autocomplete="username" :value="flow.login">
      <label v-if="invite && !invite.assigned" class="field">Имя в этом бюджете
        <input v-model="profile" name="profile" autocomplete="nickname" required maxlength="80">
      </label>
      <template v-if="choice==='register'">
        <FirstBook v-if="firstBook" v-model="budget" :busy="busy"/>
        <template v-if="invite || flow.installationInvite">
          <small>Вход будет доступен через Telegram. Логин и пароль для входа без Telegram можно получить автоматически или задать самому.</small>
          <label class="inline"><input type="checkbox" v-model="manual" :disabled="busy" @change="clearCredentials">Задать логин и пароль самостоятельно</label>
        </template>
        <small v-else-if="!firstBook">Логин и пароль можно добавить позже в настройках.</small>
      </template>
      <p v-if="choice==='link'">Аккаунт Дренег · <strong>{{flow.login}}</strong></p>
      <small v-if="linking || choice==='register'">Владелец установки увидит твоё имя, @username и ID в Telegram.</small>
      <small v-if="choice==='recover'">Введи новый пароль и код из приложения. После смены пароля остальные сеансы завершатся.</small>
      <label v-if="choice==='connect'||(choice==='register'&&manual)" class="field">Логин
        <input v-model="login" name="username" autocomplete="username" autocapitalize="none" autocorrect="off" :spellcheck="false" required maxlength="64">
      </label>
      <div v-if="newPassword || linking" class="field">
        <label for="telegram-password">{{choice==='link'?'Текущий пароль':choice==='recover'?'Новый пароль':'Пароль'}}</label>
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
      <label v-if="linking" class="inline"><input type="checkbox" required v-model="agreed">Разрешить вход через этот Telegram и завершить остальные сеансы</label>
      <Notice :error="error"/>
      <button class="primary" type="submit" :disabled="busy||tooLong">{{busy?'Подожди…':action}}</button>
      <button class="soft" type="button" :disabled="busy" @click="leave">Отмена</button>
    </form>
  </template>
</template>

<style scoped>
code {white-space:pre-wrap;line-height:1.75;user-select:all}
.actions button {flex:1;min-height:44px;white-space:nowrap}
</style>
