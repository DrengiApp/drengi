<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {account,api,archivedBy,bookColors,bookTint,bootstrap,changes,dark,headerMark,headerTint,icon,list,local,notice,passkeyMode,path,prefs,requestKey,state,tagOptions,telegramChat,telegramLogin,theme,timezones,toast,unitOptions,type Go} from './model'
import {useData} from './useData'
import {settingsTitles as titles,type Screen} from './views'
import {closeCard,protect,showCard} from './navigation'
import {lazy} from './lazy'
import {extension} from './extension'
import BookId from './BookId.vue'
import Credentials from './Credentials.vue'
import DeleteBook from './DeleteBook.vue'
import Icon from './Icon.vue'
import AiConnection from './AiConnection.vue'
import MemberZone from './MemberZone.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'
import Sessions from './Sessions.vue'
import TelegramAccount from './TelegramAccount.vue'
import TelegramAccess from './TelegramAccess.vue'
import TwoFactor from './TwoFactor.vue'

const Passkeys=lazy(()=>import('./Passkeys.vue'))
const ApiKeys=lazy(()=>import('./ApiKeys.vue'))
const Archive=lazy(()=>import('./Archive.vue'))
const InstallationPanel=lazy(()=>import('./InstallationPanel.vue'))
const People=lazy(()=>import('./People.vue'))

const props=defineProps<{go:Go;initial:Screen}>()
const emit=defineEmits<{close:[]}>()
const screen=ref<Screen>(props.initial), last=ref<Screen>()
const admin=computed(()=>state.value?.viewer.admin)
const busy=ref(false),error=ref('')
const name=ref(''),bookId=ref(''),category=ref(''),bookZone=ref('')
let previousTimezone:string|null=null
const exceptionTags=ref<string[]>([])
let previousExceptionTags:string[]=[]
let previous='',previousId='',previousFee:string|null=null,request=requestKey()
function back(){
  last.value=screen.value
  if(state.value)closeCard({settings:'menu'})
  else screen.value='menu'
  error.value=''
}
const editingAi=ref(false)
const {data:ai,error:aiError,refresh:refreshAi}=useData('budgetAi',()=>screen.value==='properties' && admin.value?{}:null)
function closeAi(){editingAi.value=false}
watch(admin,ok=>{if(!ok && screen.value==='properties'){closeAi();back()}})
const management=computed(()=>account.value?.installationOwner && (account.value.otp || account.value.passkey))
const installationScreen=computed(()=>{
  const s=screen.value
  if(s==='resourceAdmin' && extension)return s
  if(s==='installation'||s==='telegram'||s==='users'||s==='installationAi')return s
})
watch(management,ok=>{if(!ok && installationScreen.value)back()})
function properties(){
  const {book,viewer}=state.value!
  previous=name.value=book.name
  previousId=bookId.value=viewer.bookId
  previousTimezone=book.default_timezone
  bookZone.value=previousTimezone||''
  previousFee=book.fee_category
  category.value=previousFee||''
  previousExceptionTags=book.exception_tags
  exceptionTags.value=previousExceptionTags.slice()
  request=requestKey()
  screen.value='properties'
}
watch(()=>props.initial,s=>{
  if(s==='properties'&&admin.value)properties()
  else screen.value=s
},{immediate:true})
watch(screen,s=>{
  if(s!==props.initial&&state.value)showCard({settings:s},props.initial!=='menu')
})
protect(()=>busy.value,()=>screen.value==='properties'&&!(name.value===previous&&bookId.value===previousId&&
  bookZone.value===(previousTimezone||'')&&category.value===(previousFee||'')&&
  JSON.stringify(exceptionTags.value)===JSON.stringify(previousExceptionTags)))
