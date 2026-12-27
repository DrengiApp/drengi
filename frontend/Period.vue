<script setup lang="ts">
import {computed} from 'vue'
import {addDays,afterCut,items,viewZone,type Filters,type Preset} from './model'
import {dates,presets} from './periods'
import Icon from './Icon.vue'
import TimeRange from './TimeRange.vue'
defineProps<{precise?:boolean}>()
const model=defineModel<Filters>({required:true})
const choices=computed(()=>Object.keys(presets).filter(id=>id!=='after'||items.value[model.value.account!]?.through) as Preset[])
const cut=computed(()=>model.value.after||model.value.since)
function freeze(){
  const f=model.value
  delete f.preset
  if(f.after){f.since=f.after;delete f.after}
}
function ownDates(){freeze();delete model.value.since}
function set(id:Preset){
  const {interval,since,...f}=model.value
  model.value={...f,...dates(id,f.account)}
}
function precisePeriod(){
  const f=model.value
  if(f.interval){delete f.interval;return}
  const start=cut.value?afterCut(cut.value).replace(' ','T'):f.from?f.from+'T00:00:00':''
  const basis=cut.value?'instant':'wall'
  ownDates()
  f.interval={basis,start,end:f.to?addDays(f.to,1)+'T00:00:00':'',zone:viewZone.value}
}
</script>
<template>
  <div class="period">
    <div class="flex wrap">
      <button v-for="id in choices" :key="id" type="button" :aria-pressed="model.preset===id" @click="set(id)">{{presets[id]}}</button>
      <button v-if="precise" type="button" :aria-pressed="!!model.interval" @click="precisePeriod">Точное время</button>
    </div>
    <small v-if="cut">{{model.since?'С':'После сверки · с'}} {{afterCut(cut).slice(11)}}</small>
    <TimeRange v-if="model.interval" v-model="model.interval"/>
    <div v-else class="flex dates">
      <input type="date" aria-label="С" @input="ownDates" min="1900-01-01" max="2100-12-31" v-model="model.from"><span>—</span>
      <input type="date" aria-label="По" @input="freeze" min="1900-01-01" max="2100-12-31" v-model="model.to">
      <button v-if="model.preset&&model.from" type="button" class="iconbtn" aria-label="Зафиксировать период" title="Зафиксировать период" @click="freeze"><Icon name="lock" :size="15"/></button>
    </div>
  </div>
</template>
