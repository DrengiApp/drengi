<script setup lang="ts">
import {computed,onActivated,onDeactivated,ref,watch} from 'vue'
import {cutLabel,type Filters,type Go} from './model'
import {activeLink,amountUnit,linked,requestSync} from './debts'
import Icon from './Icon.vue'
import Money from './Money.vue'

const p=defineProps<{filters:Filters;go:Go;sync?:boolean}>()
const active=ref(true)
onActivated(()=>active.value=true)
onDeactivated(()=>active.value=false)
const link=computed(()=>linked.value[p.filters.account||''])
watch(()=>active.value&&p.sync&&link.value?.origin&&link.value.id,id=>{
  if(id&&activeLink(link.value))void requestSync(link.value).catch(()=>{})
},{immediate:true})
function open(){
  const {account,from,to}=p.filters
  p.go('settlements',{account,from,to})
}
</script>
<template>
  <button v-if="activeLink(link)" class="debt-strip between wrap" @click="open">
    <span class="inline wrap" :class="{incomplete:link.equal===false}">
      <span v-if="link.equal===false">{{link.asOf?'На '+cutLabel(link.asOf):link.stale?'При последнем обновлении':'Сейчас'}} разница</span>
      <Money v-for="(d,i) in link.differences" :key="i" :n="d.minor" :asset="amountUnit(d)" signed/>
      <span v-if="link.equal===true">{{link.asOf?'На '+cutLabel(link.asOf)+' остатки совпадали':link.stale?'При последнем обновлении остатки совпадали':'Сейчас остатки совпадают'}}</span>
      <span v-if="link.equal===null">Ожидаем встречные данные</span>
      <small v-if="link.stale">Данные старше часа</small>
    </span>
    <span class="inline mint">Взаиморасчёты<Icon name="next" :size="14"/></span>
  </button>
</template>
