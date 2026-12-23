<script setup lang="ts">
import {nextTick,onMounted,ref} from 'vue'

const code=defineModel<string>({required:true})
const props=defineProps<{focus?:boolean;allowRecovery?:boolean}>()
const field=ref<HTMLInputElement>()
const backup=ref(false)
onMounted(()=>{if(props.focus)field.value?.focus()})
function switchMode(){
  code.value=''
  backup.value=!backup.value
  nextTick(()=>field.value?.focus())
}
function paste(event:ClipboardEvent){
  const value=event.clipboardData?.getData('text').replace(/\s/g,'')
  if(!value)return
  if(props.allowRecovery && /^[A-Z2-9]{24}$/i.test(value.replaceAll('-',''))){
    event.preventDefault()
    backup.value=true
    code.value=value
    nextTick(()=>field.value?.focus())
  }else if(!backup.value && /^\d{6}$/.test(value)){
    event.preventDefault()
    code.value=value
  }
}
</script>

<template>
  <div class="field">
    <label class="field">{{backup?'Резервный код':'Одноразовый код'}}
      <input :key="String(backup)" ref="field" v-model="code" :name="backup?'recovery-code':'otp'" type="text"
        :inputmode="backup?'text':'numeric'" :autocomplete="backup?'off':'one-time-code'"
        :data-1p-ignore="backup||undefined" :data-bwignore="backup||undefined" :data-lpignore="backup||undefined"
        :data-protonpass-ignore="backup||undefined" :data-form-type="backup?'other':undefined"
        required :pattern="backup?undefined:'[0-9]{6}'" :maxlength="backup?64:6" :minlength="backup?24:6"
        :placeholder="backup?'Код из сохранённого списка':'6 цифр из приложения'" enterkeyhint="done"
        autocorrect="off" autocapitalize="characters" :spellcheck="false" @paste="paste">
    </label>
    <button v-if="allowRecovery" class="link" type="button" @click="switchMode">
      {{backup?'Ввести код из приложения':'Использовать резервный код'}}
    </button>
  </div>
</template>

<style scoped>
input[inputmode=numeric]:not(:placeholder-shown) {letter-spacing:.28em;font-variant-numeric:tabular-nums}
button {align-self:flex-start;min-height:32px}
</style>
