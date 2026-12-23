<script setup lang="ts">
import {computed} from 'vue'
import {hidden,icon,items,label,operationTime,originalTime,pairedLines,path,singular,units,type Line} from './model'
import {exchangeRate,sums} from './money'
import AccountName from './AccountName.vue'
import Icon from './Icon.vue'
import Money from './Money.vue'
const p=defineProps<{lines:Line[];detail?:boolean;historical?:boolean}>()
const author=(id:string)=>p.historical?id:items.value[id]?.assigned_to||id
function display(r:Line,to?:Line,fee?:Line){
  const parts=to?[r,to]:[r]
  const note=[...new Set(parts.map(o=>o.note).filter(Boolean))].join('\n')
  const tags=[...new Set(parts.flatMap(o=>o.tags))]
  const authors=[...new Set(parts.map(o=>o.author).filter(Boolean).map(author))]
  const feeAuthor=fee?.author&&author(fee.author)
  const feeCategory=fee&&path(fee.ref)
  const rate=to&&to.asset!==r.asset&&p.detail&&!hidden.value&&units.value[r.asset]&&units.value[to.asset]
    ?exchangeRate(-BigInt(r.minor),units.value[r.asset],BigInt(to.minor),units.value[to.asset]):''
  return {...r,to,fee,note,tags,authors,rate,sourceTime:p.detail&&r.kind!=='opening'?originalTime(r):'',
    feeAuthor:feeAuthor&&!authors.includes(feeAuthor)?label(feeAuthor):'',
    feeCategory:feeCategory==='Комиссия'?'':feeCategory}
}
const rows=computed(()=>{
  const pair=pairedLines(p.lines)
  return pair?[display(pair.from,pair.to,pair.fee)]:p.lines.map(r=>display(r))
})
const split=computed(()=>p.detail&&rows.value.length>1)
const grouped=computed(()=>{
  const out=new Map<string,{ref:string;asset:string;n:bigint}>()
  if(!split.value||p.lines[0].kind!=='expense')return []
  for(const r of p.lines){
    const key=r.ref+'_'+r.asset
    const item=out.get(key)||{ref:r.ref!,asset:r.asset,n:0n}
    item.n+=BigInt(r.minor);out.set(key,item)
  }
  return [...out.values()]
})
</script>
<template>
  <div class="line-list">
    <div v-for="r of rows" :key="r.id" class="line">
      <div class="row-info">
        <strong class="op-title">
          <span v-if="!r.to">{{r.ref?path(r.ref):singular[r.kind]}}</span>
          <AccountName :account="r.account" :class="{subtle:!r.to}"/>
          <AccountName v-if="r.to&&r.to.account!==r.account" :account="r.to.account" arrow="→"/>
        </strong>
        <template v-if="r.to">
          <div class="inline wrap pair-amount">
            <Money :n="r.minor" :asset="r.asset" absolute/>
            <span v-if="r.to.asset!==r.asset" class="inline"><span class="muted">→</span><Money :n="r.to.minor" :asset="r.to.asset"/></span>
          </div>
          <small v-if="r.rate" class="mint">{{r.rate}}</small>
          <div v-if="r.fee" class="pair-fee">
            <div class="between wrap">
              <span>Комиссия<span v-if="r.feeCategory"> · {{r.feeCategory}}</span></span>
              <Money :n="r.fee.minor" :asset="r.fee.asset"/>
            </div>
            <small class="inline wrap"><AccountName :account="r.fee.account"/>{{r.feeAuthor}}</small>
            <span v-if="r.fee.note" class="note">{{r.fee.note}}</span>
            <small v-if="r.fee.tags.length" class="metatags">{{r.fee.tags.map(label).join(' · ')}}</small>
          </div>
        </template>
        <span v-if="r.note" class="note">{{r.note}}</span>
        <small v-if="r.tags.length" class="metatags">{{r.tags.map(label).join(' · ')}}</small>
        <small class="inline wrap">{{r.kind==='opening'?'':operationTime(r.when)}}
          <span v-for="id in r.authors" :key="id" class="inline">
            <img v-if="items[id]?.icon" class="avatar" :src="icon(items[id].icon)" alt="">{{label(id)}}
          </span>
        </small>
        <small v-if="r.sourceTime" class="inline original-time"><Icon name="time" :size="14"/>{{r.sourceTime}}</small>
      </div>
      <Money v-if="!r.to" :n="r.minor" :asset="r.asset" signed :class="{positive:BigInt(r.minor)>0n}"/>
    </div>
    <div v-if="grouped.length" class="subtotals">
      <div class="between" v-for="g of grouped" :key="g.ref+'-'+g.asset">{{label(g.ref)}} <Money :n="g.n" absolute :asset="g.asset"/></div>
    </div>
  </div>
  <div class="totalsRow" v-if="split">
    Итого <Money v-for="(n,c) in sums(lines)" :key="c" :n="n" :asset="String(c)" signed/>
  </div>
</template>
