<script setup lang="ts">
import {ref} from 'vue'
import {api,type Person} from './model'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import InvitationLink from './InvitationLink.vue'

const p=defineProps<{target?:Person;canInviteUser:boolean}>()
const emit=defineEmits<{close:[];updated:[]}>()
const hours=ref(1), profile=ref(''), busy=ref(false), error=ref('')
const link=ref<Awaited<ReturnType<typeof api<'invite'>>>>()
async function create(){
  if(busy.value||link.value)return
  busy.value=true;error.value=''
  try{
    link.value=await api('invite',{target:p.target?.id,profile:profile.value,hours:hours.value})
    emit('updated')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal :title="link?'Приглашение готово':'Пригласить участника'" :busy="busy" @close="emit('close')">
    <p v-if="!(link?.canRegister??canInviteUser) && !target?.linked" class="warn">Ссылка подойдёт только тем, у кого уже есть аккаунт на этой установке.</p>
    <template v-if="link">
      <p v-if="target||profile">Для профиля «{{target?.name||profile}}»</p>
      <InvitationLink :invitation="link" @done="emit('close')"/>
    </template>
    <form v-else method="post" class="stack" @submit.prevent="create">
      <template v-if="target">
        <h3>{{target.name}}</h3>
        <p>{{target.linked?'Вернуть доступ сможет только прежний аккаунт этого участника.':'Приглашённый получит этот профиль с его именем, аватаром и авторством прошлых операций.'}}</p>
      </template>
      <label v-else class="field">Имя приглашённого
        <input name="profile" autocomplete="off" v-model.trim="profile" maxlength="80" placeholder="Например, Вася">
        <small>Оставь пустым, чтобы участник сам выбрал имя.</small>
      </label>
      <label class="field">Срок действия в часах
        <input type="number" name="hours" v-model.number="hours" inputmode="numeric" min="1" max="2147483647" step="1" required>
      </label>
      <p>Участник увидит все счета и сможет менять операции. Отправь ссылку лично.</p>
      <Notice :error="error"/>
      <button class="primary" :disabled="busy" type="submit">Создать ссылку</button>
    </form>
  </Modal>
</template>
