<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {account,accounts,api,archivedBy,bootstrap,changes,icon,list,local,notice,prefs,requestKey,state,toast,unitOptions,type Go} from './model'
import ApiKeys from './ApiKeys.vue'
import Archive from './Archive.vue'
import BookLogin from './BookLogin.vue'
import Credentials from './Credentials.vue'
import Icon from './Icon.vue'
import MemberZone from './MemberZone.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import People from './People.vue'
import Picker from './Picker.vue'

defineProps<{go:Go}>()
const emit=defineEmits<{close:[]}>()
const titles={menu:'Настройки',account:'Логин и пароль',profile:'Мой профиль',preferences:'Предпочтения',
  keys:'API-ключи',rename:'Название и логин бюджета',fees:'Комиссии',people:'Участники и приглашения',archive:'Импорт и экспорт'}
type Screen=keyof typeof titles
const screen=ref<Screen>(state.value?'menu':'account'), last=ref<Screen>()
const admin=computed(()=>state.value?.viewer.admin)
const busy=ref(false),error=ref('')
const name=ref(''),bookLogin=ref('')
let previous='',previousLogin:string|null=null,initialLogin=''
function back(){
  if(!state.value){emit('close');return}
  last.value=screen.value
  screen.value='menu'
  error.value=''
}
watch(admin,ok=>{if(!ok && (screen.value==='rename'||screen.value==='fees'))back()})
function rename(){
  const {book,viewer}=state.value!
  previous=name.value=book.name
  previousLogin=viewer.bookLogin
  initialLogin=bookLogin.value=previousLogin??(book.book==='personal'?'personal':'')
  screen.value='rename'
}
async function save(){
  if(busy.value)return
  error.value='';busy.value=true
  try{
    await api('renameBook',{name:name.value,previous,bookLogin:bookLogin.value,previousLogin})
    await bootstrap()
    back()
    toast('Настройки бюджета сохранены')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
let settingRequest=requestKey()
async function chooseFee(field:'feeCategory'|'feeAccount',id:string){
  const book=state.value!.book
  const previous=field==='feeAccount'?book.fee_account:book.fee_category
  if(busy.value||(id||null)===previous)return
  busy.value=true;error.value=''
  try{
    await api('settings',settingRequest({[field]:id||null,previous}))
    settingRequest=requestKey()
    await bootstrap();changes.value++
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>

<template>
  <People v-if="screen==='profile'||screen==='people'" :self="screen==='profile'" :go="go" :back="back" @close="emit('close')"/>
  <Archive v-else-if="screen==='archive'" :to-settings="back" @close="emit('close')"/>
  <Modal v-else :key="screen" :class="{'settings-menu':screen==='menu'}" :title="titles[screen]" :back="screen!=='menu' && state?back:undefined" :busy="busy" @close="emit('close')">
    <template v-if="screen==='menu' && state">
      <section class="settings-group">
        <h3>Мой аккаунт</h3>
        <button :autofocus="last==='account'" @click="screen='account'">
          <Icon name="lock"/><span>Логин и пароль</span><small v-if="account?.login">{{account.login}}</small><Icon name="next" :size="16"/>
        </button>
      </section>
      <section class="settings-group">
        <h3>Я в бюджете «{{state.book.name}}»</h3>
        <button :autofocus="last==='profile'" @click="screen='profile'">
          <img v-if="state.viewer.icon" class="avatar" width="20" height="20" :src="icon(state.viewer.icon)" alt="">
          <Icon v-else name="person"/><span>Мой профиль</span><small>{{state.viewer.name}}</small><Icon name="next" :size="16"/>
        </button>
        <button :aria-label="titles.preferences" aria-describedby="preferences-hint" :autofocus="last==='preferences'" @click="screen='preferences'">
          <Icon name="filter"/><span>Предпочтения<small id="preferences-hint">Часовой пояс, ввод и остатки</small></span><Icon name="next" :size="16"/>
        </button>
        <button :autofocus="last==='keys'" @click="screen='keys'">
          <Icon name="key"/><span>API-ключи</span><Icon name="next" :size="16"/>
        </button>
      </section>
      <section class="settings-group">
        <h3>{{admin?'Управление бюджетом':'Бюджет'}}</h3>
        <button v-if="admin" :autofocus="last==='rename'" @click="rename">
          <Icon name="wallet"/><span>Название и логин бюджета</span><Icon name="next" :size="16"/>
        </button>
        <button v-if="admin" :autofocus="last==='fees'" @click="screen='fees'">
          <Icon name="percent"/><span>Комиссии</span><Icon name="next" :size="16"/>
        </button>
        <button :aria-label="admin?titles.people:'Участники'" :aria-describedby="admin?'people-hint':undefined" :autofocus="last==='people'" @click="screen='people'">
          <Icon name="people"/><span>{{admin?'Участники и приглашения':'Участники'}}<small v-if="admin" id="people-hint">Люди и сервисные аккаунты</small></span><Icon name="next" :size="16"/>
        </button>
        <button :autofocus="last==='archive'" @click="screen='archive'">
          <Icon name="transfer"/><span>{{admin?'Импорт и экспорт':'Добавить операции'}}</span><Icon name="next" :size="16"/>
        </button>
        <button @click="emit('close');go('history')">
          <Icon name="history"/><span>История правок</span><Icon name="next" :size="16"/>
        </button>
      </section>
      <small v-if="notice" role="status" class="mint">{{notice}}</small>
    </template>
    <template v-else-if="screen==='account'">
      <small>Один вход для всех твоих бюджетов.</small>
      <small v-if="local && account?.launcher">Твой личный файл Drengi.html продолжит открывать этот аккаунт. Не пересылай файл.</small>
      <Credentials mode="credentials" @busy="busy=$event" @done="back();toast('Логин и пароль сохранены')"/>
    </template>
    <ApiKeys v-else-if="screen==='keys'"/>
    <template v-else-if="screen==='preferences'">
      <MemberZone v-model:busy="busy"/>
      <div class="field">
        <span>Счёт по умолчанию</span>
        <Picker v-model="prefs.defaultAccount" :options="accounts.filter(a=>!a.hidden)" label="Счёт по умолчанию" empty="Автоматически"/>
      </div>
      <div class="field">
        <span>Валюта отчётов</span>
        <Picker v-model="prefs.reportUnit" :options="unitOptions" label="Валюта отчётов" empty="Основная валюта бюджета"/>
      </div>
      <h3>Интерфейс</h3>
      <label class="inline"><input type="checkbox" v-model="prefs.month" @change="prefs.monthFolded=false">Сводка за месяц в боковом меню</label>
      <label class="inline"><input type="checkbox" v-model="prefs.masked">Скрывать суммы</label>
      <label class="inline"><input type="checkbox" v-model="prefs.tags">Теги в форме ввода</label>
      <h3>Остатки</h3>
      <label class="inline"><input type="checkbox" v-model="prefs.debts">Учитывать долги</label>
      <label class="inline"><input type="checkbox" v-model="prefs.archive">С архивными счетами и валютами</label>
      <label class="inline"><input type="checkbox" v-model="prefs.zeros">Показывать нулевые</label>
    </template>
    <form v-else-if="screen==='rename' && state && admin" class="stack" method="post" @submit.prevent="save">
      <label class="field">Название бюджета
        <input name="budget" required maxlength="80" v-model="name" autocomplete="off" autofocus>
      </label>
      <BookLogin v-model="bookLogin" :assigned="!!initialLogin" :locked="state.viewer.loginLocked" :busy="busy"/>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">Сохранить</button>
    </form>
    <template v-else-if="screen==='fees' && state && admin">
      <div class="field">
        <span>Счёт комиссии по умолчанию</span>
        <Picker :model-value="state.book.fee_account||''" :options="accounts" label="Счёт комиссии по умолчанию"
          empty="Счёт списания" :disabled="busy" @pick="chooseFee('feeAccount',$event)"/>
        <small v-if="state.book.fee_account && archivedBy.has(state.book.fee_account)" class="warn">Счёт в архиве. Подставится счёт списания.</small>
      </div>
      <div class="field">
        <span>Категория комиссии по умолчанию</span>
        <Picker :model-value="state.book.fee_category||''" :options="list('category')" label="Категория комиссии по умолчанию"
          empty="Не выбрана" :disabled="busy" @pick="chooseFee('feeCategory',$event)"/>
        <small v-if="state.book.fee_category && archivedBy.has(state.book.fee_category)" class="warn">Категория в архиве. Выбери другую.</small>
      </div>
      <Notice :error="error"/>
    </template>
  </Modal>
</template>

<style scoped>
.settings-menu {max-height:calc(var(--space) - 12px)}
.settings-group {display:grid;grid-template-columns:minmax(0,1fr);overflow-wrap:anywhere}
.settings-group h3 {font-size:.87rem;font-weight:600;color:var(--mint-text);margin:0 0 5px}
.settings-group button {display:flex;align-items:center;gap:11px;min-height:44px;padding:10px 12px;background:var(--layer)}
.settings-group button:first-of-type {border-radius:12px 12px 0 0}
.settings-group button:last-of-type {border-bottom-right-radius:12px;border-bottom-left-radius:12px}
.settings-group button+button {border-top:1px solid var(--rule)}
.settings-group button:is(:hover,:focus-visible) {background:var(--soft)}
.settings-group span {flex:1}
.settings-group small {display:block;font-weight:400}
.settings-group span small {margin-top:3px}
.settings-group button>small {max-width:42%;text-align:right}
.settings-group svg {color:var(--muted)}
</style>
