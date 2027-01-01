<script setup lang="ts">
import {computed,nextTick,provide,ref,watch} from 'vue'
import {account,api,books,bootstrap,changes,dark,day,headerMark,headerTint,hidden,inviteToken,items,locked,navIcons,networkError,notice,now,pages,prefs,selectionZone,zoneName,refreshDeviceZone,savePreferences,theme,state,today,unavailable,zone,
  local,oauthTicket,type JournalLocation,reloadBook,replaced,setupZones,telegramCallback,telegramLogin,type Page,type Go} from './model'
import {card,closeCard,follow,initial,link,navigate,page,refreshCalendar,routeError,saving,shortLink,showCard,startNavigation,visitId} from './navigation'
import type {Screen} from './views'
import Access from './Access.vue'
import Setup from './Setup.vue'
import TelegramReturn from './TelegramReturn.vue'
import OAuthConsent from './OAuthConsent.vue'
import Books from './Books.vue'
import Settings from './Settings.vue'
import {extension,version} from './extension'
import OtpOffer from './OtpOffer.vue'
import UpdateNotice from './UpdateNotice.vue'
import Welcome from './Welcome.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Entry from './Entry.vue'
import Account from './Account.vue'
import Journal from './Journal.vue'
import Balances from './Balances.vue'
import Statement from './Statement.vue'
import {lazy} from './lazy'
import {debtInvite,followLinks,linked,syncLinks} from './debts'
import {startSync} from './sync'
import Receipts from './Receipts.vue'
import ReceiptReview from './ReceiptReview.vue'
import {receiptCount} from './model'
import Report from './Report.vue'
import History from './History.vue'
import OperationDialog from './OperationDialog.vue'
import Month from './Month.vue'

const Catalog=lazy(()=>import('./Catalog.vue'))
const Settlements=lazy(()=>import('./Settlements.vue'))

// Match the sidebar breakpoints in style.css without reacting to keyboard height.
function narrow(width:number){
  const query=matchMedia(`(max-width:${width}px)`)
  const matches=ref(query.matches)
  query.onchange=e=>{matches.value=e.matches}
  return matches
}
const hideMonth=narrow(1040), hideBalances=narrow(820)
const installation=local?'Локально':location.host
const localSettings=ref<Screen>()
const settings=computed(()=>state.value?card.value.settings:localSettings.value)
const menu=ref(false), logout=ref(false), problem=ref('')
const op=computed(()=>card.value.op)
const review=computed(()=>card.value.receipt)
const reconcile=ref(''),homeSaves=ref(0)
const located=ref<JournalLocation&{op:string}>()
watch(visitId,()=>{located.value=undefined;menu.value=false;reconcile.value='';directory.value=false})
function position(place:JournalLocation){
  if(shortLink.value&&op.value)located.value={...place,op:op.value}
}
const filters=computed(()=>located.value?{from:located.value.day,to:located.value.day}:initial.value.filters)
const directory=ref(false), entry=ref<InstanceType<typeof Entry>>()
const importedPeople=ref(false)
const operations=ref<InstanceType<typeof Journal|typeof Statement>>()
const queue=ref<InstanceType<typeof Receipts>>()
const following=computed(()=>review.value&&queue.value?.next(review.value))
function openReceipt(id:string){
  showCard({item:card.value.item,receipt:id})
}
const dock:Page[]=['home','balances','report','journal','receipts']
const short={...pages,home:'Ввод',journal:'Журнал',history:'Правки'}
const menuPages=computed(()=>Object.entries(pages).filter(([k])=>k!=='history'&&
  (k!=='settlements'||page.value===k||Object.keys(linked.value).length)) as [Page,string][])
