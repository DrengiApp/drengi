<script setup lang="ts">
import {computed,nextTick,ref,useId} from 'vue'
import {tagKey,tagsByName} from './model'

const p=defineProps<{label:string;disabled?:boolean;quick?:boolean}>()
const emit=defineEmits<{confirm:[]}>()
const text=defineModel<string>({required:true})
const input=ref<HTMLTextAreaElement>(),listId=useId()
const token=ref<{start:number;end:number;name:string}>(),active=ref(0)
const matches=computed(()=>{
  if(!token.value)return []
  const {name,start,end}=token.value
  const key=tagKey(name)
  const available=1500-text.value.length+end-start-2
  const options=[...tagsByName.value].filter(([k,t])=>(!t.hidden||k===key)&&k.includes(key)&&t.name.length<=available)
    .sort(([a],[b])=>Number(b===key)-Number(a===key)||Number(b.startsWith(key))-Number(a.startsWith(key)))
    .slice(0,5).map(([,t])=>({name:t.name,hint:t.hidden?'Скрытый тег':''}))
  if(key&&!tagsByName.value.has(key)&&Array.from(name).length<=64&&name.length<=available)
    options.push({name,hint:'Создать при сохранении'})
  return options
})
function scan(){
  const el=input.value!
  const at=el.selectionStart
  const prefix=el.value.slice(0,at).match(/\[([^\[\]\r\n]*)$/u)
  if(!prefix||el.selectionEnd!==at){token.value=undefined;return}
  const tail=el.value.slice(at).match(/^[^\[\]\r\n]*\]/u)
  token.value={start:at-prefix[0].length,end:at+(tail?.[0].length||0),name:prefix[1].trim()}
  active.value=0
}
async function pick(i:number){
  if(!token.value||!matches.value[i])return
  const {start,end}=token.value
  const insert='['+matches.value[i].name+']'
  text.value=text.value.slice(0,start)+insert+text.value.slice(end)
  token.value=undefined
  await nextTick()
  input.value?.focus({preventScroll:true})
  input.value?.setSelectionRange(start+insert.length,start+insert.length)
}
function keydown(e:KeyboardEvent){
  if(e.isComposing||e.keyCode===229||e.shiftKey)return
  const size=matches.value.length
  if(size&&['ArrowDown','ArrowUp','Escape','Enter','Tab'].includes(e.key)){
    e.preventDefault();e.stopPropagation()
    if(e.key==='Escape')token.value=undefined
    else if(e.key==='Enter'||e.key==='Tab')pick(active.value)
    else active.value=(active.value+(e.key==='ArrowDown'?1:-1)+size)%size
  }else if(p.quick&&e.key==='Enter'){e.preventDefault();emit('confirm')}
}
</script>

<template>
  <div class="tag-input">
    <textarea ref="input" v-model="text" :disabled="disabled" :aria-label="label" :placeholder="quick?label:undefined"
      aria-autocomplete="list" :aria-controls="matches.length?listId:undefined"
      :aria-activedescendant="matches.length?listId+'-'+active:undefined" autocomplete="off" maxlength="1500" :rows="quick?1:3"
      class="memo" @input="scan" @click="scan" @keydown="keydown" @keyup.left.right.home.end="scan" @blur="token=undefined"></textarea>
    <div v-if="matches.length" :id="listId" class="suggestions" role="listbox" aria-label="Подсказки тегов">
      <button v-for="(match,i) in matches" :key="match.name" type="button" role="option" :id="listId+'-'+i"
        :aria-selected="active===i" tabindex="-1" @pointerdown.prevent @click="pick(i)">
        <span>[{{match.name}}]</span><small v-if="match.hint">{{match.hint}}</small>
      </button>
    </div>
  </div>
</template>

<style scoped>
.tag-input {order:1}
.suggestions {display:grid;gap:2px;margin-top:6px;border:1px solid var(--edge);background:var(--surface);padding:4px;border-radius:10px}
.suggestions button {display:flex;align-items:center;justify-content:space-between;gap:10px;overflow-wrap:anywhere;min-height:44px;padding:6px 10px;border-radius:7px}
.suggestions button[aria-selected=true] {background:var(--soft);color:var(--mint-text)}
@media(hover:hover){.suggestions button[aria-selected=false]:hover {background:var(--tint)}}
.suggestions small {text-align:right}
</style>
