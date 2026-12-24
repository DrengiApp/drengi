<script setup lang="ts">
import {computed,ref,shallowRef,watch} from 'vue'
import {clean,iso,kinds,label,path,singular,state,units,zone,zoneName,type ImportItem,type ImportLine,type ImportPreview,type ImportRow} from './model'
import {decimal,power} from './money'
import Picker from './Picker.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'

const p=defineProps<{plan:ImportPreview;dirty:boolean;pending:string;error:string}>()
const emit=defineEmits<{save:[indices:number[]];dismiss:[]}>()
const filter=ref<'all'|'selected'|'duplicates'|'errors'|'ignored'>('all')
const query=ref(''),account=ref(''),offset=ref(0),confirm=ref(false)
const excluded=shallowRef(new Set<number>())
const table=ref<HTMLElement>()
const count=(n:number)=>n.toLocaleString('ru')
const items=computed(()=>new Map(p.plan.items.map(i=>[i.id,i])))
function destination(i:ImportItem){
  if(i.target==='@new')return i.draft.code||i.draft.name
  if(i.target.startsWith('@'))return i.code||i.path
  return i.kind==='asset'?units.value[i.target]?.code||i.path:path(i.target)||i.path
}
const names=computed(()=>Object.fromEntries(p.plan.items.map(i=>[i.id,destination(i)])))
function extraTags(line:ImportLine){
  const into=(id:string)=>items.value.get(id)!.into
  const shown=new Set(['@skip'])
  line.mentions?.parts.forEach((s,i)=>{if(i%2)shown.add(into(s))})
  const extra=[]
  for(const id of line.tags){
    if(shown.has(into(id)))continue
    shown.add(into(id))
    extra.push('#'+names.value[id])
  }
  return extra.join(' ')
}
const accounts=computed(()=>p.plan.items.filter(i=>i.kind==='account').map(i=>({
  id:i.id,name:i.path,hint:i.path!==names.value[i.id]?names.value[i.id]:undefined
})))
function scaleOf(i:ImportItem){
  return i.target==='@new'?i.draft.scale:units.value[i.target]?.scale
}
function money(l:ImportLine){
  const scale=Math.max(l.scale,Math.min(2,scaleOf(items.value.get(l.asset)!)??2))
  return (l.minor.startsWith('-')?'−':'+')+decimal(BigInt(l.minor)*power(scale-l.scale),scale)+' '+names.value[l.asset]
}
const rows=computed(()=>p.plan.rows.map((row,i)=>({row,id:i+1})))
const checked=(id:number)=>!excluded.value.has(id)
const selected=computed(()=>rows.value.filter(({id,row})=>!row.error&&checked(id)))
const duplicates=computed(()=>rows.value.filter(({row})=>row.duplicate))
const errors=computed(()=>rows.value.filter(({row})=>row.error&&!row.ignored).length)
const ignored=computed(()=>rows.value.filter(({row})=>row.ignored).length)
const tabs=computed(()=>({
  all:['Все',rows.value.length],selected:['Выбраны',selected.value.length],
  duplicates:['Похожие',duplicates.value.length],errors:['Ошибки',errors.value],ignored:['Пропущены',ignored.value]
}))
function haystack(row:ImportRow){
  return clean([row.number,row.error,row.sample,...row.lines.map(l=>[
    l.when,iso(l.when),l.note,singular[l.kind],money(l),...[l.account,l.ref,l.asset,...l.tags].map(id=>id&&
      items.value.get(id)?.path+' '+names.value[id])
  ].join(' '))].join(' '))
}
const searchIndex=computed(()=>rows.value.map(({row})=>haystack(row)))
const visible=computed(()=>{
  const q=clean(query.value)
  return rows.value.filter(({id,row})=>{
    if(account.value&&!row.lines.some(l=>l.account===account.value))return false
    if(q&&!searchIndex.value[id-1].includes(q))return false
    switch(filter.value){
      case 'selected':return !row.error&&checked(id)
      case 'duplicates':return !!row.duplicate
      case 'errors':return row.error&&!row.ignored
      case 'ignored':return row.ignored
      default:return true
    }
  })
})
const page=computed(()=>visible.value.slice(offset.value,offset.value+60))
const eligible=computed(()=>visible.value.filter(({row})=>!row.error))
const marked=computed(()=>eligible.value.filter(({id})=>checked(id)).length)
watch([filter,query,account,()=>p.plan],()=>offset.value=0)
watch(visible,list=>{if(offset.value>=list.length)offset.value=Math.max(0,Math.floor((list.length-1)/60)*60)})
watch(()=>p.dirty,dirty=>{if(dirty)confirm.value=false})
watch(offset,()=>{if(table.value){table.value.scrollTop=0;table.value.scrollIntoView({block:'nearest'})}},{flush:'post'})
function mark(ids:number[],take:boolean){
  const next=new Set(excluded.value)
  for(const id of ids)if(take)next.delete(id);else next.add(id)
  excluded.value=next
}
function only(){
  const next=new Set(rows.value.map(r=>r.id))
  for(const {id} of eligible.value)next.delete(id)
  excluded.value=next
}
const summary=computed(()=>{
  let from='',to='',similar=0
  const added=new Map<string,string>()
  type Total={name:string;amount:bigint;code:string;scale:number;neutral?:boolean}
  const totals=new Map<string,Total>(),balances=new Map<string,Total>()
  for(const {row} of selected.value){
    if(row.duplicate)similar++
    for(const l of row.lines){
      if(!from||from>l.when)from=l.when
      if(!to||to<l.when)to=l.when
      for(const id of [l.account,l.ref,l.asset,...l.tags]){
        if(!id)continue
        const item=items.value.get(id)!
        if(item.target==='@new')added.set(item.into,item.draft.name)
      }
      const currency=items.value.get(l.asset)!
      const scale=scaleOf(currency)??l.scale
      const code=names.value[l.asset]
      const amount=BigInt(l.minor)*power(scale)/power(l.scale)
      const accountKey=items.value.get(l.account)!.into+' '+currency.into
      const balance=balances.get(accountKey)||{name:names.value[l.account],amount:0n,code,scale}
      balance.amount+=amount
      balances.set(accountKey,balance)
      const negative=l.minor.startsWith('-')
      const neutral=l.kind==='transfer'&&row.lines.every(r=>r.kind!=='transfer'||items.value.get(r.asset)?.into===currency.into)
      if(neutral&&!negative)continue
      const key=l.kind+(neutral?'':negative?'-':'+')+currency.into
      let sum=totals.get(key)
      if(!sum){
        sum={name:kinds[l.kind],code,scale,amount:0n,neutral}
        totals.set(key,sum)
      }
      sum.amount+=amount
    }
  }
  const period=from?iso(from)+(iso(from)===iso(to)?'':' — '+iso(to)):''
  return {added:[...added.values()],totals:[...totals.values()],balances:[...balances.values()],period,similar}
})
function close(){
  confirm.value=false
  emit('dismiss')
}
</script>

