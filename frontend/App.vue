<script setup lang="ts">
import {computed,nextTick,provide,ref,watch} from 'vue'
import {account,api,asof,books,bootstrap,changes,dark,day,headerMark,headerTint,hidden,inviteToken,items,locked,navIcons,networkError,notice,now,pages,prefs,ratesVersion,refreshDeviceZone,savePreferences,setTheme,state,today,unavailable,zone,
  local,oauthTicket,bookUrl,operationLink,type JournalLocation,replaced,setupZones,telegramCallback,telegramLogin,type Page,type Go,type Filters} from './model'
import version from '../VERSION?raw'
import Access from './Access.vue'
import Setup from './Setup.vue'
import TelegramReturn from './TelegramReturn.vue'
import OAuthConsent from './OAuthConsent.vue'
import Books from './Books.vue'
import People from './People.vue'
import Settings from './Settings.vue'
import OtpOffer from './OtpOffer.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Entry from './Entry.vue'
import Account from './Account.vue'
import Journal from './Journal.vue'
import Balances from './Balances.vue'
import Statement from './Statement.vue'
import Settlements from './Settlements.vue'
import {debtInvite,followLinks,linked} from './debts'
import Receipts from './Receipts.vue'
import ReceiptReview from './ReceiptReview.vue'
import {receiptCount} from './model'
import Report from './Report.vue'
import Catalog from './Catalog.vue'
import History from './History.vue'
import OperationDialog from './OperationDialog.vue'
import Month from './Month.vue'

const path=()=>operationLink()?'journal':Object.hasOwn(pages,location.hash.slice(1))?location.hash.slice(1) as Page:'home'
const installation=local?'Локально':location.host
const page=ref<Page>(path())
const settings=ref<false|'menu'|'account'|'otp'|'preferences'>(false)
const reload=()=>location.reload()
const menu=ref(false), logout=ref(false), problem=ref(''), saving=ref(false)
let visits=0
const op=ref(''), reconcile=ref(''), reset=ref(0), revision=ref(0)
const initial=ref<Partial<Filters>>({})
const pendingLink=ref(''), located=ref<{op:string;offset:number}>()
function followOperation(){
  const link=operationLink()
  if(!link||!state.value)return
  pendingLink.value=link.stamp
  op.value=link.op
}
function position(place:JournalLocation){
  if(!pendingLink.value)return
  initial.value={from:place.day,to:place.day}
  located.value={op:op.value,offset:place.offset}
  pendingLink.value=''
}
watch(op,value=>{
  if(value)return
  pendingLink.value=''
  if(operationLink()&&state.value)history.replaceState(history.state,'',bookUrl(state.value.viewer.bookId)+'#journal')
})
const directory=ref(false), people=ref(false), entry=ref<InstanceType<typeof Entry>>()
const importedPeople=ref(false)
const review=ref(''), following=ref('')
function openReceipt(id:string,next=''){
  op.value=''
  review.value=id
  following.value=next
}
const queue=ref<InstanceType<typeof Receipts>>()
const dock:Page[]=['home','balances','report','journal','receipts']
const short={...pages,home:'Ввод',journal:'Журнал',history:'Правки'}
const menuPages=computed(()=>Object.entries(pages).filter(([k])=>k!=='history'&&
  (k!=='settlements'||page.value===k||Object.keys(linked.value).length)) as [Page,string][])
