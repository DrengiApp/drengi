<script setup lang="ts">
import Icon from './Icon.vue'
const offset=defineModel<number>({required:true})
defineProps<{total:number}>()
</script>
<template>
  <nav class="pager between" aria-label="Страницы" v-if="total>60 || offset">
    <button class="soft" :disabled="offset<=0" @click="offset-=60"><Icon name="prev" :size="15"/>Назад</button>
    <span>{{offset+1}}–{{Math.min(offset+60,total)}} из {{total.toLocaleString('ru')}}</span>
    <button class="soft" :disabled="offset+60>=total" @click="offset+=60">Далее<Icon name="next" :size="15"/></button>
  </nav>
</template>
