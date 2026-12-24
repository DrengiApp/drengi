<script setup lang="ts">
import {computed,inject,type ComputedRef} from 'vue'
import {closePeriod,items,label,monthStart,type Go,type Line} from './model'

const p=defineProps<{rows:Line[];historical?:boolean;fallback?:string;separator?:string}>()
const go=inject<ComputedRef<Go|undefined>>('tagReport')
type Part={text:string;tag?:string;when?:string}
const display=computed(()=>{
  const note:Part[]=[],metatags:Part[]=[]
  const seen=new Set<string>(),mentioned=new Set<string>()
  const tags=new Map<string,Line>()
  function tag(r:Line,id:string,inline:boolean){
    const name=p.historical&&r.tagNames?.[id]||label(id)
    const text=inline?'['+name+']':name
    return items.value[id]?.kind==='tag'?{text,tag:id,when:r.when}:{text}
  }
  for(const r of p.rows){
    for(const id of r.tags)tags.set(id,r)
    if(!r.note||seen.has(r.note))continue
    seen.add(r.note)
    if(note.length)note.push({text:p.separator??'\n'})
    const parts=r.mentions?.parts
    if(!Array.isArray(parts))note.push({text:r.note})
    else parts.forEach((s,i)=>{
      if(i%2){mentioned.add(s);note.push(tag(r,s,true))}
      else if(s)note.push({text:s})
    })
  }
  if(!note.length&&p.fallback)note.push({text:p.fallback})
  for(const [id,r] of tags)if(!mentioned.has(id)){
    if(metatags.length)metatags.push({text:' · '})
    metatags.push(tag(r,id,false))
  }
  return {note,metatags}
})
function open(part:Part){
  if(part.tag&&part.when)go?.value?.('report',{tag:part.tag,from:monthStart(part.when),to:closePeriod(part.when.slice(0,7))})
}
</script>

<template>
  <template v-for="(parts,kind) of display" :key="kind">
    <span v-if="parts.length" :class="kind">
      <template v-for="(part,i) of parts" :key="i">
        <a v-if="part.tag&&part.when&&go" href="#report" title="Отчёт по тегу за месяц операции" @click.stop.prevent="open(part)">{{part.text}}</a>
        <template v-else>{{part.text}}</template>
      </template>
    </span>
  </template>
</template>

<style scoped>
a {color:var(--sky);text-decoration:underline;text-underline-offset:2px;text-decoration-style:dotted}
a:focus-visible,a:hover {text-decoration-style:solid}
.metatags {overflow-wrap:anywhere}
</style>
