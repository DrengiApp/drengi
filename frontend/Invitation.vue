<script setup lang="ts">
import {onUnmounted,ref} from 'vue'
import {api,type Person} from './model'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Icon from './Icon.vue'

const p=defineProps<{target?:Person;canInviteUser:boolean}>()
const emit=defineEmits<{close:[];updated:[]}>()
const hours=ref(1), profile=ref(''), busy=ref(false), error=ref(''), message=ref('')
const link=ref(''), expires=ref(''), input=ref<HTMLInputElement>()
const canRegister=ref<boolean>()
const commands='CommandEvent' in window
let clear=0
onUnmounted(()=>clearTimeout(clear))
async function create(){
  if(busy.value||link.value)return
  busy.value=true;error.value=''
  try{
    const result=await api('invite',{target:p.target?.id,profile:profile.value,hours:hours.value})
    canRegister.value=result.canRegister
    link.value=location.origin+'/#invite='+result.token
    expires.value=new Date(result.expires*1000).toLocaleString('ru')
    emit('updated')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function copy(){
  clearTimeout(clear)
  try{
    await navigator.clipboard.writeText(link.value)
    message.value='Ссылка скопирована'
    clear=window.setTimeout(()=>message.value='',3000)
  }catch{
    input.value?.focus();input.value?.select()
    message.value='Скопируй выделенную ссылку вручную.'
  }
}
</script>
<template>
  <Modal :title="link?'Приглашение готово':'Пригласить участника'" :busy="busy" @close="emit('close')">
    <p v-if="!(canRegister??canInviteUser) && !target?.linked" class="warn">Ссылка подойдёт только тем, у кого уже есть аккаунт на этой установке.</p>
    <template v-if="link">
      <p v-if="target||profile">Для профиля «{{target?.name||profile}}»</p>
      <div class="field">
        <label for="invitation-link">Одноразовая ссылка до {{expires}}</label>
        <input id="invitation-link" ref="input" :value="link" readonly autocomplete="off" spellcheck="false"
          @focus="input?.select()" @command="copy">
      </div>
      <button type="button" class="primary" v-bind="{command:'--copy',commandfor:'invitation-link'}" @click="!commands && copy()">
        <Icon name="copy"/>Скопировать ссылку
      </button>
      <p class="mint" role="status">{{message}}</p>
      <small>Показываем ссылку только сейчас. Если потеряешь, отзови её и создай новую.</small>
      <small v-if="link.startsWith('http://127.0.0.1:')">Локальная установка. Ссылка откроется на этом компьютере. Для проверки используй другой профиль браузера или приватное окно.</small>
      <button class="soft" @click="emit('close')">Готово</button>
    </template>
    <form v-else method="post" class="stack" @submit.prevent="create">
      <template v-if="target">
        <h3>{{target.name}}</h3>
        <p>{{target.linked?'Вернуть доступ сможет только прежний аккаунт этого участника.':'Приглашённый получит этот профиль с его именем, аватаром и авторством прошлых операций.'}}</p>
      </template>
      <label v-else class="field">Имя приглашённого
        <input name="profile" autocomplete="off" v-model.trim="profile" maxlength="80" placeholder="Например, Вася">
        <small>Оставь пустым, чтобы участник сам выбрал имя.</small>
      </label>
      <label class="field">Срок действия в часах
        <input type="number" name="hours" v-model.number="hours" inputmode="numeric" min="1" max="2147483647" step="1" required>
      </label>
      <p>Участник увидит все счета и сможет менять операции. Отправь ссылку лично.</p>
      <Notice :error="error"/>
      <button class="primary" :disabled="busy" type="submit">Создать ссылку</button>
    </form>
  </Modal>
</template>
