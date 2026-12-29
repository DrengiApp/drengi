<script setup lang="ts">
import type {OAuthRequest} from './model'
import {settingsTitles} from './views'
defineProps<{request?:OAuthRequest;busy:boolean}>()
const duration=defineModel<string>({required:true})
</script>

<template>
  <label class="field">Срок доступа
    <select v-model="duration" :disabled="busy">
      <option v-if="request&&!request.offline" value="once">15 минут без продления</option>
      <option v-if="request" value="30d">30 дней</option>
      <option value="180d">180 дней</option>
      <option value="until_revoked">До отзыва</option>
    </select>
  </label>
  <small aria-live="polite">
    <template v-if="duration==='until_revoked'">Приложение сможет обновлять доступ без ограничения по времени.</template>
    <template v-else-if="duration!=='once'">Приложение сможет обновлять доступ без твоего участия. Срок отсчитывается с момента {{request?'подключения':'подтверждения'}}.</template>
    Отозвать доступ можно в разделе «{{settingsTitles.keys}}».
  </small>
</template>
