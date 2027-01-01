<script setup lang="ts">
import {computed,nextTick,ref} from 'vue'
import {api,Failure,type InstallationInviteRights,type InstallationInvites} from './model'
import InvitationLink from './InvitationLink.vue'
import Notice from './Notice.vue'
import Icon from './Icon.vue'

const props=defineProps<{initial:InstallationInvites}>()
const emit=defineEmits<{expired:[]}>()
const busy=defineModel<boolean>('busy',{required:true})
const list=ref(props.initial.invitations),link=ref<{token:string;expires:number}>()
const name=ref(''),hours=ref(1),canCreateBook=ref(true),canInviteUser=ref(false)
const defaults=ref(props.initial.defaultRights)
const permissions=computed(()=>defaults.value??{canCreateBook:canCreateBook.value,canInviteUser:canInviteUser.value})
const error=ref(''),message=ref(''),input=ref<HTMLInputElement>()
function rights(item:InstallationInviteRights){
  if(item.canCreateBook)return item.canInviteUser?'Создание бюджетов и приглашение новых людей':'Только создание бюджетов'
  return item.canInviteUser?'Только приглашение новых людей':'Без права создавать бюджеты и приглашать новых людей'
}
async function submit(action:'createInstallationInvite'|'revokeInstallationInvite'|'installationInvites',id?:string){
  if(busy.value)return
  busy.value=true;error.value=message.value=''
  try{
    const result=await api(action,action==='createInstallationInvite'
      ?{name:name.value,hours:hours.value,...permissions.value}:{id})
    list.value=result.invitations
    defaults.value=result.defaultRights
    if('token' in result)link.value={token:result.token,expires:result.expires}
    else if(id)message.value='Приглашение отозвано'
  }catch(e){
    if(e instanceof Failure && e.status===403)emit('expired')
    else{
      if(e instanceof Failure && e.status===410)list.value=list.value.filter(item=>item.id!==id)
      error.value=(e as Error).message
    }
  }finally{busy.value=false}
}
function done(){
  link.value=undefined
  name.value='';hours.value=1;canCreateBook.value=true;canInviteUser.value=false
  nextTick(()=>input.value?.focus())
}
</script>
<template>
  <template v-if="link">
    <h3 role="status">Приглашение готово</h3>
    <div class="field">
      <strong><bdi>{{name||'Новый пользователь'}}</bdi></strong>
      <span>{{rights(permissions)}}</span>
    </div>
    <InvitationLink :invitation="link" @done="done"/>
  </template>
  <template v-else>
    <form class="stack" method="post" @submit.prevent="submit('createInstallationInvite')">
      <p>Человек создаст аккаунт в Дреньгах. Доступа к существующим бюджетам у него не будет.</p>
      <label class="field">Имя приглашённого
        <input ref="input" v-model.trim="name" name="name" autocomplete="off" placeholder="Например, Вася" maxlength="80" :disabled="busy">
        <small>Необязательно. Имя увидите вы оба. Логин человек выберет сам.</small>
      </label>
      <label class="field">Срок действия в часах
        <input v-model.number="hours" type="number" name="hours" inputmode="numeric" min="1" max="2147483647" step="1" required :disabled="busy">
      </label>
      <small v-if="defaults"><strong>По правилам установки</strong> · {{rights(defaults)}}</small>
      <fieldset v-else :disabled="busy">
        <legend>Права нового аккаунта</legend>
        <label class="inline"><input type="checkbox" v-model="canCreateBook">Создавать бюджеты</label>
        <label class="inline"><input type="checkbox" v-model="canInviteUser">Приглашать новых пользователей</label>
        <small v-if="canInviteUser">Только в те бюджеты, где он администратор.</small>
        <small v-if="!canCreateBook">Для начала работы понадобится отдельное приглашение в бюджет.</small>
      </fieldset>
      <small>Получить эти права сможет любой, у кого есть ссылка. Передай её лично.</small>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy"><Icon name="add"/>Создать ссылку</button>
    </form>
    <div class="between wrap">
      <h3>Действующие ссылки</h3>
      <button class="link" :disabled="busy" @click="submit('installationInvites')">Обновить</button>
    </div>
    <small v-if="message" role="status" class="mint">{{message}}</small>
    <small v-if="!list.length">Нет действующих ссылок на установку.</small>
    <div v-else class="people-list">
      <div v-for="item in list" :key="item.id" class="between identity wrap">
        <span><strong><bdi>{{item.name||'Новый пользователь'}}</bdi></strong>
          <small>{{rights(item)}}</small>
          <small>До {{new Date(item.expires*1000).toLocaleString('ru')}}</small>
        </span>
        <button class="link negative" :aria-label="'Отозвать приглашение · '+(item.name||'Новый пользователь')+' · '+new Date(item.expires*1000).toLocaleString('ru')"
          :disabled="busy" @click="submit('revokeInstallationInvite',item.id)">Отозвать</button>
      </div>
    </div>
  </template>
</template>

<style scoped>
fieldset {min-inline-size:0}
legend {font-weight:650}
fieldset label.inline,.primary,.link {min-height:44px}
fieldset label.inline {display:flex}
fieldset small {display:block}
bdi {overflow-wrap:anywhere}
</style>
