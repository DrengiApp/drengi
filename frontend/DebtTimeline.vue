<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {details} from './navigation'
import {iso,path,singular,viewZone as zone,type Filters} from './model'
import {localDate} from './dateTime'
import {amountUnit,type DebtStatement,type Movement,type Side,type Unit} from './debts'
import AccountName from './AccountName.vue'
import Icon from './Icon.vue'
import LineNotes from './LineNotes.vue'
import Money from './Money.vue'
import Pager from './Pager.vue'
import Period from './Period.vue'

const p=defineProps<{view?:DebtStatement;selected:string}>()
const emit=defineEmits<{at:[moment:string];download:[]}>()
const filters=defineModel<Filters>({required:true})
const offset=defineModel<number>('offset',{required:true})
const top=ref<HTMLElement>()
const sides=['own','peer'] as const
const assets=computed(()=>{
  const index:Record<Side,Record<string,Unit>>={own:{},peer:{}}
  for(const b of p.view?.balances||[])for(const s of sides)if(b[s])index[s][b[s].key]=b[s]
  return index
})
const initial=computed(()=>sides.map(s=>Object.entries(p.view?.initial[s]||{}).filter(([,n])=>n!=='0')
  .map(([id,n])=>({unit:amountUnit(assets.value[s][id]),n}))))
const lines=computed(()=>p.view?.rows.map(r=>{
  const local=localDate(new Date(r.moment),zone.value)
  return {r,day:local.slice(0,10),clock:local.slice(11),unit:amountUnit(assets.value[r.side][r.asset])}
})||[])
const title=(r:Movement)=>'Сверить на '+r.moment+' · По часам записи '+r.wall
function flip(n:number){offset.value=n;nextTick(()=>top.value?.scrollIntoView({block:'start'}))}
</script>
<template>
  <div ref="top" class="debt-history">
    <Period v-model="filters"/>
    <div class="between wrap debt-order">
      <button class="link muted" @click="filters.asc=!filters.asc"><Icon name="history" :size="16"/>{{filters.asc?'Сначала старые':'Сначала новые'}}</button>
      <button class="link muted" :disabled="!view" @click="emit('download')"><Icon name="download" :size="16"/>Встречная выписка</button>
    </div>
    <template v-if="view">
      <div class="debt-lane headings"><span>У нас</span><span>Время</span><span>У них</span></div>
      <div v-if="initial.some(side=>side.length)" class="debt-lane debt-start">
        <span><Money v-for="v in initial[0]" :key="v.unit.code" :asset="v.unit" :n="v.n" signed/></span>
        <small>На {{iso(filters.from)}}</small>
        <span><Money v-for="v in initial[1]" :key="v.unit.code" :asset="v.unit" :n="v.n" signed/></span>
      </div>
      <template v-for="({r,day,clock,unit},i) in lines" :key="i">
        <div class="debt-day" v-if="day!==lines[i-1]?.day"><time :datetime="day">{{iso(day)}}</time></div>
        <div class="debt-lane movement" :class="[r.side,{picked:selected===r.moment}]">
          <button class="at-time" :title="title(r)" :aria-label="'Сверить на '+iso(day)+' '+clock" @click="emit('at',r.moment)">
            <time :datetime="r.moment">{{clock}}</time>
          </button>
          <div class="movement-body">
            <span class="row-info" v-if="r.line">
              <a class="op-title" v-bind="details({op:r.line.op})">{{path(r.line.ref)||singular[r.line.kind]}}<AccountName v-if="r.line.peer" :account="r.line.peer" :arrow="BigInt(r.minor)<0n?'→':'←'"/></a>
              <LineNotes :rows="[r.line]"/>
            </span>
            <span v-else-if="r.note" class="peer-note" dir="auto">{{r.note}}</span>
            <div class="movement-amount">
              <Money :asset="unit" :n="r.minor" :class="BigInt(r.minor)>0n?'positive':'negative'" signed/>
              <small>Остаток <Money :asset="unit" :n="r.running"/></small>
            </div>
          </div>
        </div>
      </template>
      <p v-if="!view.total" class="empty">За этот период движений нет</p>
      <Pager :total="view.total" :model-value="offset" @update:model-value="flip"/>
    </template>
  </div>
</template>