<template>
  <div class="review stack">
    <div class="between wrap alert" v-if="duplicates.length">
      <div>
        <strong>Возможные дубли · {{count(duplicates.length)}}</strong>
        <small>Совпадают тип, счета, валюты и суммы. Разница во времени до 5 минут. Проверены бюджет и сам файл.</small>
      </div>
      <button class="soft" :disabled="!summary.similar" @click="mark(duplicates.map(r=>r.id),false)">Снять отметки с дублей</button>
    </div>
    <div class="flex wrap tabs" role="group" aria-label="Отбор операций">
      <template v-for="([name,n],key) in tabs" :key="key">
        <button class="chip" v-if="n||key==='selected'||filter===key" :aria-pressed="filter===key" @click="filter=key">
          {{name}} · {{count(Number(n))}}
        </button>
      </template>
    </div>
    <div class="review-filters flex wrap">
      <input type="search" v-model="query" placeholder="Поиск по операциям" aria-label="Поиск по операциям">
      <Picker v-if="accounts.length>1" v-model="account" :options="accounts" label="Счёт в файле" empty="Все счета"/>
      <button class="link" v-if="query||account||filter!=='all'" @click="query='';account='';filter='all'">Сбросить фильтры</button>
    </div>
    <div class="between wrap actions">
      <label class="inline">
        <input type="checkbox" aria-label="Выбрать все найденные" :disabled="!eligible.length" :checked="!!marked&&marked===eligible.length"
          :indeterminate="!!marked&&marked<eligible.length" @change="mark(eligible.map(r=>r.id),marked!==eligible.length)">
        Отмечено {{count(marked)}} из {{count(visible.length)}}{{query||account||filter!=='all'?' найденных':''}}
      </label>
      <button class="link" v-if="(query||account||filter!=='all')&&eligible.length" @click="only">Выбрать только найденные</button>
      <small v-else>Время · {{zoneName(zone)}}</small>
    </div>
    <div v-if="visible.length" ref="table" class="sheet" role="region" aria-label="Операции из файла" tabindex="0">
      <table>
        <caption>Операции из файла, время в зоне {{zoneName(zone)}}</caption>
        <thead><tr><th scope="col">Строка</th><th scope="col">Дата и время</th><th scope="col">Счёт и статья</th><th scope="col">Сумма</th><th scope="col">Детали</th></tr></thead>
        <tbody>
          <tr v-for="{id,row} in page" :key="id" :class="{duplicate:row.duplicate,problem:row.error&&!row.ignored,omitted:row.error||!checked(id)}">
            <th scope="row">
              <label class="inline"><input type="checkbox" :aria-label="'Строка '+row.number" :disabled="!!row.error"
                :checked="!row.error&&checked(id)" @change="mark([id],!checked(id))">{{row.number}}</label>
            </th>
            <td class="date" v-if="row.lines.length">
              {{iso(row.lines[0].when)}} <small>{{row.lines[0].when.slice(11)}}</small>
              <small v-if="row.lines[0].when!==row.lines[0].wall" :title="row.lines[0].wall">В файле {{iso(row.lines[0].wall)}} {{row.lines[0].wall.slice(11)}}</small>
            </td>
            <td v-if="row.lines.length" colspan="2" class="postings">
              <div v-for="(l,j) in row.lines" :key="j" class="posting">
                <div>
                  <span>{{names[l.account]}}</span>
                  <small v-if="items.get(l.account)?.path!==names[l.account]">из «{{items.get(l.account)?.path}}»</small>
                  <small>{{l.ref?names[l.ref]:singular[l.kind]}}</small>
                </div>
                <strong :class="l.kind==='income'?'mint':l.kind==='expense'?'negative':''">{{money(l)}}</strong>
              </div>
            </td>
            <td class="details" :colspan="row.lines.length?1:4">
              <strong v-if="row.error" :class="row.ignored?'muted':'negative'">{{row.error}}</strong>
              <small v-if="row.sample">{{row.sample}}</small>
              <strong v-if="row.duplicate" class="gold">Похожая · {{row.duplicate}}</strong>
              <template v-for="(l,j) in row.lines" :key="j">
                <span v-if="l.note&&l.note!==row.lines[j-1]?.note">{{l.note}}</span>
                <small v-if="l.tags.length&&l.tags.join()!==row.lines[j-1]?.tags.join()">
                  {{extraTags(l)}}
                </small>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <small v-else role="status">По этим условиям ничего не найдено.</small>
    <Pager v-model="offset" :total="visible.length"/>
    <div class="review-foot between wrap">
      <div class="field" role="status">
        <strong>Выбрано {{count(selected.length)}} из {{count(rows.length)}}</strong>
        <small v-if="selected.length">{{summary.period}} · Новых записей в справочниках {{count(summary.added.length)}}</small>
      </div>
      <button class="primary" :disabled="!selected.length||!!pending" @click="confirm=true">К итогам</button>
    </div>
  </div>

  <Modal v-if="confirm" title="Итоги импорта" :busy="!!pending" @close="close">
    <div class="stack final">
      <strong class="mint">{{state?.book.name}}</strong>
      <div><span>Автор · {{label(plan.author)}}</span><small>{{summary.period}} · {{zoneName(zone)}}</small></div>
      <div class="sums">
        <div class="between" v-for="(t,i) in summary.totals" :key="i">
          <span>{{t.name}}</span>
          <strong>{{t.neutral?'':t.amount<0n?'−':'+'}}{{decimal(t.amount,t.scale)}} {{t.code}}</strong>
        </div>
      </div>
      <details>
        <summary>Изменения по счетам · {{count(summary.balances.length)}}</summary>
        <div class="sums">
          <div class="between" v-for="(t,i) in summary.balances" :key="i">
            <span>{{t.name}}</span>
            <strong>{{t.amount<0n?'−':t.amount>0n?'+':''}}{{decimal(t.amount,t.scale)}} {{t.code}}</strong>
          </div>
        </div>
      </details>
      <details v-if="summary.added.length">
        <summary>Создать в справочниках · {{count(summary.added.length)}}</summary>
        <small>{{summary.added.join(' · ')}}</small>
      </details>
      <div class="alert" v-if="summary.similar">Среди выбранных есть возможные дубли · {{count(summary.similar)}}</div>
      <small>Пропускаем {{count(rows.length-selected.length)}} из {{count(rows.length)}}. Текущие операции остаются без изменений.</small>
      <Notice :error="error"/>
      <button class="primary" :disabled="!!pending" @click="emit('save',selected.map(r=>r.id))">{{pending||'Добавить операции · '+count(selected.length)}}</button>
      <button class="link" :disabled="!!pending" @click="close">Вернуться к таблице</button>
    </div>
  </Modal>
