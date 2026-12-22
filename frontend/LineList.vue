<script setup lang="ts">
import {computed} from 'vue'
import {formatDay,icon,items,kindOf,label,path,singular,type Line} from './model'
import AccountName from './AccountName.vue'
import Money from './Money.vue'
const p=defineProps<{lines:Line[];detail?:boolean;historical?:boolean}>()
const author=(id:string)=>p.historical?id:items.value[id]?.assigned_to||id
const grouped=computed(()=>{
  const out=new Map<string,{ref:string;asset:string;n:bigint}>()
  if(!p.detail||p.lines.length<2||kindOf(p.lines)!=='expense')return []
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
    <div v-for="r of lines" :key="r.id" class="line">
      <div class="row-info">
        <strong class="op-title"><span>{{r.ref?path(r.ref):singular[r.kind]}}</span><AccountName :account="r.account" class="subtle"/></strong>
        <span v-if="r.note" class="note">{{r.note}}</span>
        <small class="inline wrap">{{formatDay(r.when,true)}} · {{r.when.slice(11,16)}}
          <span v-if="r.author" class="inline">
            <img v-if="items[author(r.author)]?.icon" class="avatar" :src="icon(items[author(r.author)].icon)" alt="">{{label(author(r.author))}}
          </span>
        </small>
        <small class="metatags" v-if="r.tags.length">{{r.tags.map(label).join(' · ')}}</small>
      </div>
      <Money :n="r.minor" :asset="r.asset" signed :class="{positive:BigInt(r.minor)>0n}"/>
    </div>
    <div v-if="grouped.length" class="subtotals">
      <div class="between" v-for="g of grouped" :key="g.ref+'-'+g.asset">{{label(g.ref)}} <Money :n="g.n" absolute :asset="g.asset"/></div>
    </div>
  </div>
</template>