const desktopPages=computed(()=>menuPages.value.filter(([k])=>k!=='balances'))
followLinks()
watch(state,(v,previous)=>{
  if(v){
    if(!previous)startNavigation()
    if(!previous && v.viewer.admin){
      try {
        importedPeople.value=sessionStorage.getItem('drengi:imported')===v.book.book
        sessionStorage.removeItem('drengi:imported')
      } catch { /* The same actions are available in Settings. */ }
    }
    return
  }
  importedPeople.value=false
  homeSaves.value=0
  localSettings.value=undefined
  directory.value=menu.value=logout.value=false
  card.value={};reconcile.value=''
})
function refreshDay(){
  refreshDeviceZone()
  refreshCalendar()
  const d=now().slice(0,10)
  if (today.value===d)return
  today.value=d
}
watch(zone,refreshDay)
watch([page,state],([k,s])=>document.title=s?pages[k]+' · '+s.book.name+' · Дреньги':'Дреньги',{immediate:true})
document.addEventListener('visibilitychange',()=>{
  if(!document.hidden){refreshDay();entry.value?.tick()}
})
setInterval(refreshDay,30000)
const header=ref<{syncSummary?:(resume:boolean)=>((data:unknown)=>void)|undefined}>()
watch(()=>!locked.value&&!replaced.value&&state.value?.viewer.access_id,(access,_,cleanup)=>{
  if(!access)return
  let refresh=false
  cleanup(startSync(async ({signal,resume,long,retry})=>{
    const catalog=state.value!
    // On a long return the catalog already checks access and pending receipts.
    refresh ||= long
    // A failing optional section must not keep the budget out of sync.
    const summary=retry?undefined:header.value?.syncSummary?.(resume||refresh)
    const direct=refresh
    if(!refresh){
      const links=retry?undefined:syncLinks(resume)
      const result=await api('syncState',{links:!!links,resources:!!summary},signal)
      if(signal.aborted||catalog!==state.value)return
      if(result.resources)summary?.(result.resources)
      refresh=result.admin!==catalog.viewer.admin || result.name!==catalog.viewer.name ||
        result.icon!==catalog.viewer.icon || result.title!==catalog.book.name || result.bookId!==catalog.viewer.bookId ||
        result.revision!==catalog.revision
      if(!refresh){
        if(result.links)links?.(result.links)
        if(receiptCount.value!==result.receiptCount){receiptCount.value=result.receiptCount;queue.value?.refresh()}
        return
      }
    }
    await bootstrap({signal,summary:direct?summary:undefined})
    if(!signal.aborted){refresh=false;changes.value++}
  }))
})
window.addEventListener('pageshow',e=>{if(e.persisted)location.reload()})
function openSettings(screen:Screen){
  if(state.value)showCard({settings:screen})
  else localSettings.value=screen
}
const go:Go=(to,preset)=>{
  menu.value=false
  navigate(to,preset)
  if(to==='home' && !matchMedia('(pointer: coarse)').matches)
    nextTick(()=>document.querySelector<HTMLInputElement>('.composer .amount-input')?.focus({preventScroll:true}))
}
provide('tagReport',computed(()=>saving.value||review.value?undefined:go))
function saved(d:string){
  if(page.value==='home'){day.value=d;homeSaves.value++}
  if(op.value)closeCard()
}
window.addEventListener('beforeunload',e=>{
  if(entry.value?.hasDraft){e.preventDefault();e.returnValue=true}
})
async function exit(){
  problem.value=''
  try{
    await savePreferences()
    await api('logout')
  }catch(e){problem.value=(e as Error).message}
}
if(!telegramCallback && oauthTicket===null)bootstrap().then(()=>{
  if(!state.value&&account.value&&location.hash==='#change-password')localSettings.value='account'
})
</script>
<template>
  <template v-if="!locked && !replaced && state">
    <a href="#main" class="skip" @click.prevent="$refs.content && ($refs.content as HTMLElement).focus()">К содержимому</a>
    <header class="topbar" :class="{colored:headerTint}" :style="headerTint">
      <div class="frame between">
        <a class="brand" :href="link('home')" aria-label="Дреньги" @click="follow($event,()=>go('home'))"><img :src="headerMark" alt=""><span>Дреньги</span></a>
        <button class="bookname" :disabled="saving" :aria-label="'Мои бюджеты · '+state.book.name" :title="state.book.name" @click="directory=true">
          <span class="led"></span><span>{{state.book.name}}</span><Icon name="down" :size="14"/>
        </button>
        <div class="inline utilities">
          <button class="iconbtn" :aria-label="hidden?'Показать суммы':'Скрыть суммы'" :title="hidden?'Показать суммы':'Скрыть суммы'" @click="hidden=!hidden"><Icon :name="hidden?'mask':'eye'"/></button>
          <button class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" :title="dark?'Светлая тема':'Тёмная тема'" @click="theme=dark?'light':'dark'"><Icon :name="dark?'sun':'moon'"/></button>
          <button class="iconbtn" aria-label="Настройки" title="Настройки" :disabled="saving" @click="openSettings('menu')"><Icon name="settings"/></button>
          <button class="iconbtn" aria-label="Закрыть доступ" title="Закрыть доступ" @click="logout=true" :disabled="saving"><Icon name="lock" :size="17"/></button>
        </div>
      </div>
    </header>
    <UpdateNotice v-if="!debtInvite" class="frame" :draft="entry?.hasDraft" :busy="saving"/>
    <component v-if="extension" :is="extension.header" :key="state.book.book" ref="header" class="frame"/>
    <OtpOffer class="frame" @setup="openSettings('otp')"/>
    <aside v-if="importedPeople" class="frame panel stack" role="status">
      <strong>Импорт завершён</strong>
      <span>В файле несколько профилей. Их можно связать с участниками бюджета или пригласить людей по ссылке.</span>
      <div class="flex wrap">
        <button class="primary" @click="importedPeople=false;openSettings('people')">Участники и приглашения</button>
        <button class="soft" @click="importedPeople=false">Позже</button>
      </div>
    </aside>
    <div class="frame layout" :class="{home:page==='home',onlyBalances:page==='balances'}">
      <aside class="rail">
        <nav aria-label="Разделы">
          <a v-for="[k,name] in desktopPages" :key="k" :href="link(k)" :aria-disabled="saving" @click="follow($event,()=>go(k))" :aria-current="page===k?'page':undefined">
            <Icon :name="navIcons[k]" :size="19"/>{{name}}<span v-if="k==='receipts'&&receiptCount" class="receipt-count" :aria-label="receiptCount+' на разбор'">{{receiptCount}}</span>
          </a>
        </nav>
        <Month v-if="prefs.month&&!hideMonth"/>
        <div class="local-info inline"><Icon name="lock" :size="13"/>{{installation}} · {{version}}</div>
      </aside>
      <main ref="content" id="main" tabindex="-1">
        <p v-if="networkError" class="warn" role="alert">{{networkError}} <button class="link" @click="bootstrap();changes++">Повторить</button></p>
        <p v-if="routeError" role="alert" class="panel warn">{{routeError}} <button class="link" @click="go('home')">К вводу операций</button></p>
        <div v-if="selectionZone" class="flex wrap micro selection-zone">
          <Icon name="time" :size="15"/>Выборка · {{zoneName(selectionZone)}}
          <button class="link" @click="selectionZone=''">Мой пояс · {{zoneName(zone)}}</button>
        </div>
        <div v-show="page==='home'&&!routeError" class="workspace">
          <Welcome v-if="!homeSaves&&!prefs.hideWelcome"/>
          <Entry ref="entry" @saved="saved" @busy="saving=$event" @reconcile="reconcile=$event"/>
          <Journal ref="operations" v-if="page==='home'&&!routeError" :key="visitId" daily :keep-day="entry?.keepDay" :initial="filters" :saving="saving" :reset="homeSaves"/>
        </div>
        <template v-if="!routeError">
          <Balances v-if="page==='balances'" :key="visitId" wide :go="go"/>
          <Journal ref="operations" v-else-if="page==='journal'&&(!shortLink||located)" :initial="filters" :located="located" :reveal="!op" :key="visitId"/>
          <Statement ref="operations" v-else-if="page==='statement'" :initial="filters" :go="go" @receipt="openReceipt" :key="visitId"/>
          <Settlements v-else-if="page==='settlements'" :initial="filters" :go="go" :key="visitId"/>
          <Receipts ref="queue" v-else-if="page==='receipts'" :key="visitId"/>
          <Report v-else-if="page==='report'" :initial="filters" :key="visitId"/>
          <Catalog v-else-if="page==='catalog'" :initial="filters" :go="go" @receipt="openReceipt" :key="visitId"/>
          <History v-else-if="page==='history'" :key="visitId"/>
        </template>
      </main>
      <Balances v-if="!routeError&&page==='home'" :key="visitId" :go="go" :hidden="hideBalances"/>
    </div>
    <nav class="dock" aria-label="Навигация">
      <a v-for="k in dock" :key="k" :href="link(k)" :aria-disabled="saving" @click="follow($event,()=>go(k))" :aria-current="page===k?'page':undefined">
        <Icon :name="navIcons[k]" :size="20"/>{{short[k]}}<span v-if="k==='receipts'&&receiptCount" class="receipt-count" :aria-label="receiptCount+' на разбор'">{{receiptCount>99?'99+':receiptCount}}</span>
      </a>
      <button :disabled="saving" @click="menu=true" :aria-current="!dock.includes(page)?'page':undefined"><Icon name="menu" :size="20"/>Ещё</button>
    </nav>
    <Modal v-if="menu" title="Разделы" @close="menu=false">
      <nav class="all-pages"><a v-for="[k,name] in menuPages" :key="k" :href="link(k)" :aria-current="page===k?'page':undefined" @click="follow($event,()=>go(k))">
        <Icon :name="navIcons[k]"/>{{name}}</a></nav>
      <small>Дреньги {{version}} · {{state.book.name}} · {{installation}}</small>
    </Modal>
    <ReceiptReview v-if="review" :key="visitId+review" :id="review" :next="!!following" @close="closeCard(card.item?{item:card.item}:{})" @receipt="openReceipt"
      @open="showCard({...card,op:$event})" @next="following&&showCard({receipt:following},true)"/>
    <OperationDialog v-if="op" :key="visitId+op" :op="op" :stamp="shortLink?.stamp" :preview="shortLink?undefined:operations?.linesFor(op)" @located="position" @close="closeCard(review?{item:card.item,receipt:review}:{})" @saved="saved" @reconcile="reconcile=$event"/>
    <Account v-if="reconcile&&items[reconcile]" :account="reconcile" focus-cut @close="reconcile=''" @receipt="openReceipt"
      @settlements="go('settlements',{account:$event})"/>
    <Modal v-if="directory" title="Мои бюджеты" @close="directory=false">
      <Books :draft="entry?.hasDraft" @close="directory=false"/>
    </Modal>
    <Modal v-if="logout" title="Вы уверены, что хотите выйти?" @close="logout=false">
      <p v-if="account?.telegram && !account.login && !account.passkey && !telegramLogin" class="warn">Войти снова получится, когда владелец установки включит вход через Telegram.</p>
      <p class="warn" v-if="problem">{{problem}}</p>
      <div class="flex wrap"><button class="soft" @click="logout=false">Остаться</button><button class="primary" @click="exit">Закрыть доступ</button></div>
    </Modal>
  </template>
  <main v-else class="gate">
    <section class="panel">
      <div class="between">
        <span class="brand"><img src="./mark.svg" alt="">Дреньги</span>
        <button v-if="setupZones||telegramCallback||oauthTicket!==null" class="iconbtn" :aria-label="dark?'Светлая тема':'Тёмная тема'" @click="theme=dark?'light':'dark'">
          <Icon :name="dark?'sun':'moon'"/>
        </button>
      </div>
      <UpdateNotice v-if="!replaced && !setupZones && !telegramCallback && oauthTicket===null && inviteToken===null && !debtInvite"/>
      <label v-if="debtInvite" class="field">Приглашение к взаиморасчётам
        <input readonly :value="debtInvite" autocomplete="off" spellcheck="false" @focus="($event.target as HTMLInputElement).select()">
        <small>Войди в свой бюджет. Если он на другом сервере, скопируй ссылку и вставь в настройках долгового счёта там.</small>
      </label>
      <template v-if="replaced">
        <h1>Данные бюджета заменены</h1>
        <p role="alert">Чтобы не записать старый черновик в новый бюджет, открой обновлённую версию.</p>
        <button class="primary" @click="reloadBook">Перезагрузить страницу</button>
      </template>
      <TelegramReturn v-else-if="telegramCallback" :callback="telegramCallback"/>
      <OAuthConsent v-else-if="oauthTicket!==null" :ticket="oauthTicket"/>
      <Setup v-else-if="setupZones"/>
      <Access v-else-if="locked||account && inviteToken!==null"/>
      <template v-else-if="account && (unavailable||!books.length)">
        <div class="between">
          <h1>Мои бюджеты</h1>
          <button class="iconbtn" aria-label="Настройки" title="Настройки" @click="openSettings('menu')"><Icon name="settings"/></button>
        </div>
        <p v-if="unavailable && 'deleted' in unavailable" class="mint" role="status">Бюджет «{{unavailable.deleted}}» удалён.</p>
        <p v-else-if="unavailable" class="warn" role="alert">{{unavailable.error}}</p>
        <Books/>
        <OtpOffer @setup="openSettings('otp')"/>
        <button class="link" @click="exit">Выйти из аккаунта</button>
        <p v-if="problem" class="warn" role="alert">{{problem}}</p>
      </template>
      <template v-else-if="networkError"><p class="warn">{{networkError}}</p><button class="primary" @click="bootstrap()">Повторить</button></template>
      <p class="muted" role="status" v-else>Открываю Дреньги…</p>
    </section>
  </main>
  <div class="toast" role="status" v-if="notice && !locked && !settings"><Icon name="check"/>{{notice}}</div>
  <Settings v-if="settings && account && !locked && !replaced" :go="go" :initial="settings" @close="state?closeCard({},true):localSettings=undefined"/>
</template>
