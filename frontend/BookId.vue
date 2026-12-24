<script setup lang="ts">
import {ref,useId} from 'vue'

const bookId=defineModel<string>({required:true})
defineProps<{existing?:boolean;locked?:boolean;busy:boolean}>()
const id=useId(), invalid=ref(false)
const origin=location.origin
</script>
<template>
  <div class="field">
    <label :for="id">ID бюджета</label>
    <small :id="id+'-hint'">
      <template v-if="!locked">
        <template v-if="!existing">Если оставить поле пустым, ID появится автоматически. </template>До 64 знаков. Начни с латинской буквы или цифры, дальше можно также «-» и «_».
      </template>
      <template v-if="existing"> Прежние ссылки продолжат работать.</template>
    </small>
    <input :id="id" name="bookId" v-model="bookId" :required="existing" :readonly="locked" :disabled="busy"
      maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,63}" placeholder="Например, family"
      autocomplete="off" autocapitalize="none" autocorrect="off" :spellcheck="false"
      :aria-describedby="id+'-hint'" :aria-invalid="invalid||undefined" @invalid="invalid=true" @input="invalid=false">
    <small v-if="bookId">{{origin}}/?book={{bookId.toLowerCase()}}</small>
  </div>
</template>
