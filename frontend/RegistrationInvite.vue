<script setup lang="ts">
import type {InstallationInvite} from './model'
defineProps<{invite:InstallationInvite}>()
</script>
<template>
  <div class="field">
    <h1>Приглашение в Дреньги</h1>
    <small v-if="invite.name">Привет, <bdi>{{invite.name}}</bdi>!</small>
  </div>
  <p>Ты начнёшь с пустого списка бюджетов.
    {{invite.canCreateBook?'Свой бюджет можно создать сразу после регистрации.':'Чтобы начать учёт, понадобится отдельное приглашение в бюджет.'}}
  </p>
  <small v-if="invite.canInviteUser">В бюджеты, где ты администратор, ты сможешь приглашать новых пользователей.</small>
</template>
<style scoped>
bdi {overflow-wrap:anywhere}
</style>
