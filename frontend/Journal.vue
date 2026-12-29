<script setup lang="ts">
import {computed,nextTick,ref,watch} from 'vue'
import {initial,preference,useDay,useView,destination} from './navigation'
import {viewToday as today,day,entryKind,formatDay,kinds,pages,mainAsset,prefs,unitOptions,viewZone as zone,zoneName,type Filters as Query,type Kind} from './model'
import Picker from './Picker.vue'
import RateMode from './RateMode.vue'
import {useData} from './useData'
import {initialPeriod} from './periods'
import {exceptionLabels,hasFilters,useFilters} from './useFilters'
import Icon from './Icon.vue'
import Money from './Money.vue'
import Pager from './Pager.vue'
import Notice from './Notice.vue'
import JournalRows from './JournalRows.vue'
import Filters from './Filters.vue'
import BulkActions from './BulkActions.vue'
import TableExport from './TableExport.vue'
import DebtStrip from './DebtStrip.vue'

const p=defineProps<{daily?:boolean;keepDay?:boolean;initial?:Partial<Query>;located?:{op:string;offset:number};reveal?:boolean;reset?:number;saving?:boolean}>()
const filter=ref<Query>(initialPeriod(p.initial))
const offset=ref(p.located?.offset??initial.value.offset??0), top=ref<HTMLElement>()
const filtered=computed(()=>hasFilters(filter.value))
const running=preference('journalBalances',initial.value.running)
const followForm=preference('dailyFollowForm',initial.value.follow)
const follow=computed(()=>p.daily&&followForm.value&&!filter.value.kind?entryKind.value:undefined)
const kind=computed(()=>filter.value.kind||follow.value)
const titles={
  all:{full:pages.journal,short:'Журнал'},
  expense:{full:'Журнал расходов',short:kinds.expense},
  income:{full:'Журнал доходов',short:kinds.income},
  transfer:{full:'Журнал переводов',short:kinds.transfer},
  exchange:{full:'Журнал обменов',short:kinds.exchange}
}
const title=computed(()=>titles[follow.value||'all'])
const current=computed({get:()=>filter.value.mode==='current',set:(v:boolean)=>filter.value.mode=v?'current':'historical'})
const clean=useFilters(filter)
const precise=computed(()=>!p.daily&&!!(prefs.fineTime||filter.value.interval||filter.value.recordedZone||filter.value.recordedOffset))
const selectedDay=p.daily?useDay(day,initial.value.day,()=>!!p.keepDay):undefined
useView(()=>{
  const {from,to,preset,...rest}=filter.value
  return p.daily?{form:entryKind.value,day:selectedDay?.value,filters:rest,
    follow:followForm.value,offset:offset.value}:{filters:filter.value,running:running.value,offset:offset.value}
})
const timeFields=['recordedZone','recordedOffset'] as const
type TimeField=typeof timeFields[number]
function caption(field:TimeField,value:string){
  if(field==='recordedOffset')return 'UTC'+value
  if(value==='archive')return 'Время из архива'
  return value==='unnamed'?'Без названия пояса':zoneName(value)
}
function selectTime(field:TimeField,values:string[]){
  if(values.length)filter.value[field]=values.join(',')
  else delete filter.value[field]
}
watch(()=>prefs.fineTime,on=>{
  if(!on){
    delete filter.value.interval
    for(const field of timeFields)delete filter.value[field]
  }
})
function reset(){
  const {from,to,target,mode,preset,account,after,since}=filter.value
  filter.value={from,to,target,mode,preset,account:after||since?account:undefined,after,since}
}
watch(()=>p.reset,reset)
watch([day,filter,kind,zone],()=>offset.value=0,{deep:true})
const {data,error,loading}=useData('journal',()=>clean.value.value?{
  ...clean.value.value,...(p.daily?{from:day.value,to:day.value,kind:kind.value,
    nearby:!filtered.value&&!kind.value,recent:day.value===today.value}:{}),
  running:!p.daily&&running.value,timeDetails:precise.value,offset:offset.value}:null,90)
