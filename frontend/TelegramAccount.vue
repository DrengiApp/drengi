<script setup lang="ts">
import {computed,ref} from 'vue'
import {account,api,startTelegram,telegramLabel,telegramLogin,telegramRequired,useSession} from './model'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import OtpField from './OtpField.vue'

const emit=defineEmits<{done:[];credentials:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const password=ref(''),otp=ref(''),error=ref('')
const profile=computed(()=>account.value?.telegramProfile && telegramLabel(account.value.telegramProfile))
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    if(!account.value?.telegram)await startTelegram('link')
    else{
      useSession(await api('telegramUnlink',{currentPassword:password.value,otp:otp.value||undefined}))
      emit('done')
    }
  }catch(e){error.value=(e as Error).message}
  finally{password.value=otp.value='';busy.value=false}
}
</script>

<template>
  <p>Один вход для всех твоих бюджетов. Подключение не даёт боту доступа к операциям.</p>
  <small v-if="!telegramLogin" class="warn">Владелец установки выключил вход через Telegram. {{account?.passkey?'Для входа используй ключ доступа.':account?.login?'Для входа используй логин и пароль.':'Сохрани этот сеанс и обратись к владельцу.'}}</small>
  <p v-if="profile" class="note">Подключён Telegram · <bdi>{{profile}}</bdi></p>
  <template v-if="telegramRequired && account?.telegram">
    <p>На этой установке Telegram остаётся привязанным к аккаунту.</p>
    <button v-if="!account.login" class="primary" @click="emit('credentials')">Задать логин и пароль</button>
  </template>
  <template v-else-if="!account?.login">
    <p v-if="account?.telegram">{{account.passkey?'Вход с ключом сохранится.':'Это твой единственный способ входа.'}} Чтобы отключить Telegram, сначала добавь логин и пароль.</p>
    <p v-else>Сначала задай логин и пароль для своего аккаунта.</p>
    <button class="primary" @click="emit('credentials')">Задать логин и пароль</button>
  </template>
  <form v-else id="auth-telegram-account" class="stack" method="post" @submit.prevent="submit">
    <template v-if="account.telegram">
      <small v-if="!profile && telegramLogin">Чтобы обновить данные профиля, войди через Telegram.</small>
      <p>После отключения останется вход по логину <strong>{{account.login}}</strong> и паролю. Остальные сеансы завершатся.</p>
      <input type="hidden" name="username" autocomplete="username" :value="account.login">
      <label class="field">Текущий пароль
        <input v-model="password" type="password" name="current-password" autocomplete="current-password" required>
      </label>
      <OtpField v-if="account.otp" v-model="otp"/>
      <button class="danger" :disabled="busy">Отключить Telegram</button>
    </template>
    <template v-else-if="telegramLogin">
      <small v-if="telegramRequired">После подключения изменить привязку Telegram будет нельзя.</small>
      <p>Подтверди свой аккаунт в Telegram. После возвращения введи пароль Дренег{{account.otp?' и код приложения':''}}.</p>
      <button class="primary" :disabled="busy"><Icon name="send"/>Подключить Telegram</button>
    </template>
    <Notice :error="error"/>
  </form>
</template>
