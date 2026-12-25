<script setup lang="ts">
import {computed} from 'vue'
import {canFavorite,favoriteFields,favoriteName,prefs,toggleFavorite,type FavoriteKind} from './model'
import Icon from './Icon.vue'

const p=defineProps<{kind:FavoriteKind;id:string}>()
const active=computed(()=>prefs[favoriteFields[p.kind]].includes(p.id))
</script>

<template>
  <button v-if="canFavorite(kind,id)" type="button" class="iconbtn favorite" :aria-label="'Избранное · '+favoriteName(kind,id)" :aria-pressed="active"
    :title="active?'Убрать из моего избранного':'Добавить в моё избранное'" @mousedown.prevent @click.stop="toggleFavorite(kind,id)">
    <Icon name="star" :size="17"/>
  </button>
</template>
