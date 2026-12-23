<script setup lang="ts">
import {computed,onUnmounted,ref,useId} from 'vue'
import {api,bootstrap,state,type ApiKey,type KeyDirectory} from './model'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const emit=defineEmits<{close:[]}>()
const viewer=computed(()=>state.value!.viewer)
const directory=ref<KeyDirectory>(),busy=ref(false),error=ref(''),message=ref('')
const titles={list:'API-ключи',issue:'Новый API-ключ',service:'Новый сервисный аккаунт',ready:'Ключ создан',revoke:'Отозвать ключ?'}
const screen=ref<keyof typeof titles>('list')
const owner=ref(''),profile=ref(''),name=ref(''),secret=ref(''),selected=ref<ApiKey>()
const addresses={root:'Корень API',endpoint:'Адрес API бюджета'}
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
const owners=computed(()=>{
  const {services,keys}=directory.value!
  return [{id:viewer.value.member,name:viewer.value.name},...services]
    .map(person=>({...person,keys:keys.filter(k=>k.member===person.id)}))
})
const id=useId(), commands='CommandEvent' in window
let timer=0
onUnmounted(()=>clearTimeout(timer))

function show(next:keyof typeof titles){
  clearTimeout(timer)
  error.value=message.value=secret.value=''
  screen.value=next
}
async function refresh(){
  busy.value=true
  error.value=''
  try{directory.value=await api('apiKeys')}
  catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
void refresh()
function back(){
  if(screen.value==='list')return emit('close')
  const issued=screen.value==='ready'
  show('list')
  if(issued)void refresh()
}
function issue(person?:{id:string;name:string}){
  owner.value=person?.id||''
  profile.value=person?.name||''
  name.value=''
  scope.value='identity'
  resetRights()
  show(person?'issue':'service')
}
async function create(){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    const target=owner.value?{owner:owner.value}:{serviceName:profile.value}
    const result=await api('createApiKey',{name:name.value,scope:scope.value,writes:writes.value,catalogWrites:catalogWrites.value,...target})
    show('ready')
    secret.value=result.token
    if(!owner.value)void bootstrap()
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function revoke(){
  if(busy.value||!selected.value)return
  busy.value=true;error.value=''
  try{
    await api('revokeApiKey',{id:selected.value.id})
    directory.value!.keys=directory.value!.keys.filter(k=>k.id!==selected.value!.id)
    show('list')
    message.value='Ключ отозван'
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
async function copy(what:keyof typeof addresses|'secret'){
  clearTimeout(timer)
  const target=document.getElementById(id+what)!
  try{
    await navigator.clipboard.writeText(target.textContent!)
    message.value=what==='secret'?'Ключ скопирован':'Адрес скопирован'
  }catch{
    target.focus()
    window.getSelection()?.selectAllChildren(target)
    message.value='Скопируй выделенный текст вручную.'
  }
  timer=window.setTimeout(()=>message.value='',3500)
}
</script>
<template>
  <Modal :key="screen" :title="titles[screen]" :busy="busy&&screen!=='list'" @close="back">
    <div class="between">
      <strong class="inline mint"><Icon name="wallet"/>{{state?.book.name}}</strong>
      <button v-if="screen==='list'" class="link" :disabled="busy" @click="refresh">Обновить</button>
    </div>
    <template v-if="screen==='list'||screen==='ready'">
      <template v-if="directory">
        <div class="field" v-for="(label,kind) in addresses" :key="kind">
          <span>{{label}}</span>
          <div class="api-value between">
            <code :id="id+kind" tabindex="-1" translate="no" @command="copy(kind)"><template
              v-for="(part,i) in directory[kind].split('/')" :key="i">{{i?'/':''}}<wbr v-if="i>2">{{part}}</template></code>
            <button type="button" class="iconbtn" :aria-label="kind==='root'?'Скопировать корень API':'Скопировать адрес API'"
              :title="'Скопировать '+label.toLowerCase()" v-bind="{command:'--copy',commandfor:id+kind}"
              @click="!commands && copy(kind)"><Icon name="copy"/></button>
          </div>
        </div>
      </template>
      <template v-if="screen==='ready'">
        <p><strong>{{name}}</strong> · {{profile}}<br>{{scopes[scope]}}<br>{{summary(writes,catalogWrites)}}</p>
        <small>Сохрани ключ сейчас. После закрытия окна получить его повторно нельзя.</small>
        <code class="api-value" :id="id+'secret'" tabindex="-1" translate="no" @command="copy('secret')">{{secret}}</code>
        <button type="button" class="primary" autofocus v-bind="{command:'--copy',commandfor:id+'secret'}"
          @click="!commands && copy('secret')"><Icon name="copy"/>Скопировать ключ</button>
        <small>Передавай ключ в заголовке <code>Authorization: Bearer &lt;ключ&gt;</code>. Не добавляй его в адрес.</small>
        <button class="soft" @click="back">Готово</button>
      </template>
      <small class="mint" role="status">{{message}}</small>
      <template v-if="screen==='list'&&directory">
        <small>Ключ действует в одном бюджете. GET к корню API покажет владельца, права и ссылки на данные. Чтобы сменить права, выпусти новый ключ.</small>
        <template v-for="(person,index) in owners" :key="person.id">
          <h3 v-if="index===1">Сервисные аккаунты</h3>
          <section class="people-list" :aria-labelledby="id+person.id">
            <div class="between wrap">
              <strong class="inline" :id="id+person.id"><Icon :name="index?'key':'person'"/>{{person.name}}{{index?'':' · Я'}}</strong>
              <button class="link" :aria-describedby="id+person.id" :disabled="busy" @click="issue(person)"><Icon name="add"/>Создать ключ</button>
            </div>
            <small v-if="!person.keys.length">Нет действующих ключей</small>
            <div v-for="key in person.keys" :key="key.id" class="identity between">
              <span><strong :id="id+key.id">{{key.name}}</strong><small>{{scopes[key.scope]}} · {{new Date(key.created*1000).toLocaleDateString('ru')}}</small>
                <small>{{summary(key.writes,key.catalogWrites)}}</small></span>
              <button class="link negative" :aria-describedby="id+key.id+' '+id+person.id" :disabled="busy"
                @click="selected=key;profile=person.name;show('revoke')">Отозвать</button>
            </div>
          </section>
        </template>
        <template v-if="viewer.admin">
          <button class="soft" :disabled="busy" @click="issue()"><Icon name="add"/>Создать сервисный аккаунт</button>
          <small>У бота или скрипта будет своё имя в бюджете. Его ключами управляют администраторы.</small>
        </template>
      </template>
      <small v-else-if="busy" role="status">Загружаю ключи…</small>
    </template>
    <template v-else-if="screen==='revoke'">
      <p>Ключ «{{selected?.name}}» аккаунта «{{profile}}» сразу перестанет работать. Остальные ключи сохранят доступ.</p>
      <div class="flex wrap">
        <button class="soft" autofocus :disabled="busy" @click="back">Отмена</button>
        <button class="danger" :disabled="busy" @click="revoke">Отозвать ключ</button>
      </div>
    </template>
    <form v-else class="stack" method="post" action="/api/createApiKey" @submit.prevent="create">
      <template v-if="screen==='service'">
        <small>Аккаунт получит доступ только по API, без логина и пароля. Первый ключ создадим сразу.</small>
        <label class="field">Имя сервисного аккаунта
          <input v-model.trim="profile" name="service" required autofocus autocomplete="off" maxlength="80" pattern=".*\S.*" placeholder="Например, Бот для чеков" :disabled="busy">
        </label>
      </template>
      <p v-else>От имени «{{profile}}» только в этом бюджете.</p>
      <label class="field">Название ключа
        <input v-model.trim="name" name="keyName" required :autofocus="screen==='issue'" autocomplete="off" maxlength="80" pattern=".*\S.*" placeholder="Например, Домашний сервер" :disabled="busy">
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
      <button type="submit" class="primary" :disabled="busy">{{owner?'Создать ключ':'Создать аккаунт и ключ'}}</button>
    </form>
    <Notice :error="error"/>
  </Modal>
</template>

<style scoped>
.api-value.between {background:var(--well);border:1px solid var(--edge);border-radius:10px;padding:5px 5px 5px 12px;color:var(--ink)}
.api-value code,small code {display:inline;border:none;padding:0;background:none}
small code {font-size:1em;color:var(--ink)}
.people-list strong {overflow-wrap:anywhere}
code {user-select:all}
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
