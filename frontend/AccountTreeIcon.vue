<script setup lang="ts">
import {computed} from 'vue'
import {excludedFolder,icon} from './model'
import type {TreeRow} from './tree'
import Icon from './Icon.vue'
const p=defineProps<{row:TreeRow}>()
const src=computed(()=>icon(p.row.icon))
</script>
<template>
  <img v-if="src" :src="src" alt="" draggable="false">
  <Icon v-else :name="row.id===excludedFolder.id?'mask':row.folder?'folder':'wallet'" :size="20"/>
</template>
