<script setup lang="ts">
defineProps<{error:string;loading?:boolean;empty?:boolean}>()
</script>
<template>
  <p class="warn" role="alert" v-if="error">{{error}}</p>
  <div v-else-if="empty" class="empty" role="status">{{loading?'Загрузка…':'Операций по выбранным условиям нет'}}</div>
</template>
