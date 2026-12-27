<script setup lang="ts">
import {initial,useView,card,closeCard,showCard} from './navigation'
import {ref,watch,nextTick} from 'vue'
import {prefs} from './model'
import {useData} from './useData'
import Changes from './Changes.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'
const p=defineProps<{op?:string}>()
const offset=ref(!p.op&&initial.value.offset||0),timeOnly=ref(!p.op&&!!initial.value.timeOnly)
if(!p.op)useView(()=>({offset:offset.value,timeOnly:timeOnly.value}))
const wanted=!p.op&&card.value.change||undefined
watch(()=>prefs.fineTime,on=>{if(!on)timeOnly.value=false})
watch(timeOnly,()=>{offset.value=0;if(!p.op&&card.value.change)showCard({},true)})
const {data,error,loading}=useData('history',()=>({op:p.op,offset:offset.value,timeOnly:timeOnly.value,
  change:wanted&&offset.value===(initial.value.offset||0)&&!p.op?card.value.change:undefined}))
watch(data,v=>{
  if(v?.offset!==undefined)offset.value=v.offset
  if(!p.op&&v&&card.value.change)nextTick(()=>document.querySelector('.history .change[open]')?.scrollIntoView({block:'nearest'}))
})
function change(id:number){
  if(card.value.change===id)closeCard()
  else showCard({change:id},!!card.value.change)
}
</script>
<template>
  <section class="history" :class="{panel:!op}" :aria-busy="loading">
    <div v-if="!op" class="inline section-title"><h2>История правок</h2><span v-if="data" class="count">{{data.changeCount}}</span></div>
    <label v-if="!op&&(prefs.fineTime||timeOnly)" class="inline"><input v-model="timeOnly" type="checkbox">Только правки времени</label>
    <Notice :error="error"/>
    <div class="empty" v-if="!data?.changeCount&&!error">{{loading?'Загрузка…':'Здесь пока нет правок'}}</div>
    <template v-if="data">
      <Changes :rows="data.changes" :selected="op?undefined:card.change||0" @open="change"/>
      <Pager :total="data.changeCount" :model-value="offset" @update:model-value="!op&&card.change&&showCard({},true);offset=$event;($el as HTMLElement).scrollIntoView()"/>
    </template>
  </section>
</template>
