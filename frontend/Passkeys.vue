<script setup lang="ts">
import {onMounted,ref} from 'vue'
import {account,api,Failure,telegramLogin,useSession,zone,type Passkey} from './model'
import {passkey,supportsKeys} from './passkeys'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const busy=defineModel<boolean>('busy',{required:true})
const keys=ref<Passkey[]>(),selected=ref<Passkey>()
const name=ref(''),error=ref(''),message=ref('')
const reauth=ref<{passwordOnly:boolean}>()
const timestamp=(seconds:number)=>new Date(seconds*1000).toLocaleString('ru',{timeZone:zone.value})
async function refresh(){
  const result=await api('passkeyList')
  keys.value=result.keys
  useSession(result)
}
async function run(action:'load'|'add'|'revoke'){
  if(busy.value)return
  reauth.value=undefined
  busy.value=true;error.value=message.value=''
  try{
    if(action==='revoke'){
      const result=await api('passkeyRevoke',{id:selected.value!.id})
      keys.value=result.keys
      useSession(result)
      selected.value=undefined
      message.value='Ключ отозван. Остальные сеансы завершены.'
    }else{
      if(action==='add'){
        useSession(await passkey('add',{name:name.value}))
        name.value=''
        message.value='Ключ добавлен'
      }
      await refresh()
    }
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
  }finally{busy.value=false}
}
onMounted(()=>run('load'))
</script>

<template>
  <p>Ключ открывает все твои бюджеты. Для входа достаточно подтвердить выбор на устройстве.</p>
  <small v-if="account">ID Дренег для восстановления доступа · <bdi class="user-id">{{account.id}}</bdi></small>
  <section class="people-list" aria-label="Мои ключи" :aria-busy="busy">
    <div class="between">
      <small>{{zone}}</small>
      <button type="button" class="iconbtn" aria-label="Обновить список ключей" :disabled="busy" @click="run('load')"><Icon name="exchange"/></button>
    </div>
    <small v-if="busy && !keys" role="status">Загружаю ключи…</small>
    <small v-if="keys && !keys.length">Пока нет ключей доступа.</small>
    <div v-for="key in keys" :key="key.id" class="identity between">
      <span>
        <strong><bdi>{{key.name}}</bdi></strong>
        <small>Создан {{timestamp(key.created)}}</small>
        <small>Последний вход или подтверждение · {{key.used?timestamp(key.used):'Ни разу'}}</small>
      </span>
      <button type="button" class="link negative" :aria-label="'Отозвать ключ «'+key.name+'»'" :disabled="busy" @click="selected=key;error=message=''">Отозвать</button>
    </div>
  </section>
  <small v-if="keys?.length===1 && !account?.login && !(account?.telegram && telegramLogin)" class="warn">
    Это единственный способ входа. Добавь ключ в другом хранилище или задай логин и пароль.
  </small>
  <form v-if="supportsKeys" class="stack" @submit.prevent="run('add')">
    <label class="field">Название ключа
      <input v-model="name" name="passkey-name" placeholder="Например, 1Password" autocomplete="off" maxlength="80" pattern=".*\S.*" required :disabled="busy">
    </label>
    <button type="submit" class="primary" :disabled="busy"><Icon name="add"/>Добавить ключ</button>
  </form>
  <small v-else class="warn">Для добавления ключа обнови браузер.</small>
  <small v-if="message" class="mint" role="status">{{message}}</small>
  <Notice v-if="!selected" :error="error"/>
  <Modal v-if="selected" title="Отозвать ключ?" :busy="busy" @close="selected=undefined;error=''">
    <p class="revoke">«<bdi>{{selected.name}}</bdi>» перестанет работать на всех устройствах. Остальные сеансы завершатся. Копия ключа может остаться в хранилище.</p>
    <Notice :error="error"/>
    <button type="button" class="danger" :disabled="busy" @click="run('revoke')">Отозвать ключ</button>
    <button type="button" class="soft" autofocus :disabled="busy" @click="selected=undefined;error=''">Отмена</button>
  </Modal>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="run(selected?'revoke':'add')" @cancel="reauth=undefined">
    {{selected?'Подтверди отзыв ключа.':'Подтверди вход перед добавлением нового ключа.'}}
  </Reauthenticate>
</template>
<style scoped>
.user-id {overflow-wrap:anywhere;user-select:all}
.identity span,.revoke {min-width:0;overflow-wrap:anywhere}
</style>
