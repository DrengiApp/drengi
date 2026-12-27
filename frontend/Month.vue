<script setup lang="ts">
import {computed} from 'vue'
import {exceptionTags,hidden,mainAsset,period,prefs,viewToday as today} from './model'
import {share} from './money'
import {useData} from './useData'
import Icon from './Icon.vue'
import Money from './Money.vue'
import ExcludedAmount from './ExcludedAmount.vue'
import {destination} from './navigation'
const {data,error}=useData('report',()=>prefs.monthFolded?null:{...period(),step:'day',target:mainAsset.value,
  exceptions:exceptionTags.value.length?'exclude':undefined})
function report(only=false){return destination('report',{target:mainAsset.value,mode:'historical',exceptions:only?'only':undefined})}
const title=computed(()=>new Date(today.value+'T12:00Z').toLocaleDateString('ru',{month:'long',timeZone:'UTC'}))
const figures=computed(()=>{
  const days=Array<bigint>(Number(today.value.slice(-2))).fill(0n)
  let expense=0n,income=0n
  for(const row of data.value?.groups||[]){
    if(row.kind==='expense'){
      expense-=BigInt(row.minor)
      days[Number(row.period.slice(-2))-1]-=BigInt(row.minor)
    }else if(row.kind==='income') income+=BigInt(row.minor)
  }
  const max=days.reduce((a,b)=>a>b?a:b,1n)
  return {expense,income,days:days.map(n=>share(n,max))}
})
</script>
<template>
  <section class="month-teaser" aria-label="Сводка за месяц">
    <div class="between">
      <button class="inline month-name" :aria-expanded="!prefs.monthFolded" @click="prefs.monthFolded=!prefs.monthFolded">
        <Icon :name="prefs.monthFolded?'next':'down'" :size="15"/>{{title}}
      </button>
      <button class="iconbtn" aria-label="Убрать сводку за месяц" title="Убрать сводку за месяц" @click="prefs.month=false"><Icon name="close" :size="16"/></button>
    </div>
    <template v-if="!prefs.monthFolded">
      <div v-if="data" class="month-info">
        <a class="month-main" v-bind="report()" aria-label="Отчёт за месяц">
          <span class="between">Расходы<Icon name="expense" :size="15"/></span>
          <Money class="featured" :asset="mainAsset" :n="figures.expense"/>
          <span class="mini-chart" aria-hidden="true" v-if="!hidden">
            <i v-for="(y,i) in figures.days" :key="i" :style="{height:y+'%'}"></i>
          </span>
        </a>
        <ExcludedAmount :asset="mainAsset" :n="data.excluded?.expense" v-bind="report(true)"/>
        <a class="month-main income-line" v-bind="report()">
          Доходы
          <Money :asset="mainAsset" :n="figures.income" class="positive"/>
        </a>
        <ExcludedAmount :asset="mainAsset" :n="data.excluded?.income" v-bind="report(true)"/>
        <small v-if="data.missing.length" class="incomplete">Учтены не все валюты</small>
      </div>
      <small v-else-if="error">{{error}}</small>
    </template>
  </section>
</template>
