<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {listSearch,list,unitOptions,type Choice,type ImportChoice,type ImportField,type ImportItem} from './model'
import Picker from './Picker.vue'
import Pager from './Pager.vue'

const p=defineProps<{items:ImportItem[];dirty:boolean}>()
const choices=defineModel<Record<string,ImportChoice>>({required:true})
const groups:Record<ImportField,string>={account:'Счета',asset:'Валюты',category:'Категории',source:'Источники',tag:'Теги'}
const fields=Object.keys(groups) as ImportField[]
const kind=ref<ImportField>(p.items.find(item=>item.error)?.kind||'account')
const query=ref(''), unresolved=ref(false),offset=ref(0)
const counts=computed(()=>Map.groupBy(p.items,i=>i.kind))
const count=(field:ImportField)=>counts.value.get(field)?.length||0
const option=(item:ImportItem):ImportChoice=>choices.value[item.id]||{...item.draft,target:item.target}
const target=(item:ImportItem)=>option(item).target
const needs=(item:ImportItem)=>target(item).startsWith('@')&&target(item)!=='@skip'
const visible=computed(()=>{
  const q=listSearch(query.value)
  return p.items.filter(i=>i.kind===kind.value&&(!unresolved.value||needs(i))&&(!q||q.matches(i.path+' '+(i.code||''))))
})
const block=computed(()=>visible.value.slice(offset.value,offset.value+60))
const options=computed<Choice[]>(()=>[
  {id:'@new',name:'Создать',hint:'Добавится при импорте выбранных операций'},
  {id:'@skip',name:kind.value==='tag'?'Без тега':'Пропустить',hint:kind.value==='tag'?'Операции останутся':'Исключить операцию целиком'},
  ...kind.value==='asset'?unitOptions.value:list(kind.value).map(({id,name,hint,hidden,icon})=>({id,name,hint,hidden,icon}))
])
const matched=computed(()=>p.items.filter(i=>!target(i).startsWith('@')).length)
const added=computed(()=>p.items.filter(i=>target(i)==='@new').length)
const issues=computed(()=>p.items.filter(i=>i.error).length)
watch([kind,query,unresolved],()=>offset.value=0)
watch(kind,()=>query.value='')
watch(visible,rows=>{if(offset.value>=rows.length)offset.value=0})
function change(item:ImportItem,values:Partial<ImportChoice>){
  choices.value[item.id]={...option(item),...values}
}
function only(keep:ImportItem){
  for(const item of p.items)if(item.kind==='account'&&item.id!==keep.id)change(item,{target:'@skip'})
  if(target(keep)==='@skip')change(keep,{target:keep.default})
}
function reset(){
  for(const item of p.items)if(item.kind===kind.value){
    if(item.target===item.default)delete choices.value[item.id]
    else choices.value[item.id]={...item.draft,target:item.default,name:item.name}
  }
}
</script>

<template>
  <details class="mapping" :open="!!issues">
    <summary>
      <strong>Справочники</strong> <span v-if="issues&&!dirty" class="negative">Уточнить · {{issues}}</span>
      <small>Найдено {{matched}} · Создать {{added}} · Пропустить {{items.filter(i=>target(i)==='@skip').length}}</small>
    </summary>
    <div class="map-content stack">
      <div class="flex wrap">
        <template v-for="key in fields" :key="key">
          <button v-if="count(key)" class="chip" :aria-pressed="key===kind" @click="kind=key">
            {{groups[key]}} · {{count(key)}}
          </button>
        </template>
      </div>
      <div v-if="count(kind)>5" class="between wrap">
        <input class="find" type="search" v-model="query" :aria-label="'Найти · '+groups[kind]" placeholder="Найти в файле">
        <label class="inline micro"><input type="checkbox" v-model="unresolved">Только новые и без пары</label>
      </div>
      <small v-if="kind==='account'">Если пропустить счёт, весь перевод с ним останется в файле. Чтобы взять переводы, сопоставь оба счёта и выбери нужный в фильтре «Все счета».</small>
      <small v-if="kind==='asset'">При выборе другой валюты сумма не пересчитывается по курсу.</small>
      <div v-for="item in block" :key="item.id" class="map-item">
        <div class="field info">
          <strong>{{item.path}}{{item.code && item.code!==item.path?' · '+item.code:''}}</strong>
          <div class="inline wrap">
            <small v-if="item.is_default">По умолчанию</small>
            <small>Операций {{item.uses.toLocaleString('ru')}}</small>
            <button v-if="kind==='account'&&count(kind)>1" class="link" :aria-label="'Только этот счёт · '+item.path" @click="only(item)">Только этот</button>
          </div>
        </div>
        <span class="arrow" aria-hidden="true">→</span>
        <div class="field">
          <Picker :model-value="target(item)" @pick="change(item,{target:$event})" :options="options"
            :label="'В бюджете · '+item.path" placeholder="Выбери соответствие" small/>
          <template v-if="target(item)==='@new'">
            <input :aria-label="'Новое название · '+item.path" maxlength="64" :value="option(item).name"
              @input="change(item,{name:($event.target as HTMLInputElement).value})" placeholder="Название">
            <div v-if="kind==='asset'" class="flex wrap asset-draft">
              <label class="field">Код<input maxlength="18" :value="option(item).code"
                @input="change(item,{code:($event.target as HTMLInputElement).value.toUpperCase()})"></label>
              <label class="field">Точность<input type="number" min="0" max="18" step="1" :value="option(item).scale"
                @input="change(item,{scale:($event.target as HTMLInputElement).valueAsNumber})"></label>
              <label class="inline"><input type="checkbox" :checked="option(item).crypto"
                @change="change(item,{crypto:($event.target as HTMLInputElement).checked})">Крипта</label>
            </div>
          </template>
          <small class="negative" v-if="item.error && target(item)===item.target">{{item.error}}</small>
        </div>
      </div>
      <small v-if="!visible.length">Нет совпадений</small>
      <Pager v-model="offset" :total="visible.length"/>
      <button class="link" @click="reset">Вернуть автоподбор · {{groups[kind]}}</button>
    </div>
  </details>
</template>

<style scoped>
.mapping {border:1px solid var(--edge);border-radius:12px;overflow-wrap:anywhere}
summary {padding:13px 15px}
summary>* {margin-right:10px}
summary small {display:inline-block}
.map-content {padding:0 15px 12px;gap:9px}
.map-item {display:grid;grid-template-columns:minmax(0,1fr) auto minmax(0,1.4fr);gap:12px;align-items:start;padding:10px 0;border-top:1px solid var(--rule)}
.info {gap:0}
.info strong {color:var(--ink);font-size:.96rem}
.info small {font-size:.85rem}
.arrow {padding:7px 0;color:var(--dim)}
.chip {min-height:34px}
.chip[aria-pressed=false] {background:var(--layer);color:var(--muted)}
.find {width:16rem}
.asset-draft>label.field {flex:1 1 5rem}
@container review (width < 38rem){
  .map-item {grid-template-columns:1fr;gap:5px}
  .arrow {display:none}
  .info {flex-direction:row;justify-content:space-between;gap:5px;flex-wrap:wrap;align-items:center}
  .map-content {padding:0 10px 10px}
  summary {padding:10px}
}
@media(pointer:coarse){.map-content :is(.chip,.link,.inline:has(input)){min-height:44px}}
</style>
