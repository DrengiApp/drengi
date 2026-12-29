<script setup lang="ts">
import {computed} from 'vue'
import {hidden,icon,items,label,operationTime,originalTime,pairedLines,path,prefs,sharedValue,singular,tagKey,tagPattern,units,type Line} from './model'
import {exchangeRate,sums} from './money'
import AccountName from './AccountName.vue'
import Icon from './Icon.vue'
import Money from './Money.vue'
import LineNotes from './LineNotes.vue'
const p=defineProps<{lines:Line[];detail?:boolean;historical?:boolean;hideTime?:boolean}>()
const author=(id:string)=>p.historical?id:items.value[id]?.assigned_to||id
function display(r:Line,to?:Line,fee?:Line){
  const parts=to?[r,to]:[r]
  const authors=[...new Set(parts.map(o=>o.author).filter(Boolean).map(author))]
  const feeAuthor=fee?.author&&author(fee.author)
  const feeCategory=fee&&path(fee.ref)
  const rate=to&&to.asset!==r.asset&&p.detail&&!hidden.value&&units.value[r.asset]&&units.value[to.asset]
    ?exchangeRate(-BigInt(r.minor),units.value[r.asset],BigInt(to.minor),units.value[to.asset]):''
  return {...r,to,fee,parts,authors,rate,sourceTime:(p.detail||p.historical&&prefs.fineTime)&&r.kind!=='opening'?originalTime(r):'',
    feeAuthor:feeAuthor&&!authors.includes(feeAuthor)?label(feeAuthor):'',
    feeCategory:feeCategory==='Комиссия'?'':feeCategory}
}
const rows=computed(()=>{
  const pair=pairedLines(p.lines)
  return pair?[display(pair.from,pair.to,pair.fee)]:p.lines.map(r=>display(r))
})
const split=computed(()=>{
  if(!p.detail||rows.value.length<2)return
  const lines=p.lines, first=lines[0]
  const ref=sharedValue(lines,r=>r.ref)
  const when=sharedValue(lines,r=>r.when)
  const by=sharedValue(rows.value,r=>r.authors[0])
  const account=sharedValue(lines,r=>r.account)
  const sourceTime=sharedValue(rows.value,r=>r.sourceTime)
  // Ссылка тега открывает месяц позиции. Упоминания внутри разных комментариев остаются на месте.
  const month=sharedValue(lines,r=>r.when.slice(0,7))
  const note=sharedValue(lines,r=>r.note)
  const commonTags=month?first.tags.filter(id=>lines.every(r=>r.tags.includes(id))):[]
  const inline=new Set(lines.flatMap(r=>{
    if(r.mentions?.parts)return r.mentions.parts.filter((_,i)=>i%2)
    const names=Array.from(r.note.matchAll(tagPattern),m=>tagKey(m[1]))
    return r.tags.filter(id=>names.includes(tagKey(label(id))))
  }))
  const commonNote=note&&[...inline].every(id=>commonTags.includes(id))?note:''
  const tags=commonNote?commonTags:commonTags.filter(id=>!inline.has(id))
  const notes=commonNote||tags.length?[{...first,note:commonNote,tags,mentions:commonNote?first.mentions:null}]:[]
  const parts=lines.map(r=>({...r,note:commonNote?'':r.note,mentions:commonNote?null:r.mentions,tags:r.tags.filter(id=>!tags.includes(id))}))
  const categories=first.kind==='expense'&&ref===undefined?
    Array.from(Map.groupBy(lines,r=>r.ref),([id,group])=>({id,totals:sums(group)})):[]
  return {ref,when,by,account,sourceTime,notes,parts,categories,totals:sums(lines)}
})
</script>
<template>
  <div class="line-list" :class="{split,detail}">
    <div v-if="split" class="split-head">
      <strong v-if="split.ref" :title="path(split.ref)">{{label(split.ref)}}</strong>
      <AccountName v-if="split.account" :account="split.account"/>
      <small v-if="split.when">{{operationTime(split.when)}}</small>
      <small v-if="split.by" class="inline">
        <img v-if="items[split.by]?.icon" class="avatar" :src="icon(items[split.by].icon)" alt="">{{label(split.by)}}
      </small>
      <small v-if="split.sourceTime" class="inline original-time"><Icon name="time" :size="14"/>{{split.sourceTime}}</small>
      <LineNotes v-if="split.notes.length" :rows="split.notes"/>
    </div>
    <div v-for="(r,i) of rows" :key="r.id" class="line">
      <div v-if="split" class="row-info">
        <LineNotes :rows="[split.parts[i]]"/>
        <span v-if="!split.parts[i].note&&!split.parts[i].tags.length&&split.ref&&split.account&&split.when&&split.by" class="muted">Позиция {{i+1}}</span>
        <small class="inline wrap">
          <span v-if="!split.ref&&r.ref" :title="path(r.ref)">{{label(r.ref)}}</span>
          <AccountName v-if="!split.account" :account="r.account"/>
          <span v-if="!split.when">{{operationTime(r.when)}}</span>
          <span v-if="!split.by&&r.authors.length" class="inline">
            <img v-if="items[r.authors[0]]?.icon" class="avatar" :src="icon(items[r.authors[0]].icon)" alt="">{{label(r.authors[0])}}
          </span>
        </small>
        <small v-if="!split.sourceTime&&r.sourceTime" class="inline original-time"><Icon name="time" :size="14"/>{{r.sourceTime}}</small>
      </div>
      <div v-else class="row-info">
        <strong class="op-title">
          <span v-if="!r.to">{{r.ref?path(r.ref):singular[r.kind]}}</span>
          <AccountName :account="r.account" :class="{subtle:!r.to}"/>
          <AccountName v-if="r.to&&r.to.account!==r.account" :account="r.to.account" arrow="→"/>
        </strong>
        <template v-if="r.to">
          <div class="inline wrap pair-amount">
            <template v-if="r.to.asset!==r.asset">
              <Money :n="r.minor" :asset="r.asset" flow/>
              <span class="inline"><span class="muted">→</span><Money :n="r.to.minor" :asset="r.to.asset" flow/></span>
            </template>
            <Money v-else :n="r.minor" :asset="r.asset" absolute/>
          </div>
          <small v-if="r.rate" class="mint">{{r.rate}}</small>
          <div v-if="r.fee" class="pair-fee">
            <div class="between wrap">
              <span>Комиссия<span v-if="r.feeCategory"> · {{r.feeCategory}}</span></span>
              <Money :n="r.fee.minor" :asset="r.fee.asset"/>
            </div>
            <small class="inline wrap"><AccountName :account="r.fee.account"/>{{r.feeAuthor}}</small>
            <LineNotes :rows="[r.fee]" :historical="historical"/>
          </div>
        </template>
        <LineNotes :rows="r.parts" :historical="historical"/>
        <small class="inline wrap">{{hideTime||r.kind==='opening'?'':operationTime(r.when)}}
          <span v-for="id in r.authors" :key="id" class="inline">
            <img v-if="items[id]?.icon" class="avatar" :src="icon(items[id].icon)" alt="">{{label(id)}}
          </span>
        </small>
        <small v-if="r.sourceTime" class="inline original-time"><Icon name="time" :size="14"/>{{r.sourceTime}}</small>
      </div>
      <Money v-if="!r.to" :n="r.minor" :asset="r.asset" signed :class="{positive:BigInt(r.minor)>0n}"/>
    </div>
    <footer v-if="split" class="split-summary">
      <section v-if="split.categories.length" class="subtotals">
        <h3>По категориям</h3>
        <div v-for="g of split.categories" :key="g.id||''" class="between">
          <span :title="path(g.id)">{{label(g.id)||singular.expense}}</span>
          <span class="split-values"><Money v-for="(n,c) in g.totals" :key="c" :n="n" absolute :asset="String(c)"/></span>
        </div>
      </section>
      <div class="totalsRow">
        <strong>Итого</strong>
        <span class="split-values"><Money v-for="(n,c) in split.totals" :key="c" :n="n" :asset="String(c)" signed/></span>
      </div>
    </footer>
  </div>
</template>
