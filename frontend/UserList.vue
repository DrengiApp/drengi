<script setup lang="ts">
import {computed,ref} from 'vue'
import {listSearch,telegramLabel,type InstallationRights} from './model'

const props=defineProps<{users:InstallationRights['users']}>()
const selected=defineModel<string[]>()
const query=ref('')
const people=computed(()=>props.users.map(user=>({...user,telegram:user.telegramProfile?telegramLabel(user.telegramProfile):''})))
const matches=computed(()=>{
  const q=listSearch(query.value)
  return q?people.value.filter(user=>q.matches(user.login||user.id)||q.matches(user.telegram)):people.value
})
</script>

<template>
  <input v-if="people.length>6 || people.some(u=>u.telegram)" type="search" v-model="query" aria-label="Поиск по логину или Telegram"
    placeholder="Логин, имя, @username или ID" autocomplete="off" autocapitalize="none" :spellcheck="false" @keydown.enter.prevent>
  <div class="logins">
    <component :is="selected?'label':'div'" v-for="user in matches" :key="user.id" class="flex">
      <input v-if="selected" type="checkbox" v-model="selected" :value="user.id">
      <span v-if="user.login"><bdi>{{user.login}}</bdi><small v-if="user.telegram">Telegram · <bdi>{{user.telegram}}</bdi></small></span>
      <span v-else><bdi v-if="user.telegram">{{user.telegram}}</bdi>
        <small>Только Telegram · ID Дренег <bdi class="user-id" @click.prevent>{{user.id}}</bdi></small>
      </span>
    </component>
    <small v-if="!matches.length">Совпадений нет.</small>
  </div>
</template>

<style scoped>
.logins {max-height:210px;overflow:auto;overscroll-behavior:contain}
.logins .flex {min-height:44px;padding:6px;overflow-wrap:anywhere}
.logins .flex+.flex {border-top:1px solid var(--rule)}
.logins span {min-width:0}
.logins small {display:block}
.user-id {user-select:all}
</style>
