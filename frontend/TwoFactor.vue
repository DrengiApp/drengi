<script setup lang="ts">
import {ref,watch} from 'vue'
import {account,api,Failure,telegramLogin,useSession,type Person} from './model'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'
import Reauthenticate from './Reauthenticate.vue'
import RecoveryCodes from './RecoveryCodes.vue'

const props=defineProps<{person?:Person}>()
const emit=defineEmits<{done:[];cancel:[];credentials:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const draft=ref<Awaited<ReturnType<typeof api<'otpSetup'>>>>()
const apple=/Macintosh|iPhone|iPad|iPod/.test(navigator.userAgent)
const manual=ref<HTMLDetailsElement>(),key=ref<HTMLElement>(),copyMessage=ref('')
async function copyKey(){
  const setup=draft.value
  if(!setup)return
  try{
    await navigator.clipboard.writeText(setup.secret)
    if(draft.value===setup)copyMessage.value='Ключ скопирован'
  }catch{
    if(draft.value!==setup || !manual.value || !key.value)return
    manual.value.open=true
    key.value.focus()
    window.getSelection()?.selectAllChildren(key.value)
    copyMessage.value='Скопируй выделенный ключ вручную.'
  }
}
const password=ref(''),otp=ref(''),error=ref('')
const action=ref<'disable'|'regenerate'>()
const reauth=ref<{appOnly:boolean;passwordOnly:boolean}>()
const telegram=ref(false)
const codes=ref<string[]>()
const disabled=ref(false)
function cancel(){
  password.value=otp.value=error.value=''
  action.value=undefined
  reauth.value=undefined
}
watch(()=>account.value?.otp,()=>{
  draft.value=undefined
  codes.value=undefined
  disabled.value=false
  cancel()
},{flush:'sync'})
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    if(props.person){
      await api('resetMemberOtp',{target:props.person.id,previous:props.person.name})
      emit('done')
    }else if(draft.value || action.value==='regenerate'){
      const result=draft.value?await api('otpEnable',{otp:otp.value}):await api('otpRegenerate')
      useSession(result)
      codes.value=result.recoveryCodes
    }else if(action.value==='disable'){
      useSession(await api('otpDisable'))
      disabled.value=true
    }else{
      copyMessage.value=''
      draft.value=await api('otpSetup',account.value?.passkey ? {recent:true}:telegram.value || !account.value?.login ? {telegram:true}:{currentPassword:password.value})
    }
    password.value=''
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth'){
      reauth.value={appOnly:e.extras.appOnly!==false,passwordOnly:!!e.extras.passwordOnly}
      return
    }
    if(e instanceof Failure && e.status===410)draft.value=undefined
    error.value=(e as Error).message
  }finally{otp.value='';busy.value=false}
}
</script>