const desktopPages=computed(()=>menuPages.value.filter(([k])=>k!=='balances'))
followLinks()
watch(state,(v,previous)=>{
  if(v){
    if(!previous)followOperation()
    if(!previous && v.viewer.admin){
      try {
        importedPeople.value=sessionStorage.getItem('drengi:imported')===v.book.book
        sessionStorage.removeItem('drengi:imported')
      } catch { /* The same actions are available in Settings. */ }
    }
    return
  }
  importedPeople.value=false
  settings.value=directory.value=menu.value=logout.value=false
  people.value=false;op.value=review.value=reconcile.value=''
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
    if(receiptCount.value!==result.receiptCount){receiptCount.value=result.receiptCount;queue.value?.refresh()}
    if(state.value && (result.admin!==state.value.viewer.admin || result.name!==state.value.viewer.name ||
        result.icon!==state.value.viewer.icon || result.title!==state.value.book.name || result.bookId!==state.value.viewer.bookId ||
        result.revision!==state.value.revision)){await bootstrap();changes.value++}
  }
  catch {/* Keep the current view while the local server is offline. */}
}
setInterval(checkAccess,15000)
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload()})
function openSettings(){
  if(!account.value || locked.value)return
  if(location.hash==='#change-password')settings.value='account'
  else if(location.hash==='#preferences' && state.value)settings.value='preferences'
  else return
  history.replaceState(history.state,'',location.pathname+location.search)
}
window.addEventListener('hashchange',()=>{
  if(location.hash.startsWith('#invite=')||location.hash.startsWith('#debt='))location.reload()
  else openSettings()
})
const go:Go=(to,preset)=>{
  if(saving.value)return
  menu.value=false
  op.value=''
  if(page.value!==to || preset){
    // Only the page name enters browser history. No search terms or account names in URLs.
    revision.value=++visits
    history.pushState({visit:visits},'','#'+to)
    located.value=undefined
    initial.value=preset||{}
    page.value=to
  }
  window.scrollTo(0,0)
  if(to==='home' && !matchMedia('(pointer: coarse)').matches)
    nextTick(()=>document.querySelector<HTMLInputElement>('.composer .amount-input')?.focus({preventScroll:true}))
}
// Keep an open receipt review (and its unsaved choices) on screen.
provide('tagReport',computed(()=>saving.value||review.value?undefined:go))
window.addEventListener('popstate',e=>{
  if(operationLink())return reload()
  revision.value=e.state?.visit||0
  op.value='';menu.value=false
  located.value=undefined;pendingLink.value=''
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
if(!telegramCallback && oauthTicket===null)bootstrap().then(openSettings)
</script>
<template>
  <template v-if="!locked && !replaced && state">
    <a href="#main" class="skip" @click.prevent="$refs.content && ($refs.content as HTMLElement).focus()">К содержимому</a>
    <header class="topbar" :class="{colored:headerTint}" :style="headerTint">
      <div class="frame between">
        <a class="brand" href="#home" aria-label="Дреньги" @click.prevent="go('home')"><img :src="headerMark" alt=""><span>Дреньги</span></a>
        <button class="bookname" :disabled="saving" :aria-label="'Мои бюджеты · '+state.book.name" :title="state.book.name" @click="directory=true">
          <span class="led"></span><span>{{state.book.name}}</span><Icon name="down" :size="14"/>
        </button>
        <div class="inline utilities">
          <button class="iconbtn" :aria-label="hidden?'Показать суммы':'Скрыть суммы'" :title="hidden?'Показать суммы':'Скрыть суммы'" @click="hidden=!hidden"><Icon :name="hidden?'mask':'eye'"/></button>
          <button class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" :title="dark?'Светлая тема':'Тёмная тема'" @click="setTheme(!dark)"><Icon :name="dark?'sun':'moon'"/></button>
          <button class="iconbtn" aria-label="Настройки" title="Настройки" :disabled="saving" @click="settings='menu'"><Icon name="settings"/></button>
          <button class="iconbtn" aria-label="Закрыть доступ" title="Закрыть доступ" @click="logout=true" :disabled="saving"><Icon name="lock" :size="17"/></button>
        </div>
      </div>
    </header>
    <OtpOffer class="frame" @setup="settings='otp'"/>
    <aside v-if="importedPeople" class="frame panel stack" role="status">
      <strong>Импорт завершён</strong>
      <span>В файле несколько профилей. Их можно связать с участниками бюджета или пригласить людей по ссылке.</span>
      <div class="flex wrap">
        <button class="primary" @click="importedPeople=false;people=true">Участники и приглашения</button>
        <button class="soft" @click="importedPeople=false">Позже</button>
      </div>
    </aside>
    <div class="frame layout" :class="{home:page==='home',onlyBalances:page==='balances'}">
      <aside class="rail">
        <nav aria-label="Разделы">
          <button v-for="[k,name] in desktopPages" :key="k" :disabled="saving" @click="go(k)" :aria-current="page===k?'page':undefined">
            <Icon :name="navIcons[k]" :size="19"/>{{name}}<span v-if="k==='receipts'&&receiptCount" class="receipt-count" :aria-label="receiptCount+' на разбор'">{{receiptCount}}</span>
          </button>
        </nav>
        <Month v-if="prefs.month" :go="go"/>
        <div class="local-info inline"><Icon name="lock" :size="13"/>{{installation}} · {{version.trim()}}</div>
      </aside>
      <main ref="content" id="main" tabindex="-1">
        <p v-if="networkError" class="warn" role="alert">{{networkError}} <button class="link" @click="bootstrap();changes++">Повторить</button></p>
        <div v-show="page==='home'" class="workspace">
          <Entry ref="entry" @saved="saved" @busy="saving=$event" @reconcile="reconcile=$event"/>
          <Journal daily :go="go" :saving="saving" :reset="reset" @open="op=$event"/>
        </div>
        <KeepAlive :max="5" exclude="Settlements">
          <Journal v-if="page==='journal'&&!pendingLink" :initial="initial" :located="located" :reveal="!op" :go="go" @open="op=$event" :key="page+revision+(located?.op||'')"/>
          <Statement v-else-if="page==='statement'" :initial="initial" :go="go" @open="op=$event" @receipt="openReceipt" :key="page+revision"/>
          <Settlements v-else-if="page==='settlements'" :initial="initial" :go="go" @open="op=$event" :key="page+revision"/>
          <Receipts ref="queue" v-else-if="page==='receipts'" :key="page+revision" @review="openReceipt"/>
          <Report v-else-if="page==='report'" :initial="initial" :go="go" :key="page+revision"/>
          <Catalog v-else-if="page==='catalog'" :initial="initial" :go="go" @receipt="openReceipt" :key="page+revision"/>
          <History v-else-if="page==='history'" :key="page+revision"/>
        </KeepAlive>
      </main>
      <Balances v-show="page==='home'||page==='balances'" :wide="page==='balances'" :go="go"/>
    </div>
    <nav class="dock" aria-label="Навигация">
      <button v-for="k in dock" :key="k" :disabled="saving" @click="go(k)" :aria-current="page===k?'page':undefined">
        <Icon :name="navIcons[k]" :size="20"/>{{short[k]}}<span v-if="k==='receipts'&&receiptCount" class="receipt-count" :aria-label="receiptCount+' на разбор'">{{receiptCount>99?'99+':receiptCount}}</span>
      </button>
      <button :disabled="saving" @click="menu=true" :aria-current="!dock.includes(page)?'page':undefined"><Icon name="menu" :size="20"/>Ещё</button>
    </nav>
    <Modal v-if="menu" title="Разделы" @close="menu=false">
      <nav class="all-pages"><button v-for="[k,name] in menuPages" :key="k" :aria-current="page===k?'page':undefined" @click="go(k)">
        <Icon :name="navIcons[k]"/>{{name}}</button></nav>
      <small>Дреньги {{version.trim()}} · {{state.book.name}} · {{installation}}</small>
    </Modal>
    <ReceiptReview v-if="review" :key="review" :id="review" :next="!!following" @close="review=''" @receipt="openReceipt"
      @open="op=$event" @next="openReceipt(following,queue?.next(following))"/>
    <OperationDialog v-if="op" :key="op" :op="op" :stamp="pendingLink" @located="position" @close="op=''" @saved="saved" @receipt="openReceipt" @reconcile="reconcile=$event"/>
    <Account v-if="reconcile&&items[reconcile]" :account="reconcile" focus-cut @close="reconcile=''" @receipt="openReceipt"
      @settlements="go('settlements',{account:$event})"/>
    <Modal v-if="directory" title="Мои бюджеты" @close="directory=false">
      <Books :draft="entry?.hasDraft" @close="directory=false"/>
    </Modal>
    <People v-if="people" :go="go" @close="people=false"/>
    <Modal v-if="logout" title="Закрыть доступ?" @close="logout=false">
      <p>Сеанс завершится во всех вкладках этого браузера. Для повторного входа {{local&&!account?.login?'открой личный файл Drengi.html':account?.telegram&&telegramLogin?'используй Telegram или логин и пароль':'используй логин и пароль'}}.{{account?.otp?' Также понадобится одноразовый код.':''}}</p>
      <p class="warn" v-if="problem">{{problem}}</p>
      <div class="flex wrap"><button class="soft" @click="logout=false">Остаться</button><button class="primary" @click="exit">Закрыть доступ</button></div>
    </Modal>
  </template>
  <main v-else class="gate">
    <section class="panel">
      <div class="between">
        <span class="brand"><img src="./mark.svg" alt="">Дреньги</span>
        <button v-if="setupZones||telegramCallback||oauthTicket!==null" class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" @click="dark=!dark">
          <Icon :name="dark?'sun':'moon'"/>
        </button>
      </div>
      <label v-if="debtInvite" class="field">Приглашение к взаиморасчётам
        <input readonly :value="debtInvite" autocomplete="off" spellcheck="false" @focus="($event.target as HTMLInputElement).select()">
        <small>Войди в свой бюджет. Если он на другом сервере, скопируй ссылку и вставь в настройках долгового счёта там.</small>
      </label>
      <template v-if="replaced">
        <h1>Данные бюджета заменены</h1>
        <p role="alert">Чтобы не записать старый черновик в новый бюджет, открой обновлённую версию.</p>
        <button class="primary" @click="reload">Перезагрузить страницу</button>
      </template>
      <TelegramReturn v-else-if="telegramCallback" :callback="telegramCallback"/>
      <OAuthConsent v-else-if="oauthTicket!==null" :ticket="oauthTicket"/>
      <Setup v-else-if="setupZones"/>
      <Access v-else-if="locked||account && inviteToken!==null"/>
      <template v-else-if="account && (unavailable||!books.length)">
        <div class="between">
          <h1>Мои бюджеты</h1>
          <button class="iconbtn" aria-label="Настройки" title="Настройки" @click="settings='menu'"><Icon name="settings"/></button>
        </div>
        <p v-if="unavailable && 'deleted' in unavailable" class="mint" role="status">Бюджет «{{unavailable.deleted}}» удалён.</p>
        <p v-else-if="unavailable" class="warn" role="alert">{{unavailable.error}}</p>
        <Books/>
        <OtpOffer @setup="settings='otp'"/>
        <button class="link" @click="exit">Выйти из аккаунта</button>
        <p v-if="problem" class="warn" role="alert">{{problem}}</p>
      </template>
      <template v-else-if="networkError"><p class="warn">{{networkError}}</p><button class="primary" @click="bootstrap">Повторить</button></template>
      <p class="muted" role="status" v-else>Открываю Дреньги…</p>
    </section>
  </main>
  <div class="toast" role="status" v-if="notice && !locked && !settings"><Icon name="check"/>{{notice}}</div>
  <Settings v-if="settings && account && !locked && !replaced" :go="go" :initial="settings" @close="settings=false"/>
</template>
