<script setup lang="ts">
import {nextTick,ref,watch} from 'vue'
import {account,accounts,api,asof,books,bootstrap,changes,dark,day,hidden,icon,inviteToken,iso,locked,navIcons,networkError,notice,now,pages,prefs,ratesVersion,refreshDeviceZone,savePreferences,setTheme,state,today,unavailable,unitOptions,zone,
  items,list,local,replaced,requestKey,setupZones,type Page,type Go,type Filters} from './model'
import version from '../VERSION?raw'
import Access from './Access.vue'
import Setup from './Setup.vue'
import Books from './Books.vue'
import People from './People.vue'
import ApiKeys from './ApiKeys.vue'
import Archive from './Archive.vue'
import MemberZone from './MemberZone.vue'
import Picker from './Picker.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Entry from './Entry.vue'
import Journal from './Journal.vue'
import Balances from './Balances.vue'
import Statement from './Statement.vue'
import Report from './Report.vue'
import Catalog from './Catalog.vue'
import History from './History.vue'
import OperationDialog from './OperationDialog.vue'
import Month from './Month.vue'

const path=()=>Object.hasOwn(pages,location.hash.slice(1))?location.hash.slice(1) as Page:'home'
const installation=local?'Локально':location.host
const page=ref<Page>(path())
const settings=ref(false), archive=ref(false), apiKeys=ref(false), settingBusy=ref(false), feeError=ref('')
const reload=()=>location.reload()
let settingRequest=requestKey()
async function chooseFee(id:string){
  const previous=state.value!.book.fee_category, feeCategory=id||null
  if(settingBusy.value||feeCategory===previous)return
  settingBusy.value=true;feeError.value=''
  try{
    await api('settings',settingRequest({feeCategory,previous}))
    settingRequest=requestKey()
    await bootstrap();changes.value++
  }catch(e){feeError.value=(e as Error).message}
  finally{settingBusy.value=false}
}
const menu=ref(false), logout=ref(false), problem=ref(''), saving=ref(false)
let visits=0
const op=ref(''), reset=ref(0), revision=ref(0)
const initial=ref<Partial<Filters>>({})
const directory=ref(false), people=ref<'self'|'all'>(), entry=ref<InstanceType<typeof Entry>>()
const importedPeople=ref(false)
const dock:Page[]=['home','balances','report','journal','statement']
const short={home:'Ввод',journal:'Журнал',balances:'Остатки',report:'Отчёты',statement:'Выписка',history:'Правки',catalog:'Справочники'}
const menuPages=Object.entries(pages).filter(([k])=>k!=='history') as [Page,string][]
const desktopPages=menuPages.filter(([k])=>k!=='balances')
watch(state,(v,previous)=>{
  if(v){
    if(!previous && v.viewer.admin){
      try {
        importedPeople.value=sessionStorage.getItem('drengi:imported')===v.book.book
        sessionStorage.removeItem('drengi:imported')
      } catch { /* The same actions are available in Settings. */ }
    }
    return
  }
  importedPeople.value=false
  settings.value=archive.value=apiKeys.value=directory.value=menu.value=logout.value=false
  people.value=undefined;op.value=''
})
function refreshDay(){
  refreshDeviceZone()
  const d=now().slice(0,10)
  if (today.value===d)return
  if(day.value===today.value && !entry.value?.keepDay) day.value=d
  if(asof.value===today.value) asof.value=d
  today.value=d
}
watch(zone,refreshDay)
watch([page,state],([k,s])=>document.title=s?pages[k]+' · '+s.book.name+' · Дреньги':'Дреньги',{immediate:true})
let lastSeen=Date.now()
document.addEventListener('visibilitychange',()=>{
  if(document.hidden)lastSeen=Date.now()
  else {
    refreshDay()
    entry.value?.tick()
    if(state.value && Date.now()-lastSeen>30000) {bootstrap();changes.value++}
    else if(state.value)void checkAccess()
  }
})
setInterval(refreshDay,30000)
async function checkAccess(){
  if(document.hidden||locked.value||!state.value)return
  try {
    const result=await api('ratesVersion')
    ratesVersion.value=result.ratesVersion
    if(state.value && (result.admin!==state.value.viewer.admin || result.name!==state.value.viewer.name ||
        result.icon!==state.value.viewer.icon || result.title!==state.value.book.name || result.bookLogin!==state.value.viewer.bookLogin ||
        result.revision!==state.value.revision)){await bootstrap();changes.value++}
  }
  catch {/* Keep the current view while the local server is offline. */}
}
setInterval(checkAccess,15000)
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload()})
window.addEventListener('hashchange',()=>{if(location.hash.startsWith('#invite='))location.reload()})
const go:Go=(to,preset)=>{
  if(saving.value)return
  menu.value=false
  op.value=''
  if(page.value!==to || preset){
    // Only the page name enters browser history. No search terms or account names in URLs.
    revision.value=++visits
    history.pushState({visit:visits},'','#'+to)
    initial.value=preset||{}
    page.value=to
  }
  window.scrollTo(0,0)
  if(to==='home' && !matchMedia('(pointer: coarse)').matches)
    nextTick(()=>document.querySelector<HTMLInputElement>('.composer .amount-input')?.focus({preventScroll:true}))
}
window.addEventListener('popstate',e=>{
  revision.value=e.state?.visit||0
  op.value='';menu.value=false
  initial.value={};page.value=path()
})
function saved(d:string){
  if(page.value==='home'){day.value=d;reset.value++}
  op.value=''
}
async function exit(){
  problem.value=''
  try{
    await savePreferences()
    await api('logout')
  }catch(e){problem.value=(e as Error).message}
}
bootstrap()
</script>
<template>
  <template v-if="!locked && !replaced && state">
    <a href="#main" class="skip" @click.prevent="$refs.content && ($refs.content as HTMLElement).focus()">К содержимому</a>
    <header class="topbar">
      <div class="frame between">
        <a class="brand" href="#home" aria-label="Дреньги" @click.prevent="go('home')"><img src="./mark.svg" alt=""><span>Дреньги</span></a>
        <button class="bookname" :disabled="saving" :aria-label="'Мои бюджеты · '+state.book.name" :title="state.book.name" @click="directory=true">
          <span class="led"></span><span>{{state.book.name}}</span><Icon name="down" :size="14"/>
        </button>
        <div class="inline utilities">
          <button class="iconbtn" :aria-label="hidden?'Показать суммы':'Скрыть суммы'" :title="hidden?'Показать суммы':'Скрыть суммы'" @click="hidden=!hidden"><Icon :name="hidden?'mask':'eye'"/></button>
          <button class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" :title="dark?'Светлая тема':'Тёмная тема'" @click="setTheme(!dark)"><Icon :name="dark?'sun':'moon'"/></button>
          <button class="iconbtn" aria-label="Настройки" title="Настройки" :disabled="saving" @click="settings=true"><Icon name="settings"/></button>
          <button class="iconbtn" aria-label="Закрыть доступ" title="Закрыть доступ" @click="logout=true" :disabled="saving"><Icon name="lock" :size="17"/></button>
        </div>
      </div>
    </header>
    <aside v-if="importedPeople" class="frame panel stack" role="status">
      <strong>Импорт завершён</strong>
      <span>В файле несколько профилей. Их можно связать с участниками бюджета или пригласить людей по ссылке.</span>
      <div class="flex wrap">
        <button class="primary" @click="importedPeople=false;people='all'">Участники и приглашения</button>
        <button class="soft" @click="importedPeople=false">Позже</button>
      </div>
    </aside>
    <div class="frame layout" :class="{home:page==='home',onlyBalances:page==='balances'}">
      <aside class="rail">
        <nav aria-label="Разделы">
          <button v-for="[k,name] in desktopPages" :key="k" :disabled="saving" @click="go(k)" :aria-current="page===k?'page':undefined">
            <Icon :name="navIcons[k]" :size="19"/>{{name}}
          </button>
        </nav>
        <Month v-if="prefs.month" :go="go"/>
        <div class="local-info"><span class="inline"><Icon name="lock" :size="13"/>{{installation}} · {{version.trim()}}</span>
          <span v-if="state.book.imported_through">Архив по {{iso(state.book.imported_through)}}</span>
        </div>
      </aside>
      <main ref="content" id="main" tabindex="-1">
        <p v-if="networkError" class="warn" role="alert">{{networkError}} <button class="link" @click="bootstrap();changes++">Повторить</button></p>
        <div v-show="page==='home'" class="workspace">
          <Entry ref="entry" @saved="saved" @busy="saving=$event"/>
          <Journal daily :go="go" :saving="saving" :reset="reset" @open="op=$event"/>
        </div>
        <KeepAlive :max="5">
          <Journal v-if="page==='journal'" :initial="initial" :go="go" @open="op=$event" :key="page+revision"/>
          <Statement v-else-if="page==='statement'" :initial="initial" :go="go" @open="op=$event" :key="page+revision"/>
          <Report v-else-if="page==='report'" :initial="initial" :go="go" :key="page+revision"/>
          <Catalog v-else-if="page==='catalog'" :initial="initial" :go="go" :key="page+revision"/>
          <History v-else-if="page==='history'" :key="page+revision"/>
        </KeepAlive>
      </main>
      <Balances v-show="page==='home'||page==='balances'" :wide="page==='balances'" :go="go"/>
    </div>
    <nav class="dock" aria-label="Навигация">
      <button v-for="k in dock" :key="k" :disabled="saving" @click="go(k)" :aria-current="page===k?'page':undefined">
        <Icon :name="navIcons[k]" :size="20"/>{{short[k]}}
      </button>
      <button :disabled="saving" @click="menu=true" :aria-current="page==='catalog'?'page':undefined"><Icon name="menu" :size="20"/>Ещё</button>
    </nav>
    <Modal v-if="menu" title="Разделы" @close="menu=false">
      <nav class="all-pages"><button v-for="[k,name] in menuPages" :key="k" :aria-current="page===k?'page':undefined" @click="go(k)">
        <Icon :name="navIcons[k]"/>{{name}}</button></nav>
      <small>Дреньги {{version.trim()}} · {{state.book.name}} · {{installation}}</small>
    </Modal>
    <OperationDialog v-if="op" :op="op" @close="op=''" @saved="saved"/>
    <Modal v-if="directory" title="Мои бюджеты" @close="directory=false">
      <Books :draft="entry?.hasDraft" @close="directory=false" @people="directory=false;people='all'"/>
    </Modal>
    <People v-if="people" :go="go" :self="people==='self'" @close="people=undefined"/>
    <ApiKeys v-if="apiKeys" :key="String(state.viewer.admin)" @close="apiKeys=false"/>
    <Modal v-if="settings" title="Настройки" :busy="settingBusy" @close="settings=false;feeError=''">
      <button class="between identity" :disabled="settingBusy" @click="settings=false;people='self'">
        <img class="avatar" v-if="items[state.viewer.member]?.icon" :src="icon(items[state.viewer.member]?.icon)" alt="">
        <Icon v-else name="person" :size="21"/>
        <span><strong>{{state.viewer.name}}</strong><small>Мой профиль · {{state.book.name}}</small></span><Icon name="next" :size="15"/>
      </button>
      <div class="flex wrap">
        <button class="link" :disabled="settingBusy" @click="settings=false;directory=true"><Icon name="wallet"/>Бюджеты и аккаунт</button>
        <button class="link" :disabled="settingBusy" @click="settings=false;people='all'"><Icon name="people"/>Участники и приглашения</button>
        <button class="link" :disabled="settingBusy" @click="settings=false;apiKeys=true"><Icon name="key"/>API-ключи</button>
      </div>
      <h3>Мои настройки в этом бюджете</h3>
      <MemberZone v-model:busy="settingBusy"/>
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
      <label class="inline"><input type="checkbox" v-model="prefs.archive">С архивными счетами</label>
      <label class="inline"><input type="checkbox" v-model="prefs.zeros">Показывать нулевые</label>
      <h3>Общие настройки бюджета</h3>
      <div class="field">
        <span>Категория комиссии по умолчанию</span>
        <Picker :model-value="state.book.fee_category||''" :options="list('category')" label="Категория комиссии по умолчанию"
          empty="Не выбрана" :disabled="settingBusy" @pick="chooseFee"/>
        <p v-if="feeError" class="warn" role="alert">{{feeError}}</p>
      </div>
      <button class="soft" :disabled="settingBusy" @click="settings=false;go('history')"><Icon name="history"/>История правок<Icon name="next" :size="14"/></button>
      <button class="soft" :disabled="settingBusy" @click="settings=false;archive=true">
        <Icon name="transfer"/>{{state.viewer.admin?'Импорт и экспорт':'Добавить операции'}}<Icon name="next" :size="14"/>
      </button>
    </Modal>
    <Archive v-if="archive" @close="archive=false"/>
    <Modal v-if="logout" title="Закрыть доступ?" @close="logout=false">
      <p>Сеанс завершится во всех вкладках этого браузера. Для повторного входа {{local&&!account?.login?'открой личный файл Drengi.html.':'используй логин и пароль.'}}</p>
      <p class="warn" v-if="problem">{{problem}}</p>
      <div class="flex wrap"><button class="soft" @click="logout=false">Остаться</button><button class="primary" @click="exit">Закрыть доступ</button></div>
    </Modal>
    <div class="toast" role="status" v-if="notice"><Icon name="check"/>{{notice}}</div>
  </template>
  <main v-else class="gate">
    <section class="panel">
      <div class="between">
        <span class="brand"><img src="./mark.svg" alt="">Дреньги</span>
        <button v-if="setupZones" class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" @click="dark=!dark">
          <Icon :name="dark?'sun':'moon'"/>
        </button>
      </div>
      <template v-if="replaced">
        <h1>Данные бюджета заменены</h1>
        <p role="alert">Чтобы не записать старый черновик в новый бюджет, открой обновлённую версию.</p>
        <button class="primary" @click="reload">Перезагрузить страницу</button>
      </template>
      <Setup v-else-if="setupZones"/>
      <Access v-else-if="locked||account && inviteToken!==null"/>
      <template v-else-if="account && (unavailable||!books.length)">
        <h1>Мои бюджеты</h1>
        <p v-if="unavailable" class="warn" role="alert">{{unavailable}}</p>
        <Books/>
      </template>
      <template v-else-if="networkError"><p class="warn">{{networkError}}</p><button class="primary" @click="bootstrap">Повторить</button></template>
      <p class="muted" role="status" v-else>Открываю Дреньги…</p>
    </section>
  </main>
</template>
