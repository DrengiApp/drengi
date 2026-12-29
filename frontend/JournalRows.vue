<script setup lang="ts">
import {details,rowLinks} from './navigation'
import {computed,useId} from 'vue'
import {formatDay,label,pairedLines,prefs,recordedTime,same,sharedValue,singular, type Line} from './model'
import {sums} from './money'
import Icon from './Icon.vue'
import AccountName from './AccountName.vue'
import Money from './Money.vue'
import LineNotes from './LineNotes.vue'
const p=defineProps<{rows:Line[][];highlight?:string;dated?:boolean;target?:string;tag?:string}>()
const prefix=useId()
function accounts(rows:Line[],fee?:Line){
  return Array.from(Map.groupBy(rows,r=>r.account),([id,lines])=>({
    id,feeOnly:lines[0]===fee,
    balances:lines[0].running===undefined?undefined:new Map(lines.map(r=>[r.asset,r.running!]))
  }))
}
const display=computed(()=>p.rows.map((rows,i)=>{
  const pair=pairedLines(rows), paired=!!pair
  const hits=rows.filter(same)
  const shown=p.tag?hits:rows
  const a=pair?.from||shown[0], b=pair?.to, fee=pair?.fee, k=a.kind
  const when=hits.map(r=>r.when).sort().at(-1)!
  const value=!p.target||hits.every(r=>r.asset===p.target)?undefined:hits.some(r=>r.converted==null)?null:
    hits.reduce((n,r)=>n+BigInt(r.converted!),0n)
  if(fee && same(fee) && !same(a) && b && !same(b)){
    const notes=k==='exchange'?'Обмен валют · '+label(a.account):'Комиссия · '+label(a.account)+' → '+label(b.account)
    return {a:fee,k:'expense' as const,main:label(fee.ref),accounts:accounts([fee]),notes:[fee],group:notes,
      paired:false,split:false,when,newDate:p.dated && (!i||p.rows[i-1][0].when.slice(0,10)!==when.slice(0,10)),sums:sums([fee]),value}
  }
  const split=!paired && shown.length>1
  const article=label(split?sharedValue(shown,r=>r.ref):a.ref)
  const title=article||(split&&k==='expense'?'Покупка':singular[k])
  const main=paired?'':split?title+' · '+shown.length+' поз.':title
  const shownFee=p.tag&&fee&&!same(fee)?undefined:fee
  const parts=pair?[pair.from,pair.to]:shown
  if(pair&&shownFee?.running!==undefined)parts.push(shownFee)
  const group=split&&!article?[...new Set(shown.map(o=>label(o.ref)))].join(' · '):''
  const newDate=p.dated && (!i || p.rows[i-1].filter(same).map(r=>r.when).sort().at(-1)?.slice(0,10)!==when.slice(0,10))
  return {a,b,k,fee:shownFee,split,paired,main,accounts:accounts(parts,shownFee),notes:hits,group,when,newDate,
    partial:!paired&&hits.length<rows.length,sums:sums(hits),value}
}))
</script>
<template>
  <div class="journal-rows">
    <template v-for="o in display" :key="o.a.op">
      <h3 v-if="o.newDate" class="divider-title">{{formatDay(o.when,true)}}</h3>
      <div class="entry" :class="{highlight:highlight===o.a.op}" :id="prefix+'-'+o.a.id" v-bind="rowLinks">
        <span class="type-marker" :class="o.k"><Icon :name="o.split?'split':o.k"/></span>
        <span class="row-info">
          <a v-bind="details({op:o.a.op})" @click.stop class="op-title" :aria-labelledby="prefix+'-'+o.a.id">
            <span v-if="o.main">{{o.main}}</span>
            <AccountName v-for="({id,balances,feeOnly},i) in o.accounts" :key="id" :account="id"
              :arrow="o.k==='transfer'&&i===1?'→':undefined" :class="{subtle:!o.paired||feeOnly}">
              <small v-if="balances" class="journal-remaining">
                <span v-for="([asset,n],j) of balances" :key="asset">{{j?'·':feeOnly?'После комиссии':'Ост.'}} <Money :n="n" :asset="asset"/></span>
              </small>
            </AccountName>
            <small v-if="o.a.relatedCount" class="inline linked-count" :aria-label="'Связанных операций — '+o.a.relatedCount"><Icon name="link" :size="14"/>{{o.a.relatedCount}}</small>
          </a>
          <LineNotes :rows="o.notes" separator=", " :fallback="o.group"/>
          <small v-if="prefs.fineTime && dated" class="recorded-time">{{recordedTime(o.notes.find(line=>line.when===o.when)!)}}</small>
        </span>
        <span class="entry-value">
          <template v-if="o.paired">
            <template v-if="o.b && o.b.asset!==o.a.asset">
              <Money :n="o.a.minor" :asset="o.a.asset" flow/>
              <Money :n="o.b.minor" :asset="o.b.asset" flow/>
            </template>
            <Money v-else :n="o.a.minor" :asset="o.a.asset" absolute/>
            <small v-if="o.fee">комиссия <Money class="expense" :n="o.fee.minor" :asset="o.fee.asset" absolute/></small>
          </template>
          <template v-else>
            <template v-if="target&&o.value!==undefined">
              <Money v-if="o.value!==null" :n="o.value" :asset="target" :class="o.k" signed/>
              <small v-else class="incomplete">Нет курса</small>
              <small v-for="(n,c) of o.sums" :key="c"><Money :n="n" :asset="String(c)" :class="o.value===null?o.k:undefined" signed/></small>
            </template>
            <Money v-else v-for="(n,c) of o.sums" :key="c" :n="n" :asset="String(c)" :class="o.k" signed/>
            <small v-if="o.partial">по фильтру</small>
          </template>
        </span>
        <time>{{o.when.slice(11,prefs.fineTime?19:16)}}</time>
      </div>
    </template>
  </div>
</template>
