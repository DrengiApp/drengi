<script setup lang="ts">
import {currencyList,type firstBookFields} from './model'
import Picker from './Picker.vue'

defineProps<{busy:boolean}>()
const fields=defineModel<ReturnType<typeof firstBookFields>>({required:true})
</script>

<template>
  <div class="field">
    <label for="budget-name">Название бюджета</label>
    <input id="budget-name" name="budget" v-model="fields.name" required maxlength="80" pattern=".*\S.*" autocomplete="off">
  </div>
  <div class="field">
    <label for="budget-profile">Моё имя в бюджете</label>
    <input id="budget-profile" name="profile" v-model="fields.profile" required maxlength="80" pattern=".*\S.*"
      autocomplete="nickname" aria-describedby="budget-profile-hint">
    <small id="budget-profile-hint">Это имя увидят те, кого ты пригласишь.</small>
  </div>
  <div class="field">
    <span>Основная валюта</span>
    <Picker v-model="fields.main" label="Основная валюта" :options="currencyList" :disabled="busy"/>
  </div>
  <small>Начнёшь с пустого журнала и двух счетов — «Наличные» и «Карта».</small>
</template>
