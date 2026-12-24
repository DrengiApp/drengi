<script setup lang="ts">
import {computed,ref} from 'vue'
import {label,list,prefs,tagKey,tagsByName} from './model'
import Icon from './Icon.vue'
import Picker from './Picker.vue'

defineProps<{caption:string}>()
const note=defineModel<string>('note',{required:true})
const manual=defineModel<string[]>('manual',{required:true})
const picker=ref<InstanceType<typeof Picker>>()
defineExpose({start:()=>picker.value?.start()})
const pattern=/\[([^\[\]\r\n]+)\]/gu
const chips=computed(()=>{
  const all=new Map<string,{name:string;id?:string}>()
  for(const id of manual.value)all.set(tagKey(label(id)),{name:label(id),id})
  for(const [,raw] of note.value.matchAll(pattern)){
    const key=tagKey(raw)
    if(!key||all.has(key))continue
    const tag=tagsByName.value.get(key)
    all.set(key,{name:tag?.name||raw.trim(),id:tag?.id})
  }
  return [...all.values()]
})
const targets=computed(()=>chips.value.flatMap(t=>t.id?[t.id]:[]))
function remove(name:string){
  const key=tagKey(name)
  manual.value=manual.value.filter(id=>tagKey(label(id))!==key)
  const updated=note.value.replace(pattern,(token,raw)=>tagKey(raw)===key?'':token)
  if(updated!==note.value)note.value=updated.trim()
}
function select(next:string[]=[]){
  for(const id of targets.value)if(!next.includes(id))remove(label(id))
  const added=next.filter(id=>!targets.value.includes(id))
  if(added.length)manual.value=[...manual.value,...added]
}
</script>

<template>
  <div v-if="chips.length" class="flex wrap tags">
    <button v-for="t in chips" :key="t.name" type="button" class="chip" :aria-label="'Снять тег «'+t.name+'»'" @click="remove(t.name)">
      {{t.name}} <small v-if="!t.id">{{Array.from(t.name).length>64?'До 64 знаков':'Новый'}}</small> <Icon name="close" :size="13"/>
    </button>
  </div>
  <Picker v-if="prefs.tags" ref="picker" :selection="targets" @update:selection="select"
    :options="list('tag')" :label="caption" placeholder="Указать теги" glyph="tag"/>
</template>

<style scoped>
.chip {overflow-wrap:anywhere;white-space:normal;max-width:100%}
</style>
