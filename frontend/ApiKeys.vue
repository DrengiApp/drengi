<script setup lang="ts">
import {computed,ref,useId} from 'vue'
import {account,api,Failure,state,zone,type ApiKey,type KeyDirectory,type Person} from './model'
import ApiConnection from './ApiConnection.vue'
import Credentials from './Credentials.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Reauthenticate from './Reauthenticate.vue'

const p=defineProps<{person?:Person}>()
const person=computed(()=>p.person??{id:state.value!.viewer.member,name:state.value!.viewer.name,service:false})
const canIssue=computed(()=>person.value.id===state.value!.viewer.member||(person.value.service&&state.value!.viewer.admin))
const directory=ref<KeyDirectory>(),busy=ref(false),error=ref(''),message=ref('')
const timestamp=(seconds:number)=>new Date(seconds*1000).toLocaleString('ru',{timeZone:zone.value})
const titles={issue:'Новый API-ключ',ready:'Ключ создан',revoke:'Отозвать ключ?'}
const screen=ref<keyof typeof titles>()
const reauth=ref<{passwordOnly:boolean}>()
const id=useId(),name=ref(''),secret=ref(''),selected=ref<ApiKey>()
const scopes={identity:'Только проверка подключения',catalog:'Справочники без остатков',balances:'Справочники, остатки и курсы',ledger:'Весь учёт, включая операции и выписки'}
const scope=ref<ApiKey['scope']>('identity')
const actions={create:'Создавать',update:'Редактировать',void:'Отменять'}
const catalogActions={create:'Добавлять',update:'Редактировать',delete:'Удалять'}
const canMerge=(rights:ApiKey['catalogWrites'])=>rights.includes('create')&&rights.includes('delete')
const writes=ref<ApiKey['writes']>([])
const catalogWrites=ref<ApiKey['catalogWrites']>([])
function resetRights(){
  writes.value=[]
  catalogWrites.value=[]
}
function summary(ops:ApiKey['writes'],catalog:ApiKey['catalogWrites']){
  const list=[]
  if(ops.length)list.push('Операции — '+ops.map(r=>actions[r].toLowerCase()).join(', '))
  if(catalog.length)list.push('Справочники — '+catalog.map(r=>catalogActions[r].toLowerCase()).join(', ')+(canMerge(catalog)?', объединять':''))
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
  resetRights()
  show('issue')
}
async function create(){
  if(busy.value||!canIssue.value)return
  busy.value=true;error.value='';reauth.value=undefined
  try{
    const result=await api('createApiKey',{owner:person.value.id,name:name.value,scope:scope.value,writes:writes.value,catalogWrites:catalogWrites.value})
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
          <small>{{scopes[key.scope]}}</small>
          <small>{{summary(key.writes,key.catalogWrites)}}</small>
          <small v-if="key.lastUsed!==null" class="usage">
            {{key.trackedSince===null?'Последнее использование':'Последняя известная запись'}}
            <time :datetime="new Date(key.lastUsed*1000).toISOString()" :title="zone">{{timestamp(key.lastUsed)}}</time>
          </small>
          <small v-else-if="key.trackedSince!==null" :title="zone">Не использовался с {{timestamp(key.trackedSince)}}</small>
          <small v-else>Ни разу не использовался</small>
        </span>
        <button class="link negative" :aria-describedby="id+key.id" :disabled="busy"
          @click="selected=key;show('revoke')">Отозвать</button>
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
      <p><strong>{{name}}</strong> · {{person.name}}<br>{{scopes[scope]}}<br>{{summary(writes,catalogWrites)}}</p>
      <ApiConnection :directory="directory" :secret="secret"/>
      <button class="soft" @click="back">Готово</button>
    </template>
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
    <form v-else class="stack" method="post" action="/api/createApiKey" @submit.prevent="create">
      <p>От имени «{{person.name}}» только в этом бюджете. Чтобы сменить права, выпусти новый ключ.</p>
      <label class="field">Название ключа
        <input v-model.trim="name" name="keyName" required autofocus autocomplete="off" maxlength="80" pattern=".*\S.*" placeholder="Например, Домашний сервер" :disabled="busy">
      </label>
      <fieldset class="scopes" :disabled="busy">
        <legend>Что разрешить читать</legend>
        <label v-for="(label,value) in scopes" :key="value" class="flex" :for="id+value">
          <input type="radio" name="scope" :id="id+value" v-model="scope" :value="value" @change="resetRights">
          {{label}}
        </label>
      </fieldset>
      <template v-if="scope!=='identity'">
        <fieldset class="scopes rights" :disabled="busy">
          <legend>Операции</legend>
          <template v-for="(label,value) in actions" :key="value">
            <label v-if="scope==='ledger'||value==='create'" class="flex">
              <input type="checkbox" name="writes" v-model="writes" :value="value" :aria-label="label+' операции'">
              {{label}}
            </label>
          </template>
          <small v-if="writes.includes('update')||writes.includes('void')">Права действуют и для операций других участников.</small>
          <small v-else-if="scope!=='ledger'">Для правки и отмены нужен доступ ко всему учёту.</small>
        </fieldset>
        <fieldset class="scopes rights" :disabled="busy">
          <legend>Справочники</legend>
          <label v-for="(label,value) in catalogActions" :key="value" class="flex">
            <input type="checkbox" name="catalogWrites" v-model="catalogWrites" :value="value" :aria-label="label+' элементы справочников'">
            {{label}}
          </label>
          <small aria-live="polite">Счета, категории, источники доходов, валюты и теги.<template v-if="catalogWrites.includes('update')"> Можно менять основную валюту и ограничения счетов.</template>
            <template v-if="catalogWrites.includes('delete')"> Неиспользуемые элементы можно удалить навсегда.</template>
            <strong v-if="canMerge(catalogWrites)"> Добавление и удаление вместе разрешают объединять дубли. Во всех операциях ссылки на дубль заменятся, сам дубль удалится.</strong>
          </small>
        </fieldset>
      </template>
      <small v-if="!writes.length&&!catalogWrites.length">Ключ сможет только читать данные.</small>
      <button type="submit" class="primary" :disabled="busy">Создать ключ</button>
    </form>
    <Notice :error="error"/>
  </Modal>
  <Reauthenticate v-if="reauth" app-only :password-only="reauth.passwordOnly" @verified="create" @cancel="reauth=undefined">
    Подтверди вход, чтобы создать ключ «{{name}}» для «{{person.name}}» в бюджете «{{state?.book.name}}».
  </Reauthenticate>
</template>

<style scoped>
.people-list {border-top:1px solid var(--rule);padding-top:10px}
.identity .inline {row-gap:0}
.usage {display:flex;flex-wrap:wrap;column-gap:5px}
.people-list strong {overflow-wrap:anywhere}
[role=status]:empty {position:absolute}
.people-list .link {min-height:40px}
form.stack {gap:11px;overflow-wrap:anywhere}
.scopes legend {font-weight:600}
.scopes label {min-height:44px;cursor:pointer;gap:10px}
.rights {display:flex;flex-wrap:wrap;column-gap:9px}
.rights label {gap:6px}
.rights small {flex-basis:100%}
.scopes input[type=radio] {width:1.2rem;height:1.2rem;min-height:0;padding:0;margin:0;flex:none}
</style>
