<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {addDays,iso,quoteSource,units,type Asset} from './model'
import {useData} from './useData'
import {ratio} from './money'
import Picker from './Picker.vue'
import Notice from './Notice.vue'

const p=defineProps<{asset:string;others:Asset[];to:string}>()
defineEmits<{select:[day:string]}>()
const target=ref(p.others.find(a=>a.instrument==='iso:EUR')?.id||p.others[0].id)
const period=ref(30),cursor=ref(0)
const {data,error,loading}=useData('rateHistory',()=>{
  if(!p.to||p.to<'1900-01-01'||p.to>'2100-12-31')return null
  const from=addDays(p.to,-period.value)
  return {from:from<'1900-01-01'?'1900-01-01':from,to:p.to,asset:p.asset,target:target.value}
})
const points=computed(()=>data.value?.points||[])
watch(points,days=>cursor.value=Math.max(0,days.length-1))
const point=computed(()=>points.value[cursor.value])
const explain=ref(false)
const detail=useData('quotes',()=>explain.value&&point.value?.n?{day:point.value.day}:null,80)
const legs=computed(()=>[p.asset,target.value].flatMap(id=>{
  const q=detail.data.value?.quotes[id]
  return q?[{id,source:quoteSource[q.source],day:iso(q.asof),value:ratio(BigInt(q.n),BigInt(q.d),18)}]:[]
}))
const x=(i:number)=>i/Math.max(1,points.value.length-1)*400
// Floating point is used only for drawing. The selected value uses the exact ratio.
const graph=computed(()=>{
  const values=points.value.map(r=>r.n&&r.d?Number(r.n)/Number(r.d):NaN)
  const known=values.filter(Number.isFinite)
  const high=Math.max(...known),low=Math.min(...known)
  let path='',join=false
  for(const [i,v] of values.entries()){
    if(!Number.isFinite(v)){join=false;continue}
    const y=high===low?52:96-88*(v-low)/(high-low)
    path+=(join?'L':'M')+x(i).toFixed(1)+' '+y.toFixed(1)+(join?'':'h0')
    join=true
  }
  return path
})
function selectPoint(e:MouseEvent){
  const area=(e.currentTarget as Element).getBoundingClientRect()
  cursor.value=Math.round((e.clientX-area.left)/area.width*(points.value.length-1))
}
</script>
<template>
  <div class="rate-chart stack" :aria-busy="loading">
    <div class="between wrap">
      <Picker label="Валюта сравнения" v-model="target" :options="others" small/>
      <div class="segment flex wrap">
        <button type="button" v-for="(title,n) of {30:'Месяц',365:'Год',3653:'10 лет'}" :key="n"
          :aria-pressed="period===+n" @click="period=+n">{{title}}</button>
      </div>
    </div>
    <Notice :error="error" :loading="loading"/>
    <template v-if="point">
      <div class="between wrap">
        <button type="button" class="link" @click="$emit('select',point.day)" title="Открыть курс на эту дату">{{iso(point.day)}}</button>
        <strong v-if="point.n&&point.d">1 {{units[asset].code}} ≈ {{ratio(BigInt(point.n),BigInt(point.d),12)}} {{units[target].code}}</strong>
        <small v-else>Нет курса на эту дату</small>
      </div>
      <div v-if="graph">
        <svg class="rate-plot" viewBox="0 0 400 104" preserveAspectRatio="none" aria-hidden="true" @click="selectPoint">
          <path :d="graph" fill="none" stroke="var(--mint-text)" stroke-linecap="round" stroke-width="2" vector-effect="non-scaling-stroke"/>
          <line :x1="x(cursor)" :x2="x(cursor)" y1="0" y2="104" stroke="var(--muted)" stroke-dasharray="3"/>
        </svg>
        <input type="range" v-model.number="cursor" min="0" :max="points.length-1" aria-label="День на графике" :aria-valuetext="iso(point.day)">
        <div class="between"><small>{{iso(points[0].day)}}</small><small>{{iso(to)}}</small></div>
      </div>
      <small v-else>Нет котировок для этой пары за выбранный период.</small>
      <details v-if="point.n" @toggle="explain=($event.target as HTMLDetailsElement).open">
        <summary>Как получен курс</summary>
        <Notice :error="detail.error.value"/>
        <template v-if="legs.length===2">
          <p v-for="leg in legs" :key="leg.id">1 {{units[leg.id].code}} ≈ {{leg.value}} € · {{leg.source}} · {{leg.day}}</p>
          <p>Цена {{units[asset].code}} в евро делится на цену {{units[target].code}} в евро.</p>
        </template>
      </details>
    </template>
  </div>
</template>
