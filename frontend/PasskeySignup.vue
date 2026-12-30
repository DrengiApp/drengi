<script setup lang="ts">
import {computed,ref} from 'vue'
import {firstBookFields,inviteToken,offerFirstBook,openNewAccount,type InviteInfo} from './model'
import {passkey} from './passkeys'
import FirstBook from './FirstBook.vue'
import Notice from './Notice.vue'

const props=defineProps<{invite?:InviteInfo}>()
const busy=defineModel<boolean>('busy',{required:true})
const emit=defineEmits<{cancel:[]}>()
const first=computed(()=>inviteToken===null && offerFirstBook.value)
const budget=ref(firstBookFields()),profile=ref(props.invite?.profile||'')
const name=ref('Первый ключ'),error=ref('')
async function submit(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    const result=await passkey('signup',{name:name.value,token:inviteToken??undefined,
      profile:profile.value,firstBook:first.value?budget.value:undefined})
    openNewAccount(result.book)
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <form id="auth-passkey" class="stack" method="post" :aria-busy="busy" @submit.prevent="submit">
    <label v-if="invite && !invite.assigned" class="field">Имя в этом бюджете
      <input name="profile" v-model="profile" autocomplete="nickname" required pattern=".*\S.*" maxlength="80">
    </label>
    <FirstBook v-if="first" v-model="budget" :busy="busy"/>
    <label class="field">Название ключа
      <input name="passkey-name" v-model="name" maxlength="80" pattern=".*\S.*" autocomplete="off" required>
    </label>
    <small>Выбери хранилище и подтверди создание ключа на устройстве. После входа добавь запасной ключ или пароль в «Мой аккаунт».</small>
    <Notice :error="error"/>
    <button type="submit" class="primary" :disabled="busy">{{busy?'Подожди…':invite?'Создать аккаунт и присоединиться':first?'Создать аккаунт и бюджет':'Создать аккаунт'}}</button>
    <button type="button" class="soft" :disabled="busy" @click="emit('cancel')">Назад</button>
  </form>
</template>
