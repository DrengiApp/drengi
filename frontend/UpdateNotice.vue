<script setup lang="ts">
import {computed,ref} from 'vue'
import {build,displayVersion,version} from './extension'
import {serverBuild} from './model'
import Icon from './Icon.vue'

defineProps<{draft?:boolean;busy?:boolean}>()
const later=ref('')
const target=computed(()=>displayVersion(serverBuild.value))
function reload(){location.reload()}
</script>

<template>
  <aside v-if="serverBuild && serverBuild!==build && serverBuild!==later" class="update-notice flex wrap">
    <div role="status">
      <strong>{{target===version?'Дреньги обновились':'Доступна версия '+target}}</strong>
      <p v-if="draft">Сначала сохрани операцию или очисти форму.</p>
    </div>
    <div class="inline wrap">
      <button class="link" :disabled="draft||busy" @click="reload"><Icon name="refresh" :size="17"/>Обновить</button>
      <button class="link muted" @click="later=serverBuild">Позже</button>
    </div>
  </aside>
</template>

<style scoped>
.update-notice {background:var(--soft);border-radius:12px;padding:4px 14px;gap:0 16px}
.update-notice.frame {margin-top:12px}
.update-notice [role=status] {flex:1 1 185px;padding-block:6px;overflow-wrap:anywhere}
.update-notice .inline {gap:0 16px}
.update-notice p {font-size:.92rem}
.update-notice button {min-height:44px}
</style>
