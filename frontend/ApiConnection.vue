<script setup lang="ts">
import {onUnmounted,ref,useId} from 'vue'
import type {KeyDirectory} from './model'
import Icon from './Icon.vue'

defineProps<{directory:KeyDirectory;secret?:string}>()
const addresses={root:'Корень API',endpoint:'Адрес API бюджета',mcp:'Адрес MCP'}
const copyLabels={root:'Скопировать корень API',endpoint:'Скопировать адрес API',mcp:'Скопировать адрес MCP'}
const message=ref('')
const id=useId(), commands='CommandEvent' in window
let timer=0
onUnmounted(()=>clearTimeout(timer))

async function copy(what:keyof typeof addresses|'secret'){
  clearTimeout(timer)
  const target=document.getElementById(id+what)!
  try{
    await navigator.clipboard.writeText(target.textContent!)
    message.value=what==='secret'?'Ключ скопирован':'Адрес скопирован'
  }catch{
    target.focus()
    window.getSelection()?.selectAllChildren(target)
    message.value='Скопируй выделенный текст вручную.'
  }
  timer=window.setTimeout(()=>message.value='',3500)
}
</script>
<template>
  <div class="stack">
    <div class="field" v-for="(label,kind) in addresses" :key="kind">
      <span>{{label}}</span>
      <div class="api-value between">
        <code :id="id+kind" tabindex="-1" translate="no" @command="copy(kind)"><template
          v-for="(part,i) in directory[kind].split('/')" :key="i">{{i?'/':''}}<wbr v-if="i>2">{{part}}</template></code>
        <button type="button" class="iconbtn" :aria-label="copyLabels[kind]"
          :title="'Скопировать '+label.toLowerCase()" v-bind="{command:'--copy',commandfor:id+kind}"
          @click="!commands && copy(kind)"><Icon name="copy"/></button>
      </div>
    </div>
    <template v-if="secret">
      <small>Сохрани ключ сейчас. После закрытия окна получить его повторно нельзя.</small>
      <code class="api-value" :id="id+'secret'" tabindex="-1" translate="no" @command="copy('secret')">{{secret}}</code>
      <button type="button" class="primary" autofocus v-bind="{command:'--copy',commandfor:id+'secret'}"
        @click="!commands && copy('secret')"><Icon name="copy"/>Скопировать ключ</button>
      <small>Передавай ключ в заголовке <code>Authorization: Bearer &lt;ключ&gt;</code>. Не добавляй его в адрес.</small>
    </template>
    <small v-else>GET к корню API покажет владельца, права и ссылки на данные.</small>
    <small v-if="!secret">Для MCP с OAuth скопируй адрес MCP в клиент. Войди в Дреньги и выбери права подключения. Создавать ключ вручную не нужно.</small>
    <small class="mint" role="status">{{message}}</small>
  </div>
</template>

<style scoped>
.api-value.between {background:var(--well);border:1px solid var(--edge);border-radius:10px;padding:5px 5px 5px 12px;color:var(--ink)}
.api-value code,small code {display:inline;border:none;padding:0;background:none}
small code {font-size:1em;color:var(--ink)}
code {user-select:all}
[role=status]:empty {position:absolute}
</style>
