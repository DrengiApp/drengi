<script setup lang="ts">
import {computed,ref,useId} from 'vue'
import {account,api,Failure,state,zone,type ApiKey,type KeyDirectory,type Person} from './model'
import ApiConnection from './ApiConnection.vue'
import Credentials from './Credentials.vue'
import KeyRights,{actions,canMerge,catalogActions,scopes} from './KeyRights.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import OAuthDuration from './OAuthDuration.vue'
import Reauthenticate from './Reauthenticate.vue'

const p=defineProps<{person?:Person}>()
const person=computed(()=>p.person??{id:state.value!.viewer.member,name:state.value!.viewer.name,service:false})
const canIssue=computed(()=>person.value.id===state.value!.viewer.member||(person.value.service&&state.value!.viewer.admin))
const directory=ref<KeyDirectory>(),busy=ref(false),error=ref(''),message=ref('')
const timestamp=(seconds:number)=>new Date(seconds*1000).toLocaleString('ru',{timeZone:zone.value})
const titles={issue:'Новый API-ключ',ready:'Ключ создан',revoke:'Отозвать ключ?',extend:'Продлить доступ MCP'}
const screen=ref<keyof typeof titles>()
const reauth=ref<{passwordOnly:boolean}>()
const id=useId(),name=ref(''),secret=ref(''),selected=ref<ApiKey>()
const duration=ref('180d')
const scope=ref<ApiKey['scope']>('identity')
const settlements=ref(false)
const writes=ref<ApiKey['writes']>([])
const catalogWrites=ref<ApiKey['catalogWrites']>([])
function summary(ops:ApiKey['writes'],catalog:ApiKey['catalogWrites'],mcp=false){
  const list=[]
  if(ops.length)list.push('Операции — '+ops.map(r=>actions[r].toLowerCase()).join(', '))
  if(catalog.length)list.push('Справочники — '+catalog.map(r=>catalogActions[r].toLowerCase()).join(', ')+(!mcp&&canMerge(catalog)?', объединять':''))
  return list.join(' · ')||'Без записи'
}
function show(next?:keyof typeof titles){
  error.value=message.value=secret.value=''
  screen.value=next
}
async function refresh(){
  busy.value=true
  error.value=message.value=''
  try{directory.value=await api('apiKeys',{owner:person.value.id})}
  catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
void refresh()
function back(){
  const issued=screen.value==='ready'
  show()
  if(issued)void refresh()
}
function issue(){
  name.value=''
  scope.value='identity'
  settlements.value=false
  writes.value=[]
  catalogWrites.value=[]
  show('issue')
}
async function submit(){
  if(busy.value||!canIssue.value)return
  busy.value=true;error.value='';reauth.value=undefined
  try{
    if(screen.value==='extend'){
      if(!selected.value?.canExtend)return
      await api('oauthExtend',{id:selected.value.id,previous:selected.value.expires,duration:duration.value})
      show()
      await refresh()
      message.value='Срок доступа изменён'
      return
    }
    if(screen.value!=='issue')return
    const result=await api('createApiKey',{owner:person.value.id,name:name.value,scope:scope.value,settlements:settlements.value,writes:writes.value,catalogWrites:catalogWrites.value})
    show('ready')
    secret.value=result.token
  }catch(e){
    if(e instanceof Failure && e.extras.step==='reauth')reauth.value={passwordOnly:!!e.extras.passwordOnly}
    else error.value=(e as Error).message
  }
  finally{busy.value=false}
}
async function revoke(){
  if(busy.value||!selected.value)return
  busy.value=true;error.value=''
  try{
    await api('revokeApiKey',{id:selected.value.id})
    directory.value!.keys=directory.value!.keys.filter(k=>k.id!==selected.value!.id)
    show()
    message.value='Ключ отозван'
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <section class="people-list" aria-label="API-ключи" :aria-busy="busy">
    <div class="between wrap">
      <h3 v-if="p.person" class="inline"><Icon name="key"/>API-ключи</h3>
      <small v-else>{{person.name}} · {{state?.book.name}}</small>
      <div class="inline">
        <button class="iconbtn" aria-label="Обновить ключи" title="Обновить ключи" :disabled="busy" @click="refresh"><Icon name="exchange"/></button>
        <button v-if="canIssue&&directory" class="link" :disabled="busy" @click="issue"><Icon name="add"/>Создать ключ</button>
      </div>
    </div>
    <template v-if="directory">
      <small v-if="!directory.keys.length">Нет действующих ключей</small>
      <div v-for="key in directory.keys" :key="key.id" class="identity between">
        <span>
          <span class="inline wrap">
            <strong :id="id+key.id">{{key.name}}</strong>
            <small>от {{new Date(key.created*1000).toLocaleDateString('ru',{timeZone:zone})}}</small>
          </span>
          <small v-if="key.redirect">MCP · <bdi>{{key.redirect}}</bdi> ·
            <template v-if="key.expires">{{key.expires*1000>Date.now()?'до':'истёк'}} {{timestamp(key.expires)}}</template>
            <template v-else>до отзыва</template>
          </small>
          <small>{{scopes[key.scope]}}<template v-if="key.settlements"> · Взаиморасчёты</template></small>
          <small>{{summary(key.writes,key.catalogWrites,!!key.redirect)}}</small>
          <small v-if="key.lastUsed!==null" class="usage">
            {{key.trackedSince===null?'Последнее использование':'Последняя известная запись'}}
            <time :datetime="new Date(key.lastUsed*1000).toISOString()" :title="zone">{{timestamp(key.lastUsed)}}</time>
          </small>
          <small v-else-if="key.trackedSince!==null" :title="zone">Не использовался с {{timestamp(key.trackedSince)}}</small>
          <small v-else>Ни разу не использовался</small>
        </span>
        <div class="key-actions">
          <button v-if="key.canExtend" class="link" :aria-describedby="id+key.id" :disabled="busy"
            @click="selected=key;duration='180d';show('extend')">Продлить</button>
          <button class="link negative" :aria-describedby="id+key.id" :disabled="busy"
            @click="selected=key;show('revoke')">Отозвать</button>
        </div>
      </div>
      <details class="rules" v-if="canIssue">
        <summary>Адреса API</summary>
        <ApiConnection v-if="!screen" :directory="directory"/>
      </details>
    </template>
    <small v-else-if="busy" role="status">Загружаю ключи…</small>
    <small class="mint" role="status">{{message}}</small>
    <Notice v-if="!screen" :error="error"/>
  </section>
  <Modal v-if="screen&&directory" :key="screen" :title="titles[screen]" :busy="busy" @close="back">
    <strong class="inline mint"><Icon name="wallet"/>{{state?.book.name}}</strong>
    <template v-if="screen==='ready'">
      <p><strong>{{name}}</strong> · {{person.name}}<br>{{scopes[scope]}}<template v-if="settlements"> · Взаиморасчёты</template><br>{{summary(writes,catalogWrites)}}</p>
      <ApiConnection :directory="directory" :secret="secret"/>
      <button class="soft" @click="back">Готово</button>
    </template>
    <form v-else-if="screen==='extend'&&selected" class="stack" method="post" action="/api/oauthExtend" @submit.prevent="submit">
      <p>«<bdi>{{selected.name}}</bdi>» · <bdi>{{selected.redirect}}</bdi><br>{{scopes[selected.scope]}}<template v-if="selected.settlements"> · Взаиморасчёты</template><br>{{summary(selected.writes,selected.catalogWrites,true)}}</p>
      <small v-if="selected.expires">Сейчас доступ действует до {{timestamp(selected.expires)}}.</small>
      <OAuthDuration v-model="duration" :busy="busy"/>
      <div class="flex wrap">
        <button type="button" class="soft" :disabled="busy" @click="back">Отмена</button>
        <button type="submit" class="primary" :disabled="busy">Продлить доступ</button>
      </div>
    </form>
    <template v-else-if="screen==='revoke'">
      <p>Ключ «{{selected?.name}}» аккаунта «{{person.name}}» сразу перестанет работать. Остальные ключи сохранят доступ.</p>
      <div class="flex wrap">
        <button class="soft" autofocus :disabled="busy" @click="back">Отмена</button>
        <button class="danger" :disabled="busy" @click="revoke">Отозвать ключ</button>
      </div>
    </template>
    <Credentials v-else-if="!account?.login" mode="credentials" @busy="busy=$event">
      <p>Для выпуска ключей задай логин и пароль своего аккаунта. Личный файл Drengi.html продолжит работать.</p>
    </Credentials>
    <form v-else class="stack" method="post" action="/api/createApiKey" @submit.prevent="submit">
      <p>От имени «{{person.name}}» только в этом бюджете. Чтобы сменить права, выпусти новый ключ.</p>
      <label class="field">Название ключа
        <input v-model.trim="name" name="keyName" required autofocus autocomplete="off" maxlength="80" pattern=".*\S.*" placeholder="Например, Домашний сервер" :disabled="busy">
      </label>
      <KeyRights v-model:scope="scope" v-model:settlements="settlements" v-model:writes="writes" v-model:catalog-writes="catalogWrites" :busy="busy"/>
      <button type="submit" class="primary" :disabled="busy">Создать ключ</button>
    </form>
    <Notice :error="error"/>
  </Modal>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="submit" @cancel="reauth=undefined">
    <template v-if="screen==='extend'">Подтверди продление доступа для {{selected?.redirect}} в бюджете «{{state?.book.name}}».</template>
    <template v-else>Подтверди вход, чтобы создать ключ «{{name}}» для «{{person.name}}» в бюджете «{{state?.book.name}}».</template>
  </Reauthenticate>
</template>

<style scoped>
.people-list {border-top:1px solid var(--rule);padding-top:10px}
.identity .inline {row-gap:0}
.key-actions {display:grid}
.usage {display:flex;flex-wrap:wrap;column-gap:5px}
.people-list strong {overflow-wrap:anywhere}
[role=status]:empty {position:absolute}
.people-list .link {min-height:40px}
form.stack {gap:11px;overflow-wrap:anywhere}
</style>
