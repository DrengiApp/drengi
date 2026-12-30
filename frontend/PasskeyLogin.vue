<script setup lang="ts">
import {ref,watch} from 'vue'
import {account,passkeyMode,useSession} from './model'
import {passkey,supportsKeys} from './passkeys'
import Icon from './Icon.vue'
import Notice from './Notice.vue'

const props=defineProps<{autofill?:boolean}>()
const busy=defineModel<boolean>('busy',{required:true})
const emit=defineEmits<{done:[]}>()
const error=ref('')
async function signIn(signal?:AbortSignal){
  if(busy.value)return
  let submitting=false
  function submit(){submitting=true;busy.value=true;error.value=''}
  if(!signal)submit()
  try{
    const result=await passkey('login',{},signal,signal?submit:undefined)
    useSession(result)
    emit('done')
  }catch(e){
    if(submitting)error.value=(e as Error).message
  }finally{if(submitting)busy.value=false}
}
// Stop conditional UI before opening another authenticator dialog or submitting a password.
watch(()=>props.autofill && !account.value && !busy.value && passkeyMode.value!=='off',async(enabled,_,clean)=>{
  if(!enabled || !supportsKeys || !PublicKeyCredential.isConditionalMediationAvailable)return
  const controller=new AbortController()
  clean(()=>controller.abort())
  if(await PublicKeyCredential.isConditionalMediationAvailable().catch(()=>false) && !controller.signal.aborted)
    await signIn(controller.signal)
},{immediate:true,flush:'sync'})
</script>
<template>
  <template v-if="passkeyMode!=='off'">
    <button v-if="supportsKeys" class="soft" type="button" :disabled="busy" @click="signIn()"><Icon name="key"/>Войти с ключом</button>
    <small v-else>Для входа с ключом доступа обнови браузер.</small>
    <Notice :error="error"/>
  </template>
</template>
