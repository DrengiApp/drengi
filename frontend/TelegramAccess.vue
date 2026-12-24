<script setup lang="ts">
import {onMounted,ref,useId} from 'vue'
import {account,api,Failure,myZone,state,type TelegramAccess} from './model'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const busy=defineModel<boolean>('busy',{required:true})
const id=useId(),chat=ref<TelegramAccess|null>(),enabled=ref(false),error=ref(''),message=ref('')
const reauth=ref<{passwordOnly:boolean}>()
onMounted(async()=>{
  try{
    chat.value=(await api('telegramAccess')).chat
    enabled.value=!!chat.value?.enabled
  }catch(e){error.value=(e as Error).message}
})
async function save(){
  if(!chat.value||busy.value)return
  reauth.value=undefined
  busy.value=true
  error.value=message.value=''
  try{
    chat.value=(await api('saveTelegramAccess',{version:chat.value.version,enabled:enabled.value})).chat
    message.value=chat.value.enabled?'Доступ разрешён':'Доступ отозван'
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
</script>

<template>
  <form v-if="chat" class="stack" :aria-labelledby="id+'title'" method="post" @submit.prevent="save">
    <h3 :id="id+'title'">Личный чат с @{{chat.username}}</h3>
    <small v-if="!chat.linked">{{account?.telegram?'Чтобы разрешить доступ, выйди и войди через Telegram с этим ботом.':'Сначала подключи Telegram в «Мой аккаунт» и войди через него на сайт.'}}</small>
    <template v-else>
      <label class="inline" :for="id">
        <input :id="id" v-model="enabled" name="telegramAccess" type="checkbox" :disabled="busy"
          :aria-describedby="id+'hint'" @change="message=error=''">
        Разрешить управление бюджетом «{{state?.book.name}}» через Telegram
      </label>
      <small :id="id+'hint'">Бот сможет создавать и исправлять операции от твоего имени. Telegram увидит данные формы и справочников. В чате не потребуется пароль или одноразовый код.</small>
      <button v-if="enabled!==chat.enabled" type="submit" class="primary" :disabled="busy">{{enabled?'Разрешить доступ':'Отключить доступ'}}</button>
      <small v-else-if="chat.enabled">
        <a class="mint" :href="'https://t.me/'+chat.username" target="_blank" rel="noopener noreferrer">Открыть чат</a>
        и отправить /start. Часовой пояс бота · {{myZone==='device'?chat.zone:myZone}}
      </small>
      <small v-if="message" class="mint" role="status">{{message}}</small>
    </template>
  </form>
  <Notice :error="error"/>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="save" @cancel="reauth=undefined">
    Подтверди доступ к бюджету «{{state?.book.name}}» в личном чате с @{{chat?.username}}.
  </Reauthenticate>
</template>

<style scoped>
form {gap:8px;overflow-wrap:anywhere}
label {min-height:48px}
a {text-decoration:underline}
</style>
