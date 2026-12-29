<script setup lang="ts">
import {onMounted,ref,useId} from 'vue'
import {account,api,Failure,myZone,savePreferences,startTelegram,state,type TelegramAccess} from './model'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const emit=defineEmits<{credentials:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const id=useId(),chat=ref<TelegramAccess|null>(),enabled=ref(false),ai=ref(false),error=ref(''),message=ref('')
const reauth=ref<{passwordOnly:boolean}>()
onMounted(async()=>{
  try{
    chat.value=(await api('telegramAccess')).chat
    enabled.value=!!chat.value?.enabled
    ai.value=!!chat.value?.ai
  }catch(e){error.value=(e as Error).message}
})
async function connect(){
  if(busy.value)return
  if(!account.value?.login&&!account.value?.telegram)return emit('credentials')
  busy.value=true
  error.value=''
  try{
    await savePreferences()
    await startTelegram('link','preferences')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function save(){
  if(!chat.value||busy.value)return
  reauth.value=undefined
  busy.value=true
  error.value=message.value=''
  try{
    chat.value=(await api('saveTelegramAccess',{version:chat.value.version,enabled:enabled.value,
      provider:ai.value?chat.value.provider:null})).chat
    ai.value=chat.value.ai
    message.value=chat.value.enabled?'Настройки доступа сохранены':'Доступ отозван'
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
</script>

<template>
  <form v-if="chat" class="stack" :aria-labelledby="id+'title'" method="post" @submit.prevent="save">
    <h3 class="inline" :id="id+'title'"><Icon class="mint" name="send"/><span>Личный чат с
      <a class="mint" :href="'https://t.me/'+chat.username" target="_blank" rel="noopener noreferrer">@{{chat.username}}</a></span></h3>
    <template v-if="!chat.linked">
      <p v-if="!account?.login && !account?.telegram">Для подключения Telegram нужны логин и пароль Дренег.</p>
      <p v-else-if="account?.telegram">Telegram подключён. Подтверди свой аккаунт для этого бота, чтобы открыть настройки доступа.</p>
      <p v-else>Telegram ещё не подключён. После подключения ты сам решишь, открыть ли боту доступ к этому бюджету.</p>
      <button class="primary" type="button" :disabled="busy" @click="connect">{{account?.telegram?'Подтвердить Telegram':!account?.login?'Задать логин и пароль':'Подключить Telegram'}}</button>
    </template>
    <template v-else>
      <p v-if="chat.contact==='blocked'" class="warn">Бот заблокирован. Разблокируй его в Telegram.</p>
      <p v-else-if="chat.enabled" class="mint">Доступ к бюджету разрешён</p>
      <p v-else>Бот тебя узнаёт. Доступ к бюджету выключен.</p>
      <label class="inline" :for="id">
        <input :id="id" v-model="enabled" name="telegramAccess" type="checkbox" :disabled="busy"
          :aria-describedby="id+'hint'" @change="message=error=''">
        Разрешить управление бюджетом «{{state?.book.name}}» через Telegram
      </label>
      <small :id="id+'hint'">Бот сможет создавать операции от твоего имени. Записи из чата можно будет исправлять и удалять. Telegram увидит данные формы и справочников.</small>
      <template v-if="enabled && chat.provider">
        <label class="inline" :for="id+'ai'">
          <input :id="id+'ai'" v-model="ai" name="telegramAi" type="checkbox" :disabled="busy || (!chat.available && !ai)"
            :aria-describedby="id+'provider'" @change="message=error=''">
          Разрешить нейросети разбирать текст и голос из Telegram
        </label>
        <small :id="id+'provider'">Сервис {{chat.base}} получит сообщения, поля текущей формы и названия счетов, валют, категорий и источников. Для поиска по небольшому списку тегов он также может получить их названия. Кнопки работают без нейросети.{{chat.available?'':' Подключение сейчас выключено.'}}</small>
      </template>
      <button v-if="enabled!==chat.enabled || ai!==chat.ai" type="submit" class="primary" :disabled="busy">{{!enabled?'Отключить доступ':chat.enabled?'Сохранить доступ':'Разрешить доступ'}}</button>
      <small v-else-if="chat.enabled"><span v-if="chat.contact!=='started'">Отправь боту /start. </span>Часовой пояс бота · {{myZone==='device'?chat.zone:myZone}}</small>
      <small v-if="message" class="mint" role="status">{{message}}</small>
    </template>
  </form>
  <Notice :error="error"/>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="save" @cancel="reauth=undefined">
    Подтверди доступ к бюджету «{{state?.book.name}}» в личном чате с @{{chat?.username}}.
  </Reauthenticate>
</template>

<style scoped>
form {gap:10px;padding:14px;border:1px solid var(--edge);border-radius:14px;background:var(--well);overflow-wrap:anywhere}
form p {font-size:.94rem}
a {text-decoration:underline;text-underline-offset:3px}
button {min-height:44px;text-align:center}
label {min-height:48px}
</style>
