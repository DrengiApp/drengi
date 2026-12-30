<script setup lang="ts">
import {computed,onBeforeUnmount,ref} from 'vue'
import {account,api,Failure,telegramConfirmation,telegramLogin,useSession} from './model'
import Icon from './Icon.vue'
import {passkey,supportsKeys} from './passkeys'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'

const props=defineProps<{appOnly:boolean;passwordOnly?:boolean}>()
const keyOnly=computed(()=>account.value?.passkey && !account.value.otp && !props.passwordOnly)
const emit=defineEmits<{verified:[];cancel:[]}>()
const password=ref(''),otp=ref(''),busy=ref(false),error=ref('')
const attempt=ref(''),blocked=ref(''),ready=ref(false)
let channel:BroadcastChannel|undefined
function reset(){
  channel?.close()
  ready.value=false
  attempt.value=blocked.value=password.value=otp.value=error.value=''
}
onBeforeUnmount(reset)
async function useKey(){
  if(busy.value)return
  reset()
  busy.value=true
  try{
    const session=await passkey('reauth')
    if(!session.user || session.user.id!==account.value?.id)throw new Failure('Аккаунт изменился.')
    useSession(session)
    emit('verified')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function telegram(){
  if(busy.value)return
  reset()
  busy.value=true
  const tab=window.open('about:blank','_blank')
  if(tab)tab.opener=null
  try{
    const {url}=await api('telegramStart',{intent:'reauth'})
    attempt.value=new URL(url).searchParams.get('state')!
    channel=telegramConfirmation(attempt.value)
    channel.onmessage=event=>{
      if(event.data==='ready'){ready.value=true;blocked.value=error.value=''}
    }
    if(tab)tab.location.replace(url)
    else blocked.value=url
  }catch(e){
    tab?.close()
    error.value=(e as Error).message
  }finally{busy.value=false}
}
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    const proof={otp:otp.value||undefined,appOnly:props.appOnly}
    if(attempt.value){
      const result=await api('telegramComplete',{...proof,state:attempt.value,choice:'reauth'})
      if(!result.session?.user || result.session.user.id!==account.value?.id)throw new Failure('Аккаунт изменился.')
      useSession(result.session)
    }else{
      useSession(await api('reauthenticate',{...proof,currentPassword:password.value,passwordOnly:props.passwordOnly}))
    }
    password.value=''
    emit('verified')
  }catch(e){
    if(e instanceof Failure && (e.status===410||e.extras.step==='passwordReset'))reset()
    error.value=(e as Error).message
  }
  finally{otp.value='';busy.value=false}
}
</script>

<template>
  <Modal title="Обновление авторизации" :busy="busy" @close="emit('cancel')">
    <form id="auth-reauthenticate" class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
      <p class="note"><slot/></p>
      <small>Подтверждение действует 10 минут в этом сеансе.</small>
      <template v-if="attempt">
        <p v-if="ready" role="status" class="mint">Telegram подтверждён</p>
        <a v-else-if="blocked" class="primary" :href="blocked" target="_blank" rel="noopener noreferrer">Открыть Telegram</a>
        <p v-else role="status">Подтверди свой аккаунт в новой вкладке и вернись сюда.</p>
        <button type="button" class="link" :disabled="busy" @click="reset">Начать заново</button>
      </template>
      <template v-else>
        <button v-if="account?.passkey && supportsKeys" type="button" class="soft" :disabled="busy" @click="useKey">
          <Icon name="key"/>Подтвердить ключом
        </button>
        <small v-else-if="account?.passkey" class="warn">Для подтверждения ключом обнови браузер.</small>
        <button v-if="!keyOnly && account?.telegram && telegramLogin" type="button" :class="account.login?'soft':'primary'" :disabled="busy" @click="telegram">
          <Icon name="send"/>Подтвердить через Telegram
        </button>
        <p v-else-if="!account?.login && !account?.passkey" class="warn">Вход через Telegram выключен. Обратись к владельцу установки.</p>
        <template v-if="!keyOnly && account?.login">
          <input type="hidden" name="username" autocomplete="username" :value="account.login">
          <label class="field">Текущий пароль
            <input v-model="password" type="password" name="current-password" autocomplete="current-password" required autofocus :enterkeyhint="passwordOnly?'done':'next'">
          </label>
        </template>
      </template>
      <OtpField v-if="!keyOnly && !passwordOnly && (attempt || account?.login)" v-model="otp" :allow-recovery="!appOnly && !!account?.recoveryLeft"/>
      <Notice :error="error"/>
      <button v-if="!keyOnly && (attempt || account?.login)" type="submit" class="primary" :disabled="busy">{{busy?'Подожди…':'Подтвердить вход'}}</button>
      <button type="button" class="soft" :disabled="busy" @click="emit('cancel')">Отмена</button>
    </form>
  </Modal>
</template>