defineExpose({linesFor(op:string){
  const rows=data.value
  if(rows&&!loading.value)return (rows.recent||rows.ops).find(group=>group[0]?.op===op)
}})
const highlight=ref('')
if(p.located){
  const wanted=p.located.op
  const stop=watch([data,()=>p.reveal],async ([rows,reveal])=>{
    if(!rows || !reveal)return
    stop()
    if(!rows.ops.some(lines=>lines[0].op===wanted))return
    highlight.value=wanted
    await nextTick()
    const row=top.value?.querySelector<HTMLElement>('.entry.highlight')
    row?.scrollIntoView({block:'center'})
    row?.querySelector<HTMLAnchorElement>('.op-title')?.focus({preventScroll:true})
    window.setTimeout(()=>highlight.value='',3200)
  })
}
const timeFilters=computed(()=>timeFields.map(field=>{
  const selected=filter.value[field]?.split(',')||[]
  const label=field==='recordedOffset'?'Смещение от UTC':'Пояс записи'
  const counts=new Map(data.value?.timeCounts?.[field].map(r=>[r.value,r.count]))
  const options=[...new Set([...counts.keys(),...selected])].map(id=>{
    const hint=field==='recordedOffset'?'':id==='archive'?'Смещение вычислено по часам записи и UTC':
      id==='unnamed'?'Включая время из архива':id
    return {id,name:caption(field,id),hint:[hint,'Операций — '+(counts.get(id)||0).toLocaleString('ru')].filter(Boolean).join(' · ')}
  })
  return {field,label,selected,options}
}))
const previous=computed(()=>p.daily && !filtered.value && day.value===today.value && data.value?.total===0 ? data.value.earlier : null)
const totals=computed(()=>{
  const rows:{kind:Kind;label:string;asset:string;minor:string|null}[]=[]
  const target=filter.value.target
  for(const t of data.value?.totals||[]){
    const part=(label:string,minor:string)=>{if(BigInt(minor))rows.push({kind:t.kind,label,asset:t.asset,minor})}
    if(t.kind==='expense'||t.kind==='income'){
      const label=t.kind==='expense'?'Расход':'Доход'
      if(!target)part(label,t.minor)
      else {
        const row=rows.find(r=>r.label===label)
        if(!row)rows.push({kind:t.kind,label,asset:target,minor:t.converted??null})
        else row.minor=row.minor==null||t.converted==null?null:String(BigInt(row.minor)+BigInt(t.converted))
      }
    }
    else if(t.kind==='transfer'){
      part('Переведено',t.outgoing)
      if(t.incoming!==t.outgoing)part('Получено',t.incoming)
    }else{
      part('Продано','-'+t.outgoing)
      part('Куплено',t.incoming)
    }
  }
  const order=['Расход','Доход','Переведено','Получено','Продано','Куплено']
  return rows.sort((a,b)=>Number(b.asset===mainAsset.value)-Number(a.asset===mainAsset.value)||order.indexOf(a.label)-order.indexOf(b.label))
})
function flip(n:number){offset.value=n; nextTick(()=>top.value?.scrollIntoView({block:'start'}))}
</script>
<template>
  <section class="panel journal" ref="top" :aria-busy="loading">
    <Filters v-model="filter" v-model:follow="followForm" :daily="daily" :precise="precise">
      <template #title>
        <h2 :aria-label="title.full"><span class="full-title">{{title.full}}</span><span class="short-title">{{title.short}}</span></h2>
        <span v-if="daily" class="muted micro">{{formatDay(day)}}</span>
        <span class="count" v-if="data?.total">{{data.total.toLocaleString('ru')}}</span>
        <label v-if="!daily" class="inline journal-balances"><input type="checkbox" v-model="running">Показывать остатки</label>
      </template>
      <template #actions>
        <template v-if="!daily">
          <button class="link muted journal-sort" @click="filter.asc=!filter.asc"><Icon name="history" :size="16"/>{{filter.asc?'Сначала старые':'Сначала новые'}}</button>
          <TableExport view="journal" :query="clean.value" :data="data" :loading="loading" :error="clean.error||error"/>
          <BulkActions :filter="clean.value" :disabled="loading||!data?.total" :precise="precise" :range="filter.interval" @done="offset=0"/>
        </template>
      </template>
      <template v-if="precise" #time>
        <div class="cut-fields">
          <Picker v-for="f in timeFilters" :key="f.field" :selection="f.selected" :options="f.options"
            :label="f.label" :placeholder="f.field==='recordedOffset'?'Смещение':f.label" small glyph="time" @update:selection="selectTime(f.field,$event||[])"/>
        </div>
      </template>
      <Picker :model-value="filter.target||''" @pick="filter.target=$event" :options="unitOptions" small empty="Без пересчёта" label="Валюта итога журнала"/>
      <RateMode v-if="filter.target" v-model="current"/>
    </Filters>
    <template v-if="precise">
      <template v-for="f of timeFilters" :key="f.field">
        <button class="chip" v-for="id of f.selected" :key="id" @click="selectTime(f.field,f.selected.filter(s=>s!==id))">
          {{caption(f.field,id)}}<Icon name="close" :size="13"/>
        </button>
      </template>
    </template>
    <DebtStrip v-if="!daily&&filter.account" :filters="filter"/>
    <button v-if="filter.type" @click="delete filter.type" class="chip">Тип операции целиком · {{kinds[filter.type]}}<Icon name="close" :size="13"/></button>
    <button v-if="filter.exactRef" @click="filter.exactRef=false" class="chip">Только сама статья<Icon name="close" :size="13"/></button>
    <button v-if="filter.exceptions" @click="delete filter.exceptions" class="chip">{{exceptionLabels[filter.exceptions]}}<Icon name="close" :size="13"/></button>
    <button v-if="filtered" @click="reset" class="chip">Сбросить фильтры<Icon name="close" :size="13"/></button>
    <Notice :loading="loading" :empty="!previous && !data?.total" :error="clean.error||error"/>
    <template v-if="!clean.error && data">
      <template v-if="previous">
        <div class="last-day between"><span>Сегодня пока пусто</span>
          <button class="link" @click="day=previous">За {{formatDay(previous,true)}}<Icon name="next" :size="14"/></button>
        </div>
        <JournalRows v-if="data.recent" :rows="data.recent"/>
      </template>
      <template v-else>
        <div v-if="totals.length" class="totalsRow journal-totals" :class="{below:daily}">
          <span v-for="t in (prefs.journalTotals?totals:totals.slice(0,4))" :key="t.label+t.asset" class="inline">{{t.label}}
            <Money v-if="t.minor!=null" :class="t.kind" :n="t.minor" :asset="t.asset" v-bind="t.kind==='exchange'?{flow:true}:{absolute:true}"/><small v-else class="incomplete">Нет курса</small>
          </span>
          <button v-if="totals.length>4" class="link" @click="prefs.journalTotals=!prefs.journalTotals">{{prefs.journalTotals?'Свернуть':'Ещё '+(totals.length-4)}}</button>
        </div>
        <JournalRows :rows="data.ops" :highlight="highlight" :target="filter.target" :tag="filter.tag" :dated="!daily"/>
        <div class="between" v-if="daily&&!data.total">
          <button v-if="data.earlier" class="link" @click="day=data.earlier">← {{formatDay(data.earlier)}}</button>
          <button v-if="data.later" class="link" @click="day=data.later">{{formatDay(data.later)}} →</button>
        </div>
        <Pager :total="data.total" :model-value="offset" @update:model-value="flip"/>
      </template>
    </template>
    <a v-if="daily" class="more-link" :aria-disabled="saving" v-bind="destination('journal',{...filter,kind,preset:undefined,from:day.slice(0,7)+'-01',to:day})">Открыть журнал<Icon name="next" :size="15"/></a>
  </section>
</template>
