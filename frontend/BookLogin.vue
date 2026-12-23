<script setup lang="ts">
import {ref,useId} from 'vue'

const login=defineModel<string>({required:true})
defineProps<{assigned?:boolean;locked?:boolean;busy:boolean}>()
const id=useId(), invalid=ref(false)
const origin=location.origin
</script>
<template>
  <div class="field">
    <label :for="id">Логин бюджета</label>
    <small :id="id+'-hint'">
      <template v-if="!locked">
        <template v-if="!assigned">Необязательно. </template>До 64 знаков. Начни с латинской буквы или цифры, дальше можно также «-» и «_».
      </template>
      <template v-if="assigned"> Прежние адреса продолжат работать.</template>
    </small>
    <input :id="id" name="bookLogin" v-model="login" :required="assigned" :readonly="locked" :disabled="busy"
      maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,63}" placeholder="Например, family"
      autocomplete="off" autocapitalize="none" autocorrect="off" :spellcheck="false"
      :aria-describedby="id+'-hint'" :aria-invalid="invalid||undefined" @invalid="invalid=true" @input="invalid=false">
    <small v-if="login">{{origin}}/?book={{login.toLowerCase()}}</small>
  </div>
</template>
