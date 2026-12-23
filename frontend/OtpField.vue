<script setup lang="ts">
import {onMounted,ref} from 'vue'

const code=defineModel<string>({required:true})
const props=defineProps<{focus?:boolean}>()
const field=ref<HTMLInputElement>()
onMounted(()=>{if(props.focus)field.value?.focus()})
function paste(event:ClipboardEvent){
  const value=event.clipboardData?.getData('text').replace(/\s/g,'')
  if(value && /^\d{6}$/.test(value)){
    event.preventDefault()
    code.value=value
  }
}
</script>

<template>
  <label class="field">Одноразовый код
    <input ref="field" v-model="code" name="otp" type="text" inputmode="numeric" autocomplete="one-time-code"
      required pattern="[0-9]{6}" maxlength="6" placeholder="6 цифр из приложения" enterkeyhint="done" @paste="paste">
  </label>
</template>

<style scoped>
input:not(:placeholder-shown) {letter-spacing:.28em;font-variant-numeric:tabular-nums}
</style>
