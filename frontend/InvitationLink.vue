<script setup lang="ts">
import {onMounted,onUnmounted,ref} from 'vue'
import Icon from './Icon.vue'

const props=defineProps<{invitation:({token:string}|{code:string})&{expires:number}}>()
const emit=defineEmits<{done:[]}>()
const link='code' in props.invitation?props.invitation.code:location.origin+'/#invite='+props.invitation.token
const expires=new Date(props.invitation.expires*1000).toLocaleString('ru')
const input=ref<HTMLInputElement>(),button=ref<HTMLButtonElement>(),message=ref('')
const commands='CommandEvent' in window
let clear=0
onMounted(()=>button.value?.focus())
onUnmounted(()=>clearTimeout(clear))
async function copy(){
  clearTimeout(clear)
  try{
    await navigator.clipboard.writeText(link)
    message.value='Ссылка скопирована'
    clear=window.setTimeout(()=>message.value='',3000)
  }catch{
    input.value?.focus();input.value?.select()
    message.value='Скопируй выделенную ссылку вручную.'
  }
}
</script>
<template>
  <div class="field">
    <label for="invitation-link"><slot>Одноразовая ссылка до {{expires}}</slot></label>
    <input id="invitation-link" ref="input" :value="link" readonly autocomplete="off" spellcheck="false"
      @focus="input?.select()" @command="copy">
  </div>
  <button ref="button" type="button" class="primary" v-bind="{command:'--copy',commandfor:'invitation-link'}" @click="!commands && copy()">
    <Icon name="copy"/>Скопировать ссылку
  </button>
  <p v-show="message" class="mint" role="status">{{message}}</p>
  <small>Показываем ссылку только сейчас. Если потеряешь, отзови её и создай новую.</small>
  <small v-if="link.startsWith('http://127.0.0.1:')">Локальная установка. Ссылка откроется на этом компьютере. Для проверки используй другой профиль браузера или приватное окно.</small>
  <button class="soft" type="button" @click="emit('done')">Готово</button>
</template>
