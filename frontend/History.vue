<script setup lang="ts">
import {ref,watch} from 'vue'
import {prefs} from './model'
import {useData} from './useData'
import Changes from './Changes.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'
const p=defineProps<{op?:string}>()
const offset=ref(0),timeOnly=ref(false)
watch(()=>prefs.fineTime,on=>{if(!on)timeOnly.value=false})
watch(timeOnly,()=>offset.value=0)
const {data,error,loading}=useData('history',()=>({op:p.op,offset:offset.value,timeOnly:timeOnly.value}))
</script>
<template>
  <section class="history" :class="{panel:!op}" :aria-busy="loading">
    <div v-if="!op" class="inline section-title"><h2>История правок</h2><span v-if="data" class="count">{{data.changeCount}}</span></div>
    <label v-if="!op&&prefs.fineTime" class="inline"><input v-model="timeOnly" type="checkbox">Только правки времени</label>
    <Notice :error="error"/>
    <div class="empty" v-if="!data?.changeCount&&!error">{{loading?'Загрузка…':'Здесь пока нет правок'}}</div>
    <template v-if="data">
      <Changes :rows="data.changes"/>
      <Pager :total="data.changeCount" :model-value="offset" @update:model-value="offset=$event;($el as HTMLElement).scrollIntoView()"/>
    </template>
  </section>
</template>
