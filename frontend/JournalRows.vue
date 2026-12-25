<script setup lang="ts">
import {computed,useId} from 'vue'
import {formatDay,label,pairedLines,prefs,recordedTime,same,sharedValue,singular, type Line} from './model'
import {sums} from './money'
import Icon from './Icon.vue'
import AccountName from './AccountName.vue'
import Money from './Money.vue'
import LineNotes from './LineNotes.vue'
const p=defineProps<{rows:Line[][];dated?:boolean;target?:string;tag?:string}>()
const prefix=useId()
const emit=defineEmits<{open:[id:string]}>()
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
    return {a:fee,k:'expense' as const,main:label(fee.ref),accounts:[fee.account],notes:[fee],group:notes,
      paired:false,split:false,when,newDate:p.dated && (!i||p.rows[i-1][0].when.slice(0,10)!==when.slice(0,10)),sums:sums([fee]),value}
  }
  const split=!paired && shown.length>1
  const article=label(split?sharedValue(shown,r=>r.ref):a.ref)
  const title=article||(split&&k==='expense'?'Покупка':singular[k])
  const main=paired?'':split?title+' · '+shown.length+' поз.':title
  const accounts=k==='transfer'?[a.account,b!.account]:split?[...new Set(shown.map(r=>r.account))]:[a.account]
  const group=split&&!article?[...new Set(shown.map(o=>label(o.ref)))].join(' · '):''
  const newDate=p.dated && (!i || p.rows[i-1].filter(same).map(r=>r.when).sort().at(-1)?.slice(0,10)!==when.slice(0,10))
  return {a,b,k,fee:p.tag&&fee&&!same(fee)?undefined:fee,split,paired,main,accounts,notes:hits,group,when,newDate,
    partial:!paired&&hits.length<rows.length,sums:sums(hits),value}
}))
</script>
<template>
  <div class="journal-rows">
    <template v-for="o in display" :key="o.a.op">
      <h3 v-if="o.newDate" class="divider-title">{{formatDay(o.when,true)}}</h3>
      <div class="entry" :id="prefix+'-'+o.a.id" @click="emit('open',o.a.op)">
        <span class="type-marker" :class="o.k"><Icon :name="o.split?'split':o.k"/></span>
        <span class="row-info">
          <button type="button" class="op-title" :aria-labelledby="prefix+'-'+o.a.id">
            <span v-if="o.main">{{o.main}}</span>
            <AccountName v-for="(id,i) in o.accounts" :key="id" :account="id" :arrow="o.paired&&i>0?'→':undefined" :class="{subtle:!o.paired}"/>
          </button>
          <LineNotes :rows="o.notes" separator=", " :fallback="o.group"/>
          <small v-if="prefs.fineTime && dated" class="recorded-time">{{recordedTime(o.notes.find(line=>line.when===o.when)!)}}</small>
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
        <time>{{o.when.slice(11,prefs.fineTime?19:16)}}</time>
      </div>
    </template>
  </div>
</template>
