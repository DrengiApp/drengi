<script setup lang="ts">
import {onMounted,ref} from 'vue'
import {api,zone,type ActiveSession} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const busy=defineModel<boolean>('busy',{required:true})
const sessions=ref<ActiveSession[]>([]),selected=ref<ActiveSession|'others'>()
const error=ref(''),message=ref('')
const timestamp=(seconds:number)=>new Date(seconds*1000).toLocaleString('ru',{timeZone:zone.value})
async function refresh(target?:string){
  if(busy.value)return
  busy.value=true;error.value=message.value=''
  try{
    sessions.value=(target?await api('revokeSession',{target}):await api('sessions')).sessions
    if(target)message.value=target==='others'?'Остальные сеансы завершены':'Сеанс завершён'
  }catch(e){error.value=(e as Error).message}
  finally{selected.value=undefined;busy.value=false}
}
onMounted(()=>refresh())
</script>

<template>
  <section class="people-list" aria-label="Сеансы аккаунта" :aria-busy="busy">
    <div class="between">
      <small>Все бюджеты · {{zone}}</small>
      <button class="iconbtn" aria-label="Обновить список сеансов" :disabled="busy" @click="refresh()"><Icon name="exchange"/></button>
    </div>
    <small v-if="busy && !sessions.length" role="status">Загружаю сеансы…</small>
    <div v-for="session in sessions" :key="session.id" class="identity between" :aria-current="session.current">
      <span>
        <strong v-if="session.current">Текущий сеанс</strong>
        <small>Создан {{timestamp(session.created)}}</small>
        <small>Истекает {{timestamp(session.expires)}}</small>
      </span>
      <button v-if="!session.current" class="link negative" :aria-label="'Завершить сеанс от '+timestamp(session.created)"
        :disabled="busy" @click="selected=session">Завершить</button>
    </div>
    <small v-if="sessions.length===1">Других активных сеансов нет.</small>
    <button v-else-if="sessions.length>1" class="link negative" :disabled="busy" @click="selected='others'">Завершить все остальные сеансы</button>
    <small v-if="message" class="mint" role="status">{{message}}</small>
    <Notice :error="error"/>
  </section>
  <Modal v-if="selected" :title="selected==='others'?'Завершить остальные сеансы?':'Завершить сеанс?'" :busy="busy" @close="selected=undefined">
    <p v-if="selected!=='others'">Сеанс от {{timestamp(selected.created)}} · {{zone}}</p>
    <p>Для доступа ко всем бюджетам в {{selected==='others'?'остальных сеансах':'этом сеансе'}} потребуется войти заново. Текущий сеанс и API-ключи продолжат работать.</p>
    <button class="danger" :disabled="busy" @click="refresh(selected==='others'?'others':selected.id)">Завершить</button>
    <button class="soft" autofocus :disabled="busy" @click="selected=undefined">Отмена</button>
  </Modal>
</template>
