<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,api,Failure,firstBookFields,inviteToken,offerFirstBook,passkeyMode,openNewAccount,passwordRules,useSession,type InviteInfo} from './model'
import FirstBook from './FirstBook.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'
import Reauthenticate from './Reauthenticate.vue'

const p=defineProps<{mode:'signIn'|'register'|'signup'|'credentials'|'setup';invite?:InviteInfo}>()
const emit=defineEmits<{done:[];busy:[value:boolean];prepare:[data:{login:string;password:string}]}>()
const signup=p.mode==='register'
const firstBook=computed(()=>p.mode==='signup' && inviteToken===null && offerFirstBook.value)
const budget=ref(firstBookFields())
const editing=p.mode==='credentials'
const current=editing&&!!account.value?.login
const login=ref(editing?account.value?.login||'':'')
const password=ref(''), previous=ref(''), profile=ref(p.invite?.profile||'')
const visible=ref(false), busy=ref(false), error=ref('')
const challenge=ref(false),otp=ref('')
const reauth=ref<{passwordOnly:boolean}>()
const newPassword=editing||signup||p.mode==='signup'||p.mode==='setup'
const field=newPassword?'new-password':'current-password'
const loginPattern='[\\p{L}\\p{N}][\\p{L}\\p{N}._\\-]{0,63}'
const tooLong=(s:string)=>s.length>256&&[...s].length>256
const longPassword=computed(()=>tooLong(password.value))
const longPrevious=computed(()=>tooLong(previous.value))
const limitMessage='Пароль слишком длинный. Максимум 256 символов.'
async function submit(){
  if(busy.value||longPassword.value||longPrevious.value)return
  const data={login:login.value,password:password.value}
  if(p.mode==='setup'){
    visible.value=false
    emit('prepare',data)
    return
  }
  busy.value=true;emit('busy',true);error.value=''
  reauth.value=undefined
  try{
    if(signup){
      const result=await api('register',{...data,token:inviteToken,profile:profile.value})
      openNewAccount(result.book)
    }else if(p.mode==='signup'){
      const result=await api('signup',{...data,token:inviteToken??undefined,firstBook:firstBook.value?budget.value:undefined})
      openNewAccount(result.books[0]?.book)
    }else{
      useSession(editing?await api('credentials',{...data,currentPassword:previous.value,otp:otp.value||undefined}):
        await api('signIn',{...data,otp:otp.value||undefined}))
      password.value=previous.value=otp.value=''
      emit('done')
    }
  }catch(e){
    otp.value=''
    if(editing && e instanceof Failure && e.extras.step==='reauth'){
      visible.value=false
      reauth.value={passwordOnly:!!e.extras.passwordOnly}
    }else if(p.mode==='signIn' && e instanceof Failure && e.extras.step==='otp'){
      challenge.value=true;visible.value=false
    }else{
      if(e instanceof Failure && e.extras.step==='passwordReset'){
        challenge.value=visible.value=false
        password.value=previous.value=''
      }
      error.value=(e as Error).message
    }
  }
  finally{busy.value=false;emit('busy',false)}
}
</script>
<template>
  <form :id="'auth-'+mode" class="stack credentials" method="post" :aria-busy="busy" @submit.prevent="submit">
    <slot/>
    <div v-if="signup && !invite?.assigned" class="field">
      <label for="join-name">Имя в этом бюджете</label>
      <input id="join-name" name="profile" v-model="profile" autocomplete="nickname" required maxlength="80">
    </div>
    <template v-if="challenge">
      <input type="hidden" name="username" autocomplete="username" :value="login">
      <p>Введи код для входа в аккаунт <strong>{{login}}</strong>.</p>
    </template>
    <div v-else class="field">
      <label for="username">Логин</label>
      <small v-if="newPassword" id="login-help">Начни с буквы или цифры. Дальше можно добавить точку, дефис и подчёркивание.</small>
      <input type="text" id="username" name="username" v-model="login" required :autocomplete="mode==='signIn' && passkeyMode!=='off'?'username webauthn':'username'" autocapitalize="none"
        :pattern="newPassword?loginPattern:undefined"
        :spellcheck="false" autocorrect="off" enterkeyhint="next" maxlength="64" :aria-describedby="newPassword?'login-help':undefined">
    </div>
    <div v-if="current" class="field">
      <label for="current-password">Текущий пароль</label>
      <input id="current-password" name="current-password" type="password" v-model="previous" required autocomplete="current-password"
        :aria-invalid="longPrevious||undefined" :aria-describedby="longPrevious?'current-error':undefined">
      <small v-if="longPrevious" id="current-error" class="warn" role="alert">{{limitMessage}}</small>
    </div>
    <div v-if="!challenge" class="field">
      <label :for="field">{{editing?'Новый пароль':'Пароль'}}</label>
      <small v-if="newPassword" id="pass-help">Минимум 15 символов. Можно использовать фразу с пробелами.</small>
      <div class="password-field">
        <input :id="field" :name="field" v-model="password" :type="visible?'text':'password'" required :autocomplete="field"
          :passwordrules="newPassword?passwordRules:undefined"
          :minlength="newPassword?15:undefined" :pattern="newPassword?'(?=.*\\S).{15,}':undefined"
          :aria-invalid="longPassword||undefined" :aria-describedby="longPassword?'pass-error':newPassword?'pass-help':undefined"
          :spellcheck="false" autocorrect="off" autocapitalize="none" :enterkeyhint="mode==='setup'?'next':'done'">
        <button type="button" class="iconbtn" :aria-label="visible?'Скрыть пароль':'Показать пароль'" :aria-pressed="visible" @click="visible=!visible">
          <Icon :name="visible?'mask':'eye'"/>
        </button>
      </div>
      <small v-if="longPassword" id="pass-error" class="warn" role="alert">{{limitMessage}}</small>
    </div>
    <FirstBook v-if="firstBook" v-model="budget" :busy="busy"/>
    <OtpField v-if="challenge || (current && account?.otp)" v-model="otp" :focus="challenge" :allow-recovery="challenge||!!account?.recoveryLeft"/>
    <small v-if="challenge">Если нет доступа к приложению и резервных кодов, обратись к администратору бюджета или установки.</small>
    <small v-if="editing">После сохранения остальные сеансы этого аккаунта завершатся.</small>
    <Notice :error="error"/>
    <button type="submit" class="primary" :disabled="busy||longPassword||longPrevious">
      {{busy?'Подожди…':mode==='setup'?'Настроить бюджет':signup?'Создать аккаунт и присоединиться':firstBook?'Создать аккаунт и бюджет':p.mode==='signup'?'Создать аккаунт':editing?'Сохранить логин и пароль':'Войти'}}
    </button>
    <button v-if="challenge" type="button" class="link" :disabled="busy" @click="challenge=false;otp=password=error=''">Вернуться к логину и паролю</button>
  </form>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="submit" @cancel="reauth=undefined">
    Подтверди добавление логина и пароля для входа без Telegram.
  </Reauthenticate>
</template>