<template>
  <template v-if="person && !account?.otp && !account?.passkey">
    <p>Для сброса сначала подключи одноразовые коды или ключ доступа в своём аккаунте.</p>
    <button class="soft" @click="emit('cancel')">Назад</button>
  </template>
  <template v-else-if="!account || (!account.login && !account.telegram && !account.passkey)">
    <p>Сначала задай логин и пароль для своего аккаунта.</p>
    <button class="primary" @click="emit('credentials')">Задать логин и пароль</button>
  </template>
  <template v-else-if="codes">
    <h3 class="flex mint" role="status"><Icon name="check"/>{{action==='regenerate'?'Новый набор готов':'Одноразовые коды подключены'}}</h3>
    <small v-if="action==='regenerate'">Предыдущие резервные коды больше не работают.</small>
    <small v-else>При входе по паролю или через Telegram понадобится код. Остальные сеансы завершены.</small>
    <RecoveryCodes :codes="codes"/>
    <button class="primary" @click="emit('done')">Готово</button>
  </template>
  <template v-else-if="disabled">
    <h3 class="flex mint" role="status"><Icon name="check"/>Одноразовые коды отключены</h3>
    <p>Для входа больше не нужен одноразовый код. Остальные сеансы завершены.</p>
    <button class="primary" @click="emit('done')">Готово</button>
  </template>
  <template v-else-if="!person && account.otp && !action">
    <h3 class="flex mint"><Icon name="shield"/>Двухфакторная защита включена</h3>
    <section class="stack recovery">
      <div class="between wrap">
        <h3>Резервные коды</h3>
        <small :class="{warn:account.recoveryLeft<2}">Осталось {{account.recoveryLeft}} из 10</small>
      </div>
      <small v-if="account.recoveryLeft">Если потеряешь телефон, используй при входе один из сохранённых кодов.</small>
      <small v-else>Резервных кодов нет. Создай и сохрани новый набор на случай потери телефона.</small>
      <button class="soft" @click="action='regenerate'">{{account.recoveryLeft?'Заменить резервные коды':'Создать резервные коды'}}</button>
    </section>
    <button class="link negative" @click="action='disable'">Отключить двухфакторную защиту</button>
  </template>
  <form v-else id="auth-two-factor" class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
    <input v-if="!account.otp && account.login" type="hidden" name="username" autocomplete="username" :value="account.login">
    <template v-if="draft">
      <p>Отсканируй QR-код или добавь ключ в приложение на этом устройстве.</p>
      <img class="qr" :src="draft.qr" alt="QR-код для настройки одноразовых кодов" width="240" height="240">
      <div class="stack setup-key">
        <a v-if="apple" class="soft" :href="'apple-'+draft.uri" rel="noreferrer">Добавить в «Пароли» Apple</a>
        <button type="button" class="soft" @click="copyKey"><Icon name="copy"/>Скопировать ключ</button>
        <small v-if="copyMessage" role="status" class="mint">{{copyMessage}}</small>
        <details ref="manual" class="manual">
          <summary>Ввести ключ вручную</summary>
          <code ref="key" tabindex="0" translate="no">{{draft.secret}}</code>
          <small>Выбери код по времени (TOTP), 6 цифр, 30 секунд, SHA-1.</small>
        </details>
      </div>
      <small>На подключение есть 10 минут. Никому не передавай QR-код и ключ.</small>
    </template>
    <template v-else>
      <template v-if="person">
        <h3>Сбросить одноразовые коды?</h3>
        <p>Защита аккаунта «{{person.name}}» отключится во всех бюджетах. Резервные коды перестанут работать, все сеансы завершатся.</p>
        <small>Убедись, что о сбросе просит сам участник.</small>
      </template>
      <template v-else-if="action==='regenerate'">
        <h3>Создать 10 новых резервных кодов?</h3>
        <p v-if="account.recoveryLeft">Все прежние резервные коды сразу перестанут работать.</p>
        <small>Приложение с одноразовыми кодами останется подключённым.</small>
      </template>
      <template v-else-if="action==='disable'">
        <h3>Отключить защиту для всех бюджетов?</h3>
        <small>Резервные коды перестанут работать, остальные сеансы завершатся. Для входа больше не понадобится одноразовый код.</small>
      </template>
      <template v-else>
        <p>После входа по паролю или через Telegram понадобится код из приложения. {{account.passkey?'При входе с ключом доступа достаточно проверки на устройстве.':'Это защитит все твои бюджеты.'}}</p>
        <small>Подтверди вход, чтобы получить QR-код. После подключения остальные сеансы завершатся.</small>
      </template>
      <small v-if="!person && account.launcher && action!=='regenerate'">{{account.otp?'После отключения файл Drengi.html снова откроет аккаунт без пароля.':'После подключения файл Drengi.html будет открывать форму входа.'}}</small>
      <template v-if="!account.otp && account.login && !account.passkey">
        <label v-if="account.telegram && telegramLogin" class="inline"><input type="checkbox" v-model="telegram" @change="password=''">Подтвердить через Telegram</label>
        <label v-if="!telegram" class="field">Текущий пароль
          <input v-model="password" type="password" name="current-password" autocomplete="current-password" required>
        </label>
      </template>
    </template>
    <OtpField v-if="draft" v-model="otp"/>
    <Notice :error="error"/>
    <button type="submit" :class="person||action==='disable'?'danger':'primary'" :disabled="busy">
      {{busy?'Подожди…':person?'Сбросить коды':action==='regenerate'?'Создать новые коды':action==='disable'?'Отключить коды':draft?'Подключить коды':'Показать QR-код'}}
    </button>
    <button v-if="person||action" type="button" class="soft" :disabled="busy" @click="person?emit('cancel'):cancel()">Отмена</button>
  </form>
  <Reauthenticate v-if="reauth" :app-only="reauth.appOnly" :password-only="reauth.passwordOnly" @cancel="reauth=undefined" @verified="reauth=undefined;submit()">
    <template v-if="person">Подтверди вход, чтобы сбросить коды участника «{{person.name}}».</template>
    <template v-else-if="!account?.otp">Подтверди подключение приложения с одноразовыми кодами.</template>
    <template v-else-if="action==='regenerate'">Подтверди вход, чтобы создать новые резервные коды.</template>
    <template v-else>Подтверди вход, чтобы отключить двухфакторную защиту.</template>
  </Reauthenticate>
</template>

<style scoped>
.qr {align-self:center;width:min(240px,100%);height:auto;border-radius:12px}
.setup-key {gap:8px}
.setup-key .soft {min-height:44px;text-align:center}
.manual summary {color:var(--mint-text);font-size:.94rem}
.manual code {margin:10px 0 6px;user-select:all}
.recovery {padding:14px;background:var(--layer);border-radius:12px;gap:10px}
</style>
