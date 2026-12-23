<script setup lang="ts">
import {ref,watch} from 'vue'
import {account,api,Failure,useSession,type Person} from './model'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'

const props=defineProps<{person?:Person}>()
const emit=defineEmits<{done:[];cancel:[];credentials:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const draft=ref<{qr:string;secret:string}>()
const password=ref(''),otp=ref(''),error=ref(''),done=ref(false)
watch(()=>account.value?.otp,()=>{
  draft.value=undefined
  password.value=otp.value=error.value=''
})
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  const data={currentPassword:password.value,otp:otp.value||undefined}
  try{
    if(props.person){
      await api('resetMemberOtp',{...data,target:props.person.id,previous:props.person.name})
      emit('done')
    }else if(draft.value || account.value?.otp){
      useSession(draft.value?await api('otpEnable',{otp:otp.value}):await api('otpDisable',data))
      done.value=true
    }else{
      draft.value=await api('otpSetup',{currentPassword:password.value})
    }
    password.value=''
  }catch(e){
    if(e instanceof Failure && e.status===410)draft.value=undefined
    error.value=(e as Error).message
  }finally{otp.value='';busy.value=false}
}
</script>

<template>
  <template v-if="person && !account?.otp">
    <p>Для сброса сначала подключи одноразовые коды в своём аккаунте.</p>
    <button class="soft" @click="emit('cancel')">Назад</button>
  </template>
  <template v-else-if="!account?.login">
    <p>Сначала задай логин и пароль для своего аккаунта.</p>
    <button class="primary" @click="emit('credentials')">Задать логин и пароль</button>
  </template>
  <template v-else-if="done">
    <h3 class="flex mint" role="status"><Icon name="check"/>{{account.otp?'Одноразовые коды подключены':'Одноразовые коды отключены'}}</h3>
    <p>{{account.otp?'При следующем входе после пароля введи код из приложения.':'Для входа достаточно логина и пароля.'}} Остальные сеансы завершены.</p>
    <button class="primary" @click="emit('done')">Готово</button>
  </template>
  <form v-else class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
    <template v-if="draft">
      <p>Отсканируй QR-код в приложении для одноразовых кодов и введи шесть цифр.</p>
      <img class="qr" :src="draft.qr" alt="QR-код для настройки одноразовых кодов" width="240" height="240">
      <details class="manual">
        <summary>Ввести ключ вручную</summary>
        <code>{{draft.secret}}</code>
        <small>Выбери код по времени (TOTP), 6 цифр, 30 секунд, SHA-1.</small>
      </details>
      <small>На подключение есть 10 минут. Никому не передавай QR-код и ключ.</small>
    </template>
    <template v-else>
      <template v-if="person">
        <h3>Сбросить одноразовые коды?</h3>
        <p>Защита аккаунта «{{person.name}}» отключится во всех бюджетах. Все сеансы завершатся. Для входа будет достаточно логина и пароля.</p>
        <small>Убедись, что о сбросе просит сам участник. Введи свой пароль и код из своего приложения.</small>
      </template>
      <template v-else-if="account.otp">
        <h3 class="flex mint"><Icon name="shield"/>Двухфакторная защита включена</h3>
        <p>Чтобы отключить её для всех бюджетов, введи пароль и свежий код из приложения.</p>
        <small>Остальные сеансы завершатся. Для входа будет достаточно логина и пароля.</small>
      </template>
      <template v-else>
        <p>При входе после пароля понадобится код из приложения. Это защитит все твои бюджеты.</p>
        <small>Подтверди пароль, чтобы получить QR-код. После подключения остальные сеансы завершатся.</small>
      </template>
      <small v-if="!person && account.launcher">{{account.otp?'После отключения файл Drengi.html снова откроет аккаунт без пароля.':'После подключения файл Drengi.html будет открывать форму входа.'}}</small>
      <input type="hidden" name="username" autocomplete="username" :value="account.login">
      <label class="field">Текущий пароль
        <input v-model="password" type="password" name="current-password" autocomplete="current-password" required>
      </label>
    </template>
    <OtpField v-if="draft || account.otp" v-model="otp"/>
    <Notice :error="error"/>
    <button type="submit" :class="person||account.otp?'danger':'primary'" :disabled="busy">
      {{busy?'Подожди…':person?'Сбросить коды':account.otp?'Отключить коды':draft?'Подключить коды':'Показать QR-код'}}
    </button>
    <button v-if="person" type="button" class="soft" :disabled="busy" @click="emit('cancel')">Отмена</button>
  </form>
</template>

<style scoped>
.qr {align-self:center;width:min(240px,100%);height:auto;border-radius:12px}
.manual summary {color:var(--mint-text);font-size:.94rem}
.manual code {margin:10px 0 6px;user-select:all}
</style>
