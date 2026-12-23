<script setup lang="ts">
import {ref} from 'vue'
import {account,api,Failure,useSession} from './model'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'

const props=defineProps<{appOnly:boolean;passwordOnly?:boolean}>()
const emit=defineEmits<{verified:[];cancel:[]}>()
const password=ref(''),otp=ref(''),busy=ref(false),error=ref('')
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    useSession(await api('reauthenticate',{currentPassword:password.value,otp:otp.value||undefined,
      appOnly:props.appOnly,passwordOnly:props.passwordOnly}))
    password.value=''
    emit('verified')
  }catch(e){
    if(e instanceof Failure && e.extras.step==='passwordReset')password.value=''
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
      <input type="hidden" name="username" autocomplete="username" :value="account?.login">
      <label class="field">Текущий пароль
        <input v-model="password" type="password" name="current-password" autocomplete="current-password" required autofocus :enterkeyhint="passwordOnly?'done':'next'">
      </label>
      <OtpField v-if="!passwordOnly" v-model="otp" :allow-recovery="!appOnly && !!account?.recoveryLeft"/>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">{{busy?'Подожди…':'Подтвердить вход'}}</button>
      <button type="button" class="soft" :disabled="busy" @click="emit('cancel')">Отмена</button>
    </form>
  </Modal>
</template>
