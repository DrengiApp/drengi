<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {account,api,Failure,telegramLabel,type InstallationUser} from './model'
import {useData} from './useData'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'

const emit=defineEmits<{expired:[];unlinked:[id:string]}>()
const busy=defineModel<boolean>('busy',{required:true})
const search=ref(''),telegram=ref(false),offset=ref(0)
const target=ref<InstallationUser>(),message=ref(''),problem=ref('')
const top=ref<HTMLElement>()
const expired=(e:unknown)=>e instanceof Failure && e.status===403
watch([search,telegram],()=>{offset.value=0;message.value=problem.value=''})
const {data,error,loading,refresh}=useData('installationUsers',
  ()=>({search:search.value.trim(),telegram:telegram.value,offset:offset.value}),180,
  e=>{if(expired(e))emit('expired')})
watch(data,result=>{if(result && !result.users.length && offset.value)offset.value=0})
function flip(n:number){
  offset.value=n
  top.value?.scrollIntoView()
}
function name(user:InstallationUser){
  return user.login||user.telegramProfile?.name||'Аккаунт · '+user.id.slice(0,8)
}
function profile(user:InstallationUser){
  const tg=user.telegramProfile
  return tg && telegramLabel({...tg,name:user.login?tg.name:''}).replace(/ID (\d+)$/,'ID $1')
}
function methods(user:InstallationUser){
  if(user.passwordReset)return 'Нужно восстановить пароль'
  return [user.login&&'Пароль',user.passkey&&'Ключ доступа',user.telegram&&'Telegram'].filter(Boolean).join(' · ')||'Локальный вход'
}
const backup=computed(()=>{
  const user=target.value
  const password=user?.login && (user.otp?'по паролю с кодом из приложения':'по логину и паролю')
  return [password,user?.passkey&&'по ключу доступа'].filter(Boolean).join(' или ')
})
async function unlink(){
  if(busy.value||!target.value?.version)return
  const {id,version}=target.value
  busy.value=true
  message.value=problem.value=''
  try{
    await api('installationUnlinkTelegram',{id,version})
    emit('unlinked',id)
    message.value='Telegram отвязан. Сеансы пользователя завершены.'
  }catch(e){
    if(expired(e))return emit('expired')
    problem.value=(e as Error).message
  }finally{busy.value=false;target.value=undefined}
  refresh()
  top.value?.scrollIntoView()
}
</script>

<template>
  <div ref="top" class="flex">
    <input type="search" v-model="search" aria-label="Поиск пользователей" maxlength="128" placeholder="Логин, имя, @username или ID"
      autocomplete="off" autocapitalize="none" :spellcheck="false">
    <button class="iconbtn" aria-label="Обновить список" :disabled="loading" @click="refresh"><Icon name="refresh"/></button>
  </div>
  <div class="between wrap">
    <label class="inline"><input type="checkbox" v-model="telegram">Только с Telegram</label>
    <small role="status">{{loading?'Загрузка…':data?'Аккаунтов · '+data.total.toLocaleString('ru'):''}}</small>
  </div>
  <Notice :error="problem"/>
  <Notice :error="error"/>
  <small v-if="message" class="mint" role="status">{{message}}</small>
  <div v-if="data" class="people-list" :aria-busy="loading">
    <small v-if="!data.users.length">Совпадений нет.</small>
    <details v-for="user in data.users" :key="user.id">
      <summary class="identity flex">
        <span class="avatar" aria-hidden="true">{{Array.from(name(user))[0].toUpperCase()}}</span>
        <span>
          <span class="inline wrap"><strong><bdi>{{name(user)}}</bdi></strong><small v-if="user.id===account?.id" class="mint">Владелец</small></span>
          <small v-if="profile(user)"><bdi>{{profile(user)}}</bdi></small>
          <small class="inline wrap" :class="{warn:user.passwordReset}">{{methods(user)}}
            <span v-if="user.otp" class="inline mint"><Icon name="shield" :size="14"/>2FA</span>
          </small>
        </span>
        <Icon name="next" :size="16"/>
      </summary>
      <div class="info">
        <small>ID Дренег <bdi>{{user.id}}</bdi></small>
        <div class="between wrap">
          <span>Регистрация</span>
          <strong>{{user.created===null?'Дата неизвестна':new Date(user.created*1000).toLocaleDateString('ru')}}</strong>
        </div>
        <div class="between wrap"><span>Действующие сеансы</span><strong>{{user.sessions}}</strong></div>
        <div class="between wrap"><span>Код из приложения</span><strong>{{user.otp?'Включён':'Выключен'}}</strong></div>
        <button v-if="user.canUnlink" class="link negative" :disabled="loading" @click="target=user">Отвязать Telegram</button>
        <small v-else-if="user.telegram && user.id===account?.id">Здесь можно отвязать Telegram только у другого пользователя.</small>
        <small v-else-if="user.telegram && !user.passwordReset">Для отвязки нужен пароль или действующий ключ доступа. Код из приложения сам по себе не подходит.</small>
      </div>
    </details>
    <Pager :total="data.total" :model-value="offset" @update:model-value="flip"/>
  </div>
  <Modal v-if="target" title="Отвязать Telegram?" :busy="busy" @close="target=undefined">
    <div class="identity">
      <strong><bdi>{{name(target)}}</bdi></strong>
      <small v-if="profile(target)"><bdi>{{profile(target)}}</bdi></small>
      <small>ID Дренег <bdi>{{target.id}}</bdi></small>
    </div>
    <p>Все сеансы пользователя завершатся. Бот перестанет работать от его имени во всех бюджетах. Права и записи сохранятся.</p>
    <p>Останется вход {{backup}}.</p>
    <div class="between wrap">
      <button class="soft" :disabled="busy" @click="target=undefined">Отмена</button>
      <button class="danger" :disabled="busy" @click="unlink">Отвязать Telegram</button>
    </div>
  </Modal>
</template>

<style scoped>
details {background:var(--layer);border-radius:12px}
summary::-webkit-details-marker {display:none}
summary:hover {background:var(--soft)}
summary>.icon {color:var(--muted)}
details[open] summary>.icon {transform:rotate(90deg)}
.info {display:grid;gap:8px;margin:0 14px;padding:12px 0;border-top:1px solid var(--rule);font-size:.92rem}
.info bdi {user-select:all;overflow-wrap:anywhere}
.info .link {justify-self:start;min-height:36px}
div.identity small {display:block;margin-top:4px}
</style>
