<script setup lang="ts">
import {computed} from 'vue'
import {favoriteAccounts,path,toggleFavorite} from './model'
import Icon from './Icon.vue'

const p=defineProps<{id:string}>()
const active=computed(()=>favoriteAccounts.value.includes(p.id))
</script>

<template>
  <button type="button" class="iconbtn favorite" :aria-label="'Избранное · '+path(id)" :aria-pressed="active"
    :title="active?'Убрать из моего избранного':'Добавить в моё избранное'" @mousedown.prevent @click.stop="toggleFavorite(id)">
    <Icon name="star" :size="17"/>
  </button>
</template>