async function save(){
  if(busy.value)return
  error.value='';busy.value=true
  try{
    const feeCategory=category.value||null
    const defaultTimezone=bookZone.value||null
    const selected=new Set(exceptionTags.value)
    const tagsChanged=selected.size!==previousExceptionTags.length||previousExceptionTags.some(id=>!selected.has(id))
    await api('renameBook',request({name:name.value,previous,bookId:bookId.value,previousId,
      ...(defaultTimezone===previousTimezone?{}:{defaultTimezone,previousTimezone}),
      ...(feeCategory===previousFee?{}:{feeCategory,previousFee}),
      ...(tagsChanged?{exceptionTags:exceptionTags.value,previousExceptionTags}:{})}))
    await bootstrap()
    if(feeCategory!==previousFee||tagsChanged||defaultTimezone!==previousTimezone)changes.value++
    back()
    toast('Настройки бюджета сохранены')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>

<template>
  <People v-if="screen==='profile'||screen==='people'" :key="screen" :self="screen==='profile'" :go="go" :back="back" @close="emit('close')"/>
  <Archive v-else-if="screen==='archive'" :key="String(admin)" :to-settings="back" @close="emit('close')"/>
  <InstallationPanel v-else-if="management && installationScreen" :key="installationScreen"
    :title="titles[installationScreen]" :screen="installationScreen" :back="back" @users="screen='users'" @close="emit('close')"/>
  <Modal v-else :key="screen" :class="{'settings-menu':screen==='menu'}" :title="titles[screen]" :back="screen!=='menu'?back:undefined" :busy="busy" @close="emit('close')">
    <template v-if="screen==='menu'">
      <section class="settings-group">
        <h3>Мой аккаунт</h3>
        <small v-if="account?.telegram && !account.login && !account.passkey" class="backup-hint" :class="{warn:!telegramLogin}">
          {{telegramLogin?'Сейчас ты входишь только через Telegram. Добавь запасной способ входа на случай потери доступа.':'Владелец установки отключил вход через Telegram. Сохрани этот сеанс и обратись к владельцу.'}}
        </small>
        <small v-if="account?.passwordReset" class="warn" role="alert">Пароль сброшен. Кто-то 30 раз подряд ввёл верный пароль и неверный код. Этот сеанс остаётся открытым. За новым паролем обратись к администратору установки.</small>
        <button :autofocus="last==='account'" @click="screen='account'">
          <Icon name="lock"/><span>Логин и пароль</span><small v-if="account?.login">{{account.login}}</small><small v-else-if="account?.telegram || account?.passkey" class="mint">Добавить</small><Icon name="next" :size="16"/>
        </button>
        <button v-if="passkeyMode!=='off'" :aria-label="titles.passkeys" :autofocus="last==='passkeys'" @click="screen='passkeys'">
          <Icon name="key"/><span>{{titles.passkeys}}</span><small v-if="account?.passkey" class="mint">Подключены</small><Icon name="next" :size="16"/>
        </button>
        <button v-if="telegramLogin||account?.telegram" :aria-label="titles.linking" :autofocus="last==='linking'" @click="screen='linking'">
          <Icon name="send"/><span>{{titles.linking}}</span><small v-if="account?.telegram" :class="telegramLogin?'mint':'warn'">{{telegramLogin?'Подключён':'Вход выключен'}}</small><Icon name="next" :size="16"/>
        </button>
        <button :aria-label="titles.otp" aria-describedby="otp-status" :autofocus="last==='otp'" @click="screen='otp'">
          <Icon name="shield"/><span>{{titles.otp}}</span>
          <small id="otp-status" :class="{mint:account?.otp}">{{account?.otp?'Включены':'Выключены'}}</small><Icon name="next" :size="16"/>
        </button>
        <button :autofocus="last==='sessions'" @click="screen='sessions'">
          <Icon name="time"/><span>{{titles.sessions}}</span><Icon name="next" :size="16"/>
        </button>
        <label class="theme-choice">
          <Icon :name="dark?'moon':'sun'"/><span>Тема</span>
          <select v-model="theme">
            <option value="auto">Автоматически</option>
            <option value="light">Светлая</option>
            <option value="dark">Тёмная</option>
          </select>
          <Icon name="down" :size="16"/>
        </label>
      </section>
      <section v-if="state" class="settings-group">
        <h3>Я в бюджете «{{state.book.name}}»</h3>
        <button :autofocus="last==='profile'" @click="screen='profile'">
          <img v-if="state.viewer.icon" class="avatar" width="20" height="20" :src="icon(state.viewer.icon)" alt="">
          <Icon v-else name="person"/><span>Мой профиль</span><small>{{state.viewer.name}}</small><Icon name="next" :size="16"/>
        </button>
        <button :aria-label="titles.preferences" aria-describedby="preferences-hint" :autofocus="last==='preferences'" @click="screen='preferences'">
          <Icon name="filter"/><span>Предпочтения<small id="preferences-hint">Часовой пояс, ввод и остатки{{telegramChat?', Telegram':''}}</small></span><Icon name="next" :size="16"/>
        </button>
        <button :autofocus="last==='keys'" @click="screen='keys'">
          <Icon name="key"/><span>{{titles.keys}}</span><Icon name="next" :size="16"/>
        </button>
      </section>
      <section v-if="state" class="settings-group">
        <h3>{{admin?'Управление бюджетом':'Бюджет'}}</h3>
        <button v-if="extension" :autofocus="last==='resources'" @click="screen='resources'">
          <Icon name="wallet"/><span>{{titles.resources}}</span><Icon name="next" :size="16"/>
        </button>
        <button v-if="admin" :aria-label="titles.properties" aria-describedby="properties-hint" :autofocus="last==='properties'" @click="properties">
          <Icon name="wallet"/><span>{{titles.properties}}<small id="properties-hint">Название, ID, комиссия, теги и нейросеть</small></span><Icon name="next" :size="16"/>
        </button>
        <button :aria-label="admin?titles.people:'Участники'" :aria-describedby="admin?'people-hint':undefined" :autofocus="last==='people'" @click="screen='people'">
          <Icon name="people"/><span>{{admin?'Участники и приглашения':'Участники'}}<small v-if="admin" id="people-hint">Люди и сервисные аккаунты</small></span><Icon name="next" :size="16"/>
        </button>
        <button :autofocus="last==='archive'" @click="screen='archive'">
          <Icon name="transfer"/><span>{{admin?'Импорт и экспорт':'Добавить операции'}}</span><Icon name="next" :size="16"/>
        </button>
        <button @click="go('history')">
          <Icon name="history"/><span>История правок</span><Icon name="next" :size="16"/>
        </button>
      </section>
      <section v-if="account?.installationOwner" class="settings-group">
        <h3>Управление установкой</h3>
        <button v-if="!management" @click="screen='otp'">
          <Icon name="lock"/><span>Настроить двухфакторную защиту<small>{{passkeyMode==='off'?'Нужна для управления установкой':'Для управления нужны одноразовые коды или ключ доступа'}}</small></span><Icon name="next" :size="16"/>
        </button>
        <template v-else>
          <button :autofocus="last==='installation'" @click="screen='installation'">
            <Icon name="server"/><span>{{titles.installation}}</span><Icon name="next" :size="16"/>
          </button>
          <button :aria-label="titles.users" aria-describedby="users-hint" :autofocus="last==='users'" @click="screen='users'">
            <Icon name="people"/><span>{{titles.users}}<small id="users-hint">Аккаунты, регистрация, права и приглашения</small></span><Icon name="next" :size="16"/>
          </button>
          <button :autofocus="last==='telegram'" @click="screen='telegram'">
            <Icon name="send"/><span>{{titles.telegram}}</span><Icon name="next" :size="16"/>
          </button>
          <button v-if="extension" :autofocus="last==='resourceAdmin'" @click="screen='resourceAdmin'">
            <Icon name="server"/><span>{{titles.resourceAdmin}}</span><Icon name="next" :size="16"/>
          </button>
          <button :autofocus="last==='installationAi'" @click="screen='installationAi'">
            <Icon name="key"/><span>{{titles.installationAi}}</span><Icon name="next" :size="16"/>
          </button>
        </template>
      </section>
      <section class="settings-group">
        <h3>Помощь</h3>
        <div class="help flex wrap">
          <a class="link" href="https://about.drengi.app/ru/docs/start/" target="_blank" rel="noopener noreferrer">Первый день в Дреньгах ↗</a>
          <a class="link" href="https://about.drengi.app/ru/docs/model/" target="_blank" rel="noopener noreferrer">Как устроен учёт ↗</a>
          <a class="link" href="https://about.drengi.app/ru/docs/import/" target="_blank" rel="noopener noreferrer">Как перенести данные ↗</a>
          <a class="link" href="https://about.drengi.app/ru/docs/" target="_blank" rel="noopener noreferrer">Вся документация ↗</a>
        </div>
      </section>
      <small v-if="notice" role="status" class="mint">{{notice}}</small>
    </template>
    <component v-else-if="extension && state && screen==='resources'" :is="extension.book" v-model:busy="busy"/>
    <template v-else-if="screen==='account'">
      <small>Один вход для всех твоих бюджетов.</small>
      <p v-if="account?.telegram && !account.login && telegramLogin">Логин и пароль позволят тебе войти без Telegram. Вход через Telegram тоже сохранится.</p>
      <small v-else-if="account?.telegram && !account.login && !account.passkey" class="warn">Вход через Telegram выключен. Если потребуется повторное подтверждение, сохрани этот сеанс и обратись к владельцу установки.</small>
      <small v-if="local && account?.launcher && !account.otp">Твой личный файл Drengi.html продолжит открывать этот аккаунт. Не пересылай файл.</small>
      <Credentials mode="credentials" @busy="busy=$event" @done="back();toast('Логин и пароль сохранены')"/>
    </template>
    <Passkeys v-else-if="screen==='passkeys'" v-model:busy="busy"/>
    <TelegramAccount v-else-if="screen==='linking'" v-model:busy="busy" @done="back();toast('Telegram отключён')" @credentials="screen='account'"/>
    <TwoFactor v-else-if="screen==='otp'" v-model:busy="busy" @done="back" @credentials="screen='account'"/>
    <Sessions v-else-if="screen==='sessions'" v-model:busy="busy"/>
    <ApiKeys v-else-if="screen==='keys'"/>
    <template v-else-if="screen==='preferences'">
      <MemberZone v-model:busy="busy"/>
      <label class="inline"><input type="checkbox" v-model="prefs.fineTime">Тонкая работа со временем</label>
      <div class="field">
        <span>Валюта отчётов</span>
        <Picker create="asset" v-model="prefs.reportUnit" :options="unitOptions" label="Валюта отчётов" empty="Основная валюта бюджета"/>
      </div>
      <TelegramAccess v-if="telegramChat" v-model:busy="busy" @credentials="screen='account'"/>
      <h3>Чеки</h3>
      <div class="field">
        <label class="inline"><input name="receiptAuto" type="checkbox" v-model="prefs.receiptAuto">Сразу вносить расход по чеку</label>
        <small>Если известны счёт, сумма и валюта, расход попадёт в журнал до проверки, даже когда его распознал ИИ. Разбор по товарам всегда подтверждаешь ты или другой участник.</small>
      </div>
      <h3>Интерфейс</h3>
      <fieldset class="header-colors" aria-label="Цвет шапки">
        <div class="between color-demo" :style="headerTint">
          <span class="inline"><img :src="headerMark" width="22" height="22" alt="">Цвет шапки</span>
          <button type="button" class="inline" :aria-pressed="!headerTint" @click="prefs.headerColor=''">
            <Icon :name="headerTint?'undo':'check'" :size="15"/>По умолчанию
          </button>
        </div>
        <div class="swatches">
          <label v-for="c in bookColors" :key="c.id" :style="bookTint(c.id)" :title="c.name">
            <input type="radio" name="headerColor" v-model="prefs.headerColor" :value="c.id" :aria-label="c.name">
            <span><Icon v-if="prefs.headerColor===c.id" name="check" :size="17"/></span>
          </label>
        </div>
      </fieldset>
      <label class="inline"><input type="checkbox" v-model="prefs.month" @change="prefs.monthFolded=false">Сводка за месяц в боковом меню</label>
      <h3>Остатки</h3>
      <label class="inline"><input type="checkbox" v-model="prefs.debts">Учитывать долги</label>
      <label class="inline"><input type="checkbox" v-model="prefs.archive">С архивными счетами и валютами</label>
      <label class="inline"><input type="checkbox" v-model="prefs.zeros">Показывать нулевые</label>
    </template>
    <form v-else-if="screen==='properties' && state && admin" class="stack" method="post" @submit.prevent="save">
      <label class="field">Название бюджета
        <input name="budget" required maxlength="80" v-model="name" autocomplete="off" autofocus :disabled="busy">
      </label>
      <BookId v-model="bookId" existing :locked="state.viewer.idLocked" :busy="busy"/>
      <div class="field">
        <span>Часовой пояс бюджета</span>
        <Picker v-model="bookZone" :options="timezones" label="Часовой пояс бюджета" empty="Не задан" glyph="time" :disabled="busy"/>
        <small>Действует для участников и сервисных аккаунтов с выбором «По умолчанию». Если пояс не задан, в браузере используется пояс устройства, в API и MCP — UTC.</small>
      </div>
      <div class="field">
        <span>Категория комиссии по умолчанию</span>
        <Picker create="category" v-model="category" :options="list('category')" label="Категория комиссии по умолчанию"
          empty="Не выбрана" :disabled="busy"/>
        <small v-if="category && archivedBy.has(category)" class="warn">Категория в архиве. Выбери другую.</small>
      </div>
      <div class="field">
        <span>Теги исключительных операций</span>
        <div v-if="exceptionTags.length" class="flex wrap">
          <button v-for="id in exceptionTags" :key="id" class="chip" type="button" :disabled="busy"
            :aria-label="'Снять тег «'+path(id)+'»'" @click="exceptionTags=exceptionTags.filter(t=>t!==id)">
            {{path(id)}}{{archivedBy.has(id)?' · архив':''}} <Icon name="close" :size="13"/>
          </button>
          <button v-if="exceptionTags.length>1" type="button" class="link muted" :disabled="busy" @click="exceptionTags=[]">Снять все</button>
        </div>
        <Picker create="tag" v-model:selection="exceptionTags" :options="tagOptions" :disabled="busy"
          label="Теги исключительных операций" placeholder="Выбрать тег" glyph="tag"/>
        <small>Сводка за месяц и отчёты по умолчанию исключают доходы и расходы с любым из выбранных тегов.</small>
      </div>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">Сохранить</button>
    </form>
    <template v-if="screen==='properties' && state && admin">
      <button v-if="ai" class="between identity" aria-label="Нейросеть бюджета" aria-describedby="ai-state" :disabled="busy" @click="editingAi=true">
        <span><strong>Нейросеть бюджета</strong>
          <small id="ai-state">{{ai.own?(ai.shared?'Свои настройки вместо общих':'Своё подключение'):(ai.shared?'Настройки установки':'Не настроена')}}</small>
        </span>
        <small class="inline mint">{{ai.own?'Изменить':ai.shared?'Заменить':'Настроить'}}<Icon name="next" :size="16"/></small>
      </button>
      <button v-else-if="aiError" class="link" @click="refreshAi">Не удалось загрузить настройки нейросети. Повторить</button>
      <small v-else role="status">Загружаю настройки нейросети…</small>
      <Modal v-if="editingAi && ai" title="Нейросеть бюджета" :busy="busy" :back="closeAi" back-label="Назад к свойствам бюджета" @close="closeAi">
        <AiConnection :initial="ai" v-model:busy="busy" @saved="ai=$event"/>
      </Modal>
      <DeleteBook v-model:busy="busy" @credentials="screen='account'"/>
    </template>
  </Modal>
</template>

<style scoped>
.backup-hint {display:block;margin:4px 0 10px}
.settings-menu {max-height:calc(var(--space) - 12px)}
.settings-group {display:grid;grid-template-columns:minmax(0,1fr);overflow-wrap:anywhere}
.settings-group h3 {font-size:.87rem;font-weight:600;color:var(--mint-text);margin:0 0 5px}
.settings-group :is(button,.theme-choice) {display:flex;align-items:center;gap:11px;min-height:44px;padding:10px 12px;background:var(--layer)}
.settings-group button:first-of-type {border-radius:12px 12px 0 0}
.settings-group :is(button,.theme-choice):last-child {border-bottom-right-radius:12px;border-bottom-left-radius:12px}
.settings-group button+:is(button,.theme-choice) {border-top:1px solid var(--rule)}
.settings-group button:is(:hover,:focus-visible),.theme-choice:is(:hover,:focus-within) {background:var(--soft)}
.theme-choice {position:relative}
.theme-choice select {
  position:absolute;inset:0;width:100%;height:100%;appearance:none;cursor:pointer;
  margin:0;padding:0 39px 0 0;border:0;border-radius:inherit;background:transparent;
  color:var(--mint-text);text-align:right;text-align-last:right;font-size:.9rem;
}
.theme-choice option {color:var(--ink);background:var(--layer)}
.settings-group span {flex:1}
.settings-group small {display:block;font-weight:400}
.settings-group>.warn {margin-bottom:8px}
.settings-group span small {margin-top:3px}
.settings-group button>small {max-width:42%;text-align:right}
.settings-group svg {color:var(--muted)}
.help {gap:4px 18px}
</style>
