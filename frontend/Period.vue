<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {today,monthStart,addDays,afterCut,zone,type Filters} from './model'
import TimeRange from './TimeRange.vue'
defineProps<{precise?:boolean}>()
const model=defineModel<Filters>({required:true})
const choices=computed<[string,string,string][]>(()=>{
  const t=today.value, start=monthStart(t), prev=addDays(start,-1)
  return [
    ['Сегодня',t,t],['30 дней',addDays(t,-29),t],['Месяц',start,t],['Прошлый месяц',monthStart(prev),prev],
    ['Год',t.slice(0,4)+'-01-01',t],['Всё время','1900-01-01',t],
  ]
})
const preset=ref(model.value.from===monthStart(today.value)&&model.value.to===today.value?'Месяц':'')
function ownDates(){preset.value='';delete model.value.after}
function set(title:string,from:string,to:string){
  ownDates()
  delete model.value.interval
  preset.value=title
  model.value={...model.value,from,to}
}
function precisePeriod(){
  const f=model.value
  if(f.interval){delete f.interval;return}
  const start=f.after?afterCut(f.after).replace(' ','T'):f.from?f.from+'T00:00:00':''
  const basis=f.after?'instant':'wall'
  ownDates()
  f.interval={basis,start,end:f.to?addDays(f.to,1)+'T00:00:00':'',zone:zone.value}
}
watch(choices,(next,previous)=>{
  const i=previous.findIndex(([title,from,to])=>title===preset.value&&from===model.value.from&&to===model.value.to)
  if(i!==-1&&!model.value.after)set(...next[i])
})
</script>
<template>
  <div class="period">
    <div class="flex wrap">
      <button v-for="[title,from,to] in choices" :key="title" :aria-pressed="!model.interval&&!model.after&&model.from===from&&model.to===to" @click="set(title,from,to)">{{title}}</button>
      <button v-if="precise" type="button" :aria-pressed="!!model.interval" @click="precisePeriod">Точное время</button>
    </div>
    <small v-if="model.after">После сверки · с {{afterCut(model.after).slice(11)}}</small>
    <TimeRange v-if="model.interval" v-model="model.interval"/>
    <div v-else class="flex dates">
      <input type="date" aria-label="С" @input="ownDates" min="1900-01-01" max="2100-12-31" v-model="model.from"><span>—</span>
      <input type="date" aria-label="По" @input="preset=''" min="1900-01-01" max="2100-12-31" v-model="model.to">
    </div>
  </div>
</template>
