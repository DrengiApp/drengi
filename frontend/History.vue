<script setup lang="ts">
import {ref} from 'vue'
import {useData} from './useData'
import Changes from './Changes.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'
const offset=ref(0)
const {data,error,loading}=useData('history',()=>({offset:offset.value}))
</script>
<template>
  <section class="panel history">
    <div class="inline section-title"><h2>История правок</h2><span v-if="data" class="count">{{data.changeCount}}</span></div>
    <Notice :error="error"/>
    <div class="empty" v-if="!data?.changeCount&&!error">{{loading?'Загрузка…':'Здесь пока нет правок'}}</div>
    <template v-if="data">
      <Changes :rows="data.changes"/>
      <Pager :total="data.changeCount" :model-value="offset" @update:model-value="offset=$event;($el as HTMLElement).scrollIntoView()"/>
    </template>
  </section>
</template>