</template>

<style scoped>
.review {gap:10px}
.gold,.alert {color:var(--gold)}
.alert {padding:12px 15px;border-radius:12px;background:color-mix(in srgb,var(--gold) 10%,var(--surface))}
.alert>div {flex:1 1 20rem}
small,.details>* {display:block}
.alert small {margin-top:3px}
.tabs,.actions {gap:6px}
.chip {min-height:34px;padding:6px 11px}
.chip[aria-pressed=false] {background:var(--layer);color:var(--muted)}
.review-filters input,.review-filters :deep(.picker) {flex:1 1 14rem}
.actions {font-size:.89rem}
.sheet {border:1px solid var(--edge);border-radius:12px;background:var(--well);max-height:49dvh;overflow:auto;overscroll-behavior-x:contain;scroll-padding-top:50px;scrollbar-width:thin}
table {width:100%;table-layout:fixed;border-spacing:0;text-align:left;font-size:.91rem}
caption {position:absolute;width:1px;height:1px;clip-path:inset(50%);overflow:hidden}
thead {position:sticky;top:0;background:var(--layer);color:var(--muted);z-index:1}
th,td {padding:10px;vertical-align:top}
th {font-weight:500;font-size:.84rem}
thead th:first-child {width:11%}
thead th:nth-child(2) {width:16%}
thead th:nth-child(3) {width:24%}
thead th:nth-child(4) {width:20%;text-align:right}
tbody th {padding:0;color:var(--muted)}
tbody th label {width:100%;padding:10px;min-height:50px;align-items:baseline}
tbody tr+tr>* {border-top:1px solid var(--rule)}
.omitted {color:var(--muted);background:var(--surface)}
.omitted .posting strong {color:inherit}
.duplicate {background:color-mix(in srgb,var(--gold) 8%,var(--well))}
.duplicate th {box-shadow:inset 3px 0 var(--gold)}
.problem th {box-shadow:inset 3px 0 var(--red)}
.posting {display:grid;grid-template-columns:1.2fr 1fr;gap:6px}
.posting+.posting {padding-top:8px}
.posting strong {text-align:right;font-weight:600}
.details strong {font-size:.85rem;font-weight:500}
.details span {white-space:pre-line}
.review-foot {position:sticky;bottom:-1px;padding:12px 0 10px;border-top:1px solid var(--rule);background:var(--surface);z-index:2;gap:7px}
.review-foot .field {gap:1px;flex:1 1 12rem}
.review-foot strong {font-size:1rem;color:var(--ink)}
.review-foot button {min-width:145px}
.final {overflow-wrap:anywhere}
.final button {min-height:44px;justify-content:center}
.sums {background:var(--layer);border-radius:12px;padding:12px 14px}
.sums strong {text-align:right}
.final details summary {padding:8px 0}
.sums div+div {margin-top:7px}
@container review (width < 43rem){
  .sheet {max-height:none;overflow:visible;border:none;background:none}
  table,tbody {display:block}
  thead {position:absolute;clip-path:inset(50%);height:1px;width:1px;overflow:hidden}
  tbody tr {display:grid;grid-template-columns:1fr 1.6fr;border-radius:10px;background:var(--well);border:1px solid var(--rule);overflow:hidden}
  tbody tr+tr {margin-top:8px}
  tbody tr+tr>* {border-top:0}
  tbody tr.duplicate {border-color:var(--gold)}
  tbody tr.problem {border-color:var(--red)}
  .duplicate th,.problem th {box-shadow:none}
  tbody th label {min-height:44px;align-items:center}
  .date {text-align:right;font-size:.84rem;align-self:center}
  .date small:first-of-type {display:inline}
  .postings,.details {grid-column:1 / -1;padding:0 10px 10px}
  .details:empty {display:none}
  .details span {font-size:.84rem}
  .review-foot button {flex:auto}
  .review-foot small {display:none}
  .review-foot .field {flex:1 1 8rem}
  .review-foot {margin-top:0}
  .alert {padding:10px}
  .tabs .chip {padding:5px 9px}
  .actions {gap:0}
}
@media(pointer:coarse){.review :is(.chip,button,.actions label){min-height:44px}}
</style>
