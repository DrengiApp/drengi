<script setup lang="ts">
import {computed} from 'vue'
import {formatDay,kindOf,label,same,singular, type Line} from './model'
import {sums} from './money'
import Icon from './Icon.vue'
import AccountName from './AccountName.vue'
import Money from './Money.vue'
const p=defineProps<{rows:Line[][];dated?:boolean;target?:string}>()
const emit=defineEmits<{open:[id:string]}>()
const display=computed(()=>p.rows.map((rows,i)=>{
  const k=kindOf(rows), when=rows.filter(same).map(r=>r.when).sort().at(-1)!
  const paired=k==='transfer'||k==='exchange'
  const a=paired?rows.find(o=>o.kind===k && BigInt(o.minor)<0n)!:rows[0]
  const b=paired?rows.find(o=>o.kind===k && BigInt(o.minor)>0n)!:null
  const fee=paired?rows.find(o=>o.kind==='expense'):null
  const hits=rows.filter(same)
  const value=!p.target||hits.every(r=>r.asset===p.target)?undefined:hits.some(r=>r.converted==null)?null:
    hits.reduce((n,r)=>n+BigInt(r.converted!),0n)
  if(fee && same(fee) && !same(a) && b && !same(b)){
    const notes=k==='exchange'?'Обмен валют · '+label(a.account):'Комиссия · '+label(a.account)+' → '+label(b.account)
    return {a:fee,k:'expense' as const,main:label(fee.ref),accounts:[fee.account],notes,tags:fee.tags,
      paired:false,split:false,when,newDate:p.dated && (!i||p.rows[i-1][0].when.slice(0,10)!==when.slice(0,10)),sums:sums([fee]),value}
  }
  const split=!paired && rows.length>1
  const main=paired?'':split?(k==='expense'?'Покупка':'Доход')+' · '+rows.length+' поз.':label(a.ref)||singular[k]
  const accounts=k==='transfer'?[a.account,b!.account]:split?[...new Set(rows.map(r=>r.account))]:[a.account]
  const notes=[...new Set(rows.filter(r=>!paired||r.kind===k).map(r=>r.note).filter(Boolean))].join(', ')
  const group=split?[...new Set(rows.map(o=>label(o.ref)))].join(' · '):''
  const newDate=p.dated && (!i || p.rows[i-1].filter(same).map(r=>r.when).sort().at(-1)?.slice(0,10)!==when.slice(0,10))
  const tags=[...new Set(hits.flatMap(r=>r.tags))]
  return {a,b,k,fee,split,paired,main,accounts,notes,tags,group,when,newDate,partial:split&&rows.some(r=>!same(r)),sums:sums(hits),value}
}))
</script>
<template>
  <div class="journal-rows">
    <template v-for="o in display" :key="o.a.op">
      <h3 v-if="o.newDate" class="divider-title">{{formatDay(o.when,true)}}</h3>
      <button class="entry" @click="emit('open',o.a.op)">
        <span class="type-marker" :class="o.k"><Icon :name="o.split?'split':o.k"/></span>
        <span class="row-info">
          <strong class="op-title">
            <span v-if="o.main">{{o.main}}</span>
            <AccountName v-for="(id,i) in o.accounts" :key="id" :account="id" :arrow="o.paired&&i>0?'→':undefined" :class="{subtle:!o.paired}"/>
          </strong>
          <span class="note" v-if="o.notes||o.group">{{o.notes||o.group}}</span>
          <span class="metatags" v-if="o.tags.length">{{o.tags.map(label).join(' · ')}}</span>
        </span>
        <span class="entry-value">
          <template v-if="o.paired">
            <Money :n="o.a.minor" :asset="o.a.asset" absolute/>
            <small v-if="o.b && o.b.asset!==o.a.asset">→ <Money :n="o.b.minor" :asset="o.b.asset"/></small>
            <small v-if="o.fee">комиссия <Money :n="o.fee.minor" :asset="o.fee.asset" absolute/></small>
          </template>
          <template v-else>
            <template v-if="target&&o.value!==undefined">
              <Money v-if="o.value!==null" :n="o.value" :asset="target" :class="{positive:o.k==='income'}" signed/>
              <small v-else class="incomplete">Нет курса</small>
              <small v-for="(n,c) of o.sums" :key="c"><Money :n="n" :asset="String(c)" signed/></small>
            </template>
            <Money v-else v-for="(n,c) of o.sums" :key="c" :n="n" :asset="String(c)" :class="{positive:o.k==='income'}" signed/>
            <small v-if="o.partial">по фильтру</small>
          </template>
        </span>
        <time>{{o.when.slice(11,16)}}</time>
      </button>
    </template>
  </div>
</template>
