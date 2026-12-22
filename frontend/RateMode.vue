<script setup lang="ts">
const current=defineModel<boolean>({required:true})
</script>
<template>
  <div class="segment flex wrap" role="group" aria-label="Курс пересчёта">
    <button type="button" :aria-pressed="!current" @click="current=false">На дату операции</button>
    <button type="button" :aria-pressed="current" @click="current=true">По текущему курсу</button>
  </div>
</template>
