<script setup lang="ts">
import {ref,useId} from 'vue'
import Icon from './Icon.vue'

const props=defineProps<{codes:string[]}>()
const id=useId(), list=ref<HTMLElement>(), message=ref('')
async function copy(){
  try{
    await navigator.clipboard.writeText(props.codes.join('\n'))
    message.value='Резервные коды скопированы'
  }catch{
    list.value?.focus()
    if(list.value)window.getSelection()?.selectAllChildren(list.value)
    message.value='Скопируй выделенные коды вручную.'
  }
}
function download(){
  const link=document.createElement('a')
  link.download='Drengi-recovery-codes.txt'
  link.href=URL.createObjectURL(new Blob([props.codes.join('\n')+'\n'],{type:'text/plain;charset=utf-8'}))
  link.click()
  window.setTimeout(()=>URL.revokeObjectURL(link.href),30000)
}
</script>

<template>
  <section class="stack" aria-label="Резервные коды">
    <h3>Сохрани резервные коды</h3>
    <small>Если потеряешь телефон, любой код из списка заменит код из приложения один раз. После закрытия окна список больше не покажем.</small>
    <code :id="id" ref="list" translate="no" tabindex="0">{{codes.join('\n')}}</code>
    <div class="flex wrap">
      <button class="soft" @click="copy"><Icon name="copy"/>Скопировать</button>
      <button class="soft" @click="download"><Icon name="download"/>Скачать .txt</button>
    </div>
    <small v-if="message" role="status" class="mint">{{message}}</small>
    <small>Храни коды отдельно от пароля. Никому их не передавай.</small>
  </section>
</template>

<style scoped>
section {gap:10px}
code {white-space:pre;text-align:center;line-height:1.75;user-select:all;font-size:clamp(.76rem,3.9vw,.94rem);padding:10px 4px}
button {flex:1;white-space:nowrap;min-height:44px}
</style>
