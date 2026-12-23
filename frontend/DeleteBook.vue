<script setup lang="ts">
import {ref} from 'vue'
import {api,Failure,state,type BookDeletion} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const emit=defineEmits<{credentials:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const review=ref<BookDeletion>(),reauth=ref<{passwordOnly:boolean}>()
const allData=ref(false),credentials=ref(false),error=ref('')
async function request(confirm?:string){
  if(busy.value)return
  busy.value=true;error.value='';credentials.value=false;reauth.value=undefined
  try{
    const result=await api('deleteBook',confirm?{confirm,allData:allData.value}:{})
    if(!result.deleted){
      review.value=result
      allData.value=false
    }
  }catch(e){
    review.value=undefined
    if(e instanceof Failure && e.extras.step==='reauth'){
      reauth.value={passwordOnly:!!e.extras.passwordOnly}
    }else{
      credentials.value=e instanceof Failure && e.extras.step==='credentials'
      error.value=(e as Error).message
    }
  }finally{busy.value=false}
}
</script>

<template>
  <div class="deletion stack">
    <button class="link negative" type="button" :disabled="busy" @click="request()">
      <Icon name="trash"/>Удалить бюджет
    </button>
    <Notice :error="error"/>
    <button v-if="credentials" class="soft" type="button" @click="emit('credentials')">Задать логин и пароль</button>
  </div>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="request()" @cancel="reauth=undefined">
    Подтверди вход, чтобы перейти к удалению бюджета «{{state?.book.name}}». Само удаление нужно будет подтвердить отдельно.
  </Reauthenticate>
  <Modal v-if="review" title="Удалить бюджет?" :busy="busy" @close="review=undefined">
    <p>Бюджет <strong>«{{review.name}}»</strong> будет удалён у всех участников. Отменить удаление нельзя.</p>
    <template v-if="review.sensitive">
      <div class="summary stack">
        <strong>Строк транзакций · {{review.entries.toLocaleString('ru-RU')}}</strong>
        <small>Исчезнут все операции, справочники и история правок. Приглашения и API-ключи этого бюджета перестанут работать.</small>
      </div>
      <label class="inline"><input type="checkbox" v-model="allData" :disabled="busy">
        Я хочу удалить этот бюджет со всеми данными
      </label>
    </template>
    <div class="flex actions">
      <button class="soft" type="button" :disabled="busy" autofocus @click="review=undefined">Отмена</button>
      <button class="danger" type="button" :disabled="busy || (review.sensitive && !allData)" @click="request(review.confirm)">
        {{busy?'Удаляю…':review.sensitive?'Удалить навсегда':'Удалить'}}
      </button>
    </div>
  </Modal>
</template>

<style scoped>
.deletion {border-top:1px solid var(--rule);padding-top:8px;gap:8px}
.deletion .link {align-self:center;min-height:40px}
.summary {padding:14px;background:var(--layer);border-radius:12px;gap:6px}
.actions button {flex:1 0 auto;min-height:44px}
</style>
