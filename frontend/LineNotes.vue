<script setup lang="ts">
import {computed,inject,type ComputedRef} from 'vue'
import {destination} from './navigation'
import {closePeriod,items,label,monthStart,tagKey,tagPattern,type Go,type Line} from './model'

const p=defineProps<{rows:Line[];historical?:boolean;fallback?:string;separator?:string}>()
const go=inject<ComputedRef<Go|undefined>>('tagReport')
type Part={text:string;tag?:string;when?:string}
const display=computed(()=>{
  const note:Part[]=[],metatags:Part[]=[]
  const mentioned=new Set<string>()
  const tags=new Map<string,Line>()
  const nameOf=(r:Line,id:string)=>p.historical&&r.tagNames?.[id]||label(id)
  function tag(r:Line,id:string,inline:boolean){
    const name=nameOf(r,id)
    const text=inline?'['+name+']':name
    return items.value[id]?.kind==='tag'?{text,tag:id,when:r.when}:{text}
  }
  for(const r of p.rows)for(const id of r.tags)tags.set(id,r)
  for(const [text,rows] of Map.groupBy(p.rows,r=>r.note)){
    if(!text)continue
    if(note.length)note.push({text:p.separator??'\n'})
    const linked=rows.find(r=>Array.isArray(r.mentions?.parts))
    if(linked){
      linked.mentions!.parts.forEach((s,i)=>{
        if(i%2){mentioned.add(s);note.push(tag(linked,s,true))}
        else if(s)note.push({text:s})
      })
      continue
    }
    // Older archives have only the text and separately attached tags on each line.
    let start=0
    if(text.includes('[')&&tags.size){
      const byName=new Map<string,Part|null>()
      for(const row of rows)for(const id of row.tags){
        if(items.value[id]?.kind!=='tag')continue
        const key=tagKey(nameOf(row,id))
        byName.set(key,byName.has(key)&&byName.get(key)?.tag!==id?null:tag(row,id,true))
      }
      for(const match of text.matchAll(tagPattern)){
        const part=byName.get(tagKey(match[1]))
        if(!part?.tag)continue
        if(match.index>start)note.push({text:text.slice(start,match.index)})
        mentioned.add(part.tag)
        note.push(part)
        start=match.index+match[0].length
      }
    }
    if(start<text.length)note.push({text:text.slice(start)})
  }
  if(!note.length&&p.fallback)note.push({text:p.fallback})
  for(const [id,r] of tags)if(!mentioned.has(id)){
    if(metatags.length)metatags.push({text:' · '})
    metatags.push(tag(r,id,false))
  }
  return {note,metatags}
})
function open(tag:string,when:string){
  return destination('report',{tag,from:monthStart(when),to:closePeriod(when.slice(0,7))})
}
</script>

<template>
  <template v-for="(parts,kind) of display" :key="kind">
    <span v-if="parts.length" :class="kind">
      <template v-for="(part,i) of parts" :key="i">
        <a v-if="part.tag&&part.when&&go" v-bind="open(part.tag,part.when)" title="Отчёт по тегу за месяц операции" @click.stop>{{part.text}}</a>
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
