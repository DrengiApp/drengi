<script setup lang="ts">
import Money from './Money.vue'
defineProps<{n?:string|null;asset:string}>()
</script>
<template>
  <button v-if="n!==undefined" class="excluded-amount" title="Показать только исключительные операции">
    Исключено <span v-if="n===null" class="incomplete">· нет курса</span>
    <template v-else><span v-if="n==='0'">&lt; </span><Money :n="n==='0'?'1':n" :asset="asset" absolute/></template>
  </button>
</template>
