import { computed, reactive, ref, shallowRef, toRefs, watch } from 'vue'
import {localDate,offsetText,utc,type TimeRange} from './dateTime'
import mark from './mark.svg?raw'
import type {DebtLink,DebtView} from './debts'

export const kinds = {expense:'Расходы',income:'Доходы',transfer:'Переводы',exchange:'Обмены'}
export type Kind = keyof typeof kinds
export const singular = {expense:'Расход',income:'Доход',transfer:'Перевод',exchange:'Обмен валют',opening:'Начальный остаток'}
export const pages = {home:'Ввод операций',report:'Отчёты',journal:'Журнал операций',statement:'Выписка',settlements:'Взаиморасчёты',receipts:'Чеки',balances:'Остатки',catalog:'Справочники',history:'История правок'}
export type Page = keyof typeof pages
export const navIcons:Record<Page,string> = {home:'addBox',journal:'list',balances:'wallet',statement:'statement',settlements:'settlements',receipts:'sheet',report:'graph',catalog:'catalog',history:'history'}
export type ObjKind = 'category'|'account'|'folder'|'source'|'tag'|'author'
export type Choice = {id:string;name:string;hint?:string;keywords?:string;icon?:string;hidden?:boolean;disabled?:boolean}
export type Item = Choice & {position:number;kind:ObjKind;description?:string;is_default:boolean;parent:string|null;debt:boolean;excluded:boolean;preferred:string|null;allowed:string[];through:string|null;assigned_to?:string|null}
export type Instrument = Choice & {code:string;kind:'fiat'|'native'|'token'|'metal'|'unit';scale:number;series:string|null;archived:boolean;bank:string|null}
export const methods={market:'Автоматически',bank:'Центральный банк',manual:'Вручную',peg:'Привязка к валюте',none:'Без оценки'}
export type Rule={day:string;method:keyof typeof methods;anchor:string|null;factor:string|null}
export function ruleText(rule:Rule) {
  return rule.method==='peg' && rule.anchor?rule.factor?.replace('.',',')+' '+knownUnit(rule.anchor)?.name:methods[rule.method]
}
export type RatePreview={first:string;last:string;added:number;changed:number;same:number;sample:Record<string,string>;conflicts:Record<string,string>}
export type Asset = Choice & {instrument:string|null;code:string;scale:number;crypto:boolean;main:boolean;auto_rate:boolean}
export type Quote = {n:string;d:string;source:string;asof:string;observed:string|null}
export type Quotes = Record<string,Quote|undefined>
export type AssetChange = Asset & {base?:string;day?:string;price?:string|null;rule?:Rule|null;import?:RatePreview}
export type ExternalLink = {url:string;title:string}
export type Line = {op:string;id:string;relatedCount?:number;externalLinks?:ExternalLink[];when:string;wall:string;moment:string;zone:string;minor:string;
  mentions?:{parts:string[];manual:string[]}|null;tagNames?:Record<string,string>;
  asset:string;kind:Kind|'opening';note:string;account:string;ref:string|null;author:string;tags:string[];matched?:boolean;running?:string;converted?:string|null;peer?:string}
export type Change = {version:number;op:string;timeEdit?:boolean;action:'create'|'edit'|'void'|'merge'|'assign'|'receipt'|typeof catalogWrites[number];actor:string;changed:string;reason:string;prior:Line[]|Item|AssetChange|null;result:Line[]|Item|AssetChange|null}
export type TimeStatus='change'|'same'|'conflict'|'locked'
export type RecordedClock={wall:string;occurredAt:string;localTime:string;recordedZone:string|null;recordedOffset:string|null;calculatedOffset:boolean}
type Crossing='year'|'month'|'day'
export type TimePreview={previewToken:string;total:number;counts:Record<TimeStatus,number>;crossings:Record<Crossing,number>;timezone:string
  items:{id:string;version:string;rule:number|null;crossing:Crossing|null;status:TimeStatus;issue?:string;offsets?:string[]
    lines:{id:string;type:Kind;minor:string;assetId:string;accountId:string;authorId:string|null;categoryId:string|null;sourceId:string|null
      note:string;before:RecordedClock;after:RecordedClock|null}[]}[]}
export type BulkPlan = {matched:number;operations:number;lines:number;openings:number;links:Record<string,number>;rows:[Line,Line][];token:string}
type Merged = {id:string;name:string;kind:ObjKind|'asset';into:string;parent?:string|null;code?:string;scale?:number}
export type History = {changes:Change[];changeCount:number;offset?:number}
export type RelatedOperation = {budgetId:string;transactionId:string;incoming:boolean;links:{web:string};budgetName:string;
  kind:Kind;account:string|null;article:string|null;note:string|null;when:string;minor:string|null;asset:{code:string;name:string;scale:number}}
export type JournalLocation = {day:string;offset:number}
export type Operation = {op:string;version:number;lines:Line[];receipt?:string|null;receiptPending?:boolean;links?:{web:string};related?:RelatedOperation[];externalLinks?:ExternalLink[];journal?:JournalLocation}
export type ReceiptItem = {name:string;unit?:string;quantity?:string;amount:string;ref?:string;template?:string;skip?:boolean;
  exclude?:boolean;ai?:boolean;page?:number;pages?:number[];sourceLines?:number[];origin?:number;overlap?:boolean;checked?:boolean;note?:string;minor?:string}
export type ReceiptData = {zone:string;when:string;currency:string;asset:string;account:string;total:string;seller?:string;
  issuer?:string;qr?:string;estimated?:boolean;fold?:number;discount?:string;debit?:string;items:ReceiptItem[];payments?:{method:string;amount:string}[];fiscalItems?:number;
  draft?:boolean;ai?:boolean;calculated?:boolean;overlap?:boolean;conflict?:boolean;unpaid?:boolean;duplicate?:string}
type Receipt = {id:string;created:string;buyer:string;op:string|null;revision:number;completed:boolean;issue:string;pending:boolean}
export type ReceiptRow = Receipt & {seller:string|null;when:string;currency:string;total:string;account:string;items:number;ai:boolean;posted:boolean|null}
export type ReceiptReview = {receipt:Receipt&{op_version:number|null;source:string;fiscal:string|null;evidence:boolean;data:ReceiptData;
  files:{id:string;page:number;mime:string;bytes:number;stored:boolean}[]};count:number;
  original:Line&{version:number;debit:string;currency:string}|null;
  matches:{op:string;moment:string;account:string;note:string;lines:number;receipt:string|null;version:number}[]}
export type MoneyRow = {asset:string;minor:string}
export type Balance = MoneyRow & {account:string;converted?:string|null;missing?:string|null;missingTarget?:boolean}
export type BalanceData = {balances:Balance[];snapshot:string;emptyJournal:boolean}
export type Totals = {asset:string;incoming:string;outgoing:string}
export type TimeCounts=Record<'recordedZone'|'recordedOffset',{value:string;count:number}[]>
export type Journal = {ops:Line[][];total:number;totals:(Totals & MoneyRow & {kind:Kind;converted?:string|null})[];earlier?:string;later?:string;recent?:Line[][];snapshot?:string;timeCounts?:TimeCounts}
export type Statement = {otherLines?:Record<string,Line[]|null>;valuation?:{asset:string;mode:string;snapshot:string;initial:string|null;incoming:string|null;outgoing:string|null;closing:string|null;difference:string|null};rows:Line[];totals:(Totals & {initial:string;closing:string})[];total:number}
export type Group = Pick<Balance,'minor'|'account'> & {kind:Kind;period:string;ref:string|null;n:number}
export type ReportData = {groups:Group[];tree?:{kind:Kind;ref:string;parent:string|null;minor:string;direct:string|null}[];missing:{asset:string;n:number;first:string;last:string}[];trade:boolean;target:string;snapshot:string
  excluded?:Partial<Record<'expense'|'income',string|null>>}
export type Preset='today'|'yesterday'|'30d'|'month'|'last-month'|'year'|'all'|'after'
export const searchLimit=4096
export type Filters = {from:string;to:string;preset?:Preset;since?:string;after?:string;account?:string;ref?:string;asset?:string;tag?:string;author?:string;kind?:string;type?:Kind;text?:string;min?:string;max?:string;asc?:boolean;exactRef?:boolean;tab?:'asset'|'account'|'category'|'source'|'tag';target?:string;mode?:'current'|'historical';exceptions?:'exclude'|'only'
  interval?:TimeRange;timeBasis?:TimeRange['basis'];fromAt?:string;beforeAt?:string;recordedZone?:string;recordedOffset?:string}
type TelegramProfile = {name:string;username:string;id:number|null}
export function telegramLabel({name,username,id}:TelegramProfile){
  return [name,username&&'@'+username,id&&'ID '+id].filter(Boolean).join(' · ')
}
export type User = {id:string;sessionId:string;masked:boolean;login:string|null;launcher:boolean;otp:boolean;recoveryLeft:number;installationOwner:boolean;passwordReset:boolean;passkey:boolean;telegram:boolean;telegramProfile?:TelegramProfile;
  canCreateBook:boolean;canInviteUser:boolean;bookQuota?:{label:string;used:number;limit:number;owned:string[];counted?:string[];help?:string}}
export type ResourceUsage = {label:string;used:number;limit:number;unit?:'bytes'}
export const resourceLimit=shallowRef<{resource:string;message:string}>()
export type InstallationRule = {mode:'owner'|'selected'|'all';exceptions:string[]}
export type InstallationRights = {version:string;users:{id:string;login:string|null;telegramProfile?:TelegramProfile}[];createBooks:InstallationRule;inviteUsers:InstallationRule;remainingMs:number}
export type InstallationUser = Pick<User,'id'|'login'|'telegram'|'telegramProfile'|'otp'|'passwordReset'|'passkey'> & {
  created:number|null;sessions:number;canUnlink:boolean;version?:string}
export type InstallationInviteRights = {canCreateBook:boolean;canInviteUser:boolean}
export type InstallationInvite = InstallationInviteRights & {name:string|null}
export type InstallationInvites = {invitations:(InstallationInvite&{id:string;expires:number})[];defaultRights?:InstallationInviteRights;remainingMs:number}
export type InstallationStats = {users:number;protectedUsers:number;services:number;sessions:number;keys:number;invites:number;
  registration:Registration;trackedSince:number;newUsersDay:number;newUsersWeek:number;newBooksDay:number;newBooksWeek:number;
  activeBooksDay:number;activeBooksWeek:number;startedBooksDay:number;startedBooksWeek:number;importsDay:number;importsWeek:number;
  books:number;accounts:number;operations:number;bytes:number;journal:number;history:number;archives:number;rates:number;receipts:number;exports:number}
export type TelegramBot = {id:string;username:string;name:string}
export type PasskeyMode='off'|'login'|'signup'
export type Passkey={id:string;name:string;created:number;used:number|null}
export const passkeyMode=ref<PasskeyMode>('off')
type Registration = 'invite'|'telegram'|'open'
export type TelegramConfig = {version:string;bot:TelegramBot|null;login:boolean;chat:boolean;chatting:boolean;enabled:boolean;registration:Registration;passkeys:PasskeyMode;telegramOnly:number}
export type TelegramAccess = {version:string;username:string;linked:boolean;enabled:boolean;zone:string|null;
  provider:string|null;base:string|null;ai:boolean;available:boolean|null;contact:'blocked'|'started'|null}
type AiUsage = {telegram:boolean;receipts:boolean;receiptItems:boolean}
export type AiConfig = AiUsage&{version:string|null;own:boolean;base:string;model:string;voice:string;shared:(AiUsage&{base:string})|null}
export const telegramLogin=ref(false)
export const telegramChat=ref(false)
export const telegramRequired=ref(false)
export const installationInvitePassword=ref(false)
export const registration=ref<Registration>('invite')
export const offerFirstBook=ref(false)
export const firstBookFields=()=>({name:'Личный бюджет',profile:'',main:'eur'})
type Overview = {registration?:Registration;passkeys?:PasskeyMode;telegramLogin?:boolean;telegramChat?:boolean;telegramRequired?:boolean;installationInvitePassword?:boolean;firstBook?:boolean;user:User|null;books:{book:string;name:string;profile:string;admin:boolean;headerColor:string;ids:string[]}[];setup?:boolean;zones?:string[]}
export type Person = {id:string;name:string;icon:string|null;active:boolean;admin:boolean;linked:boolean;service:boolean;timezone?:string|null;assigned_to:string|null;canResetOtp?:boolean}
export type ApiKey = {id:string;member:string;name:string;created:number;lastUsed:number|null;trackedSince:number|null
  redirect?:string;expires?:number|null;canExtend?:boolean
  scope:'identity'|'catalog'|'balances'|'ledger'
  writes:('create'|'update'|'void')[];catalogWrites:('create'|'update'|'delete')[]}
export type KeyDirectory = {root:string;endpoint:string;mcp:string;keys:ApiKey[]}
export type OAuthRequest = {client:string;redirect:string;deny:string;offline:boolean;refresh:boolean;budget:string;profile:string
  context:{member:string;access:string;generation:string}}
export type Invitation = {id:string;target:string|null;name:string|null;expires:number;canRegister:boolean}
export type InviteInfo = {book:string;name:string;profile:string|null;assigned:boolean;returning_member:boolean;canRegister:boolean}
export type Catalog = {revision:number;receiptCount:number;resources?:unknown;
  viewer:{member:string;name:string;icon:string|null;timezone:string|null;admin:boolean;welcome:'first'|'quick'|null;preferences:Partial<Preferences & typeof deviceDefaults>;access_id:string;
    bookId:string;idLocked:boolean};
  book:{book:string;name:string;generation:string;viewStamp:string;can_undo:boolean;first_operation_at:string|null;default_timezone:string|null;fee_category:string|null;exception_tags:string[];imported_through:string|null;movements:number;controls:number};
  merged:Merged[];zones:string[];instruments:Instrument[];assets:Asset[];objects:Item[];icons:Record<string,string>;iconTokens:Record<string,string>}

export const state = shallowRef<Catalog>()
export const exceptionTags=computed(()=>state.value?.book.exception_tags||[])
export const account = shallowRef<User>()
export const accountLabel=computed(()=>account.value?.login||(account.value?.telegram?account.value.telegramProfile?.name||'Telegram':account.value?.passkey?'Ключ доступа · '+account.value.id.slice(0,8):'Локальный владелец'))
export const books = shallowRef<Overview['books']>([])
export const local = location.protocol==='http:' && location.hostname==='127.0.0.1'
export const passwordRules='minlength: 15; maxlength: 256;'
export const setupZones = shallowRef<string[]>()
export const currencyList=[{id:'eur',name:'€',keywords:'EUR'},{id:'usd',name:'$',keywords:'USD'},{id:'rub',name:'₽',keywords:'RUB'},
  {id:'btc',name:'₿',keywords:'BTC'},{id:'usdt',name:'USDT'}]
export const telegramCallback=location.pathname==='/auth/telegram'?new URLSearchParams(location.search):null
if(telegramCallback)history.replaceState(null,'','/')
export const oauthTicket=new URLSearchParams(location.hash.slice(1)).get('oauth')
if(oauthTicket!==null)history.replaceState(null,'','/')
export const inviteToken = new URLSearchParams(location.hash.slice(1)).get('invite')
if(inviteToken!==null) history.replaceState(null,'',location.pathname+location.search)
export const unavailable=ref<{error:string}|{deleted:string}>()
type Theme='auto'|'dark'|'light'
const scheme=matchMedia('(prefers-color-scheme: dark)')
const systemDark=ref(scheme.matches)
scheme.onchange=e=>{systemDark.value=e.matches}
const themeMode=ref<Theme>('auto')
export const dark=computed(()=>themeMode.value==='auto'?systemDark.value:themeMode.value==='dark')
const themeKey=(id:string)=>'drengi:theme:'+id
export const theme=computed({
  get:()=>themeMode.value,
  set(value:Theme){
    themeMode.value=value
    const id=account.value?.id
    if(!id)return
    try{
      if(value==='auto')localStorage.removeItem(themeKey(id))
      else localStorage.setItem(themeKey(id),value)
    }catch{ /* The choice still applies to open tabs. */ }
    sync.postMessage({identity:id,theme:value})
  }
})
const defaults={headerColor:'',defaultAccount:'',receiptAuto:true,hideWelcome:false,debts:true,archive:false,zeros:false,includeExcluded:false,
  favoriteAccounts:[] as string[],favoriteCategories:[] as string[],favoriteSources:[] as string[],favoriteTags:[] as string[],favoriteAssets:[] as string[],
  dailyFollowForm:false,reportByAccount:false,balanceConvert:false,balanceUnit:'',reportUnit:'',statementUnit:'',reportCurrent:false,statementCurrent:false}
const deviceDefaults={month:true,monthFolded:false,showAccountShortcuts:true,fineTime:false,
  balanceFilters:false,dailyFilter:false,journalFilters:false,reportFilters:false,journalTotals:false,journalBalances:false,totalOpen:true,
  folded:[] as string[],pickerFolded:[] as string[],catalogFolded:[] as string[]}
type Preferences=typeof defaults
const memberPrefs=reactive(structuredClone(defaults))
const layout=reactive(structuredClone(deviceDefaults))
export const prefs=reactive({...toRefs(memberPrefs),...toRefs(layout)})

// access_id belongs to one membership. A replaced budget gets a new view stamp.
let layoutKey=''
let layoutSnapshot=''
function loadLayout(key:string,previous:Partial<typeof deviceDefaults>={}){
  layoutKey=key
  let source=previous
  layoutSnapshot=JSON.stringify(deviceDefaults)
  try {
    const stored=key&&localStorage.getItem(key)
    if(stored){
      source=JSON.parse(stored)
      layoutSnapshot=stored
    }
  }catch{ /* Storage may be disabled or damaged. */ }
  const next=structuredClone(deviceDefaults)
  for(const k of Object.keys(next) as (keyof typeof next)[]){
    const value=source?.[k]
    if(typeof value==='boolean' && typeof next[k]==='boolean')Object.assign(next,{[k]:value})
    else if(Array.isArray(next[k]) && Array.isArray(value) && value.length<=4000 && value.every(id=>typeof id==='string'&&id.length<=128))
      Object.assign(next,{[k]:k==='folded'?value.filter(id=>id!=='excluded'):value})
  }
  Object.assign(layout,next)
}
watch(()=>JSON.stringify(layout),json=>{
  if(!layoutKey || json===layoutSnapshot)return
  layoutSnapshot=json
  try{localStorage.setItem(layoutKey,json)}catch{ /* Keep this tab's choices. */ }
})
window.addEventListener('storage',e=>{
  if(layoutKey && e.key===layoutKey)loadLayout(layoutKey)
})
// Header backgrounds and matching icon colours, dark and light respectively.
export const bookColors=[
  ['rose','Малиновый','#67203f','#ffd5e4','#ff83b1','#bf1655'],
  ['coral','Коралловый','#6a2a27','#ffd8d2','#ff887a','#c3322b'],
  ['orange','Оранжевый','#673615','#ffdeb9','#ffa35c','#ae4807'],
  ['amber','Янтарный','#58420c','#ffebac','#ffcf4e','#926208'],
  ['lime','Лаймовый','#364b14','#e2f5af','#b7df57','#587705'],
  ['green','Зелёный','#164d33','#c6f3d5','#65df8f','#0a7b3b'],
  ['teal','Бирюзовый','#104b4b','#b6f1e9','#4ddac5','#007768'],
  ['cyan','Голубой','#124660','#c4edff','#60d5ff','#006d96'],
  ['blue','Синий','#1d3976','#cfdeff','#75adff','#205ac3'],
  ['indigo','Индиго','#372c75','#dcd8ff','#a69aff','#5040c6'],
  ['violet','Фиолетовый','#502771','#ecd4ff','#c693ff','#8036b8'],
  ['pink','Розовый','#622356','#fbd1f4','#ff8ce2','#ae238f'],
].map(([id,name,night,day,bright,deep])=>({id,name,night,day,bright,deep}))
export function bookTint(id:string){
  const c=bookColors.find(c=>c.id===id)
  return c && {'--book-bar':dark.value?c.night:c.day,'--book-accent':dark.value?c.bright:c.deep}
}
export const headerTint=computed(()=>bookTint(prefs.headerColor))
const favicon=document.querySelector<HTMLLinkElement>('link[rel=icon]')!
const originalMark=favicon.href
export const headerMark=computed(()=>{
  const accent=headerTint.value?.['--book-accent']
  if(!accent)return originalMark
  const svg=mark.replace('#7fe5b0',accent).replace('#103227',dark.value?'#10141a':'#ffffff')
  return 'data:image/svg+xml,'+encodeURIComponent(svg)
})
watch([dark,headerTint],([v,tint])=>{
  const root=document.documentElement
  root.dataset.theme=v?'dark':'light'
  document.querySelector<HTMLMetaElement>('meta[name=color-scheme]')!.content=root.dataset.theme
  document.querySelector<HTMLMetaElement>('meta[name=theme-color]')!.content=tint?.['--book-bar']??getComputedStyle(root).getPropertyValue('--bar').trim()
  favicon.href=headerMark.value
},{immediate:true})
const pending:Partial<Preferences>={}
let savingPrefs:Promise<void>|undefined
let snapshot=JSON.stringify(memberPrefs)
function setPrefs(values:Catalog['viewer']['preferences']){
  const next=structuredClone(defaults)
  for(const k of Object.keys(next) as (keyof Preferences)[])if(k in values)Object.assign(next,{[k]:values[k]})
  // Older versions counted these accounts when the special group was expanded.
  if(values.includeExcluded===undefined && Array.isArray(values.folded))next.includeExcluded=!values.folded.includes('excluded')
  Object.assign(memberPrefs,next)
  snapshot=JSON.stringify(memberPrefs)
}
// Send only changed fields. Another tab or device can edit other settings concurrently.
watch(()=>JSON.stringify(memberPrefs),json=>{
  if(!state.value || json===snapshot)return
  const old=JSON.parse(snapshot), next=JSON.parse(json)
  snapshot=json
  for(const k of Object.keys(next))if(JSON.stringify(old[k])!==JSON.stringify(next[k]))Object.assign(pending,{[k]:next[k]})
  void savePreferences()
})
export function savePreferences(){
  if(savingPrefs)return savingPrefs
  if(!Object.keys(pending).length || !state.value)return
  const context=state.value.viewer.access_id
  savingPrefs=(async()=>{
    while(Object.keys(pending).length && context===state.value?.viewer.access_id){
      const values={...pending}
      try {
        await api('preferences',{values})
        for(const k of Object.keys(values) as (keyof Preferences)[])if(pending[k]===values[k])delete pending[k]
      } catch(e){
        if(state.value)networkError.value='Личные настройки не сохранены. '+(e as Error).message
        break
      }
    }
  })().finally(()=>savingPrefs=undefined)
  return savingPrefs
}
// Another tab can load a stale session while the hide request is in flight.
// This marker can only hide amounts. It contains the public ID, never the login cookie.
const maskKey='drengi:masked'
function protectAmounts(){
  const user=account.value
  if(!user||user.masked)return
  try{
    if(localStorage.getItem(maskKey)===user.sessionId)account.value={...user,masked:true}
  }catch{ /* Storage can be disabled. */ }
}
document.addEventListener('visibilitychange',()=>{if(!document.hidden)protectAmounts()})
let maskWrite=Promise.resolve()
export const hidden=computed({
  get:()=>account.value?.masked??true,
  set(masked:boolean){
    const user=account.value
    if(!user||user.masked===masked)return
    const {id:identity,sessionId}=user
    account.value={...user,masked}
    try{
      if(masked)localStorage.setItem(maskKey,sessionId)
      else localStorage.removeItem(maskKey)
    }catch{ /* The session and live tabs still work without local storage. */ }
    sync.postMessage({identity,sessionId,masked})
    maskWrite=maskWrite.then(async()=>{
      if(account.value?.sessionId!==sessionId)return
      try{
        await api('maskAmounts',{sessionId,masked})
      }catch(e){
        if(account.value?.sessionId!==sessionId)return
        networkError.value='Не удалось сохранить видимость сумм. '+(e as Error).message
      }
    })
  }
})
export function toggleFold(keys:string[],id:string){
  const i=keys.indexOf(id)
  if(i===-1)keys.push(id)
  else keys.splice(i,1)
}
export const locked = ref(false)
export const replaced = ref(false)
export const networkError = ref('')
export const changes = ref(0)
export const receiptCount=ref(0)
type ExportJob={id:string;progress:number;pending:boolean;bytes:number;requested:number;expires:number;issue:string}
export const exportJob=shallowRef<ExportJob|null>(null)
watch(exportJob,(job,previous,cancel)=>{
  if(!job)return
  if(!job.pending){
    if(previous?.pending&&previous.id===job.id)toast(job.issue||'Архив готов. Скачай его в «Импорте и экспорте».')
    const timer=setTimeout(()=>exportJob.value=null,Math.max(0,job.expires*1000-Date.now()))
    cancel(()=>clearTimeout(timer))
    return
  }
  const timer=setInterval(async()=>{
    if(document.hidden||locked.value||replaced.value)return
    try{
      const {transfer}=await api('exportStatus')
      if(exportJob.value===job)exportJob.value=transfer
    }catch{ /* Try again after a temporary network outage. */ }
  },3000)
  cancel(()=>clearInterval(timer))
})
export const serverBuild = ref('')
let requestNumber=0, buildRequest=0
export const notice = ref('')
export function operationLink(hash=location.hash){
  const match=/^#t\/([\w-]{1,128})\/([\w-]{12})\/([\w-]{1,160})$/.exec(hash)
  return match&&{book:match[1],stamp:match[2],op:match[3]}
}
export const viewLink=(hash=location.hash)=>Object.hasOwn(pages,hash.slice(1).split('?')[0])||/^#settings(\/[a-zA-Z]+)?$/.test(hash)
const requested=operationLink()?.book??new URLSearchParams(location.search).get('book')
let book=requested||'personal'
export const findBook=(address:string,list=books.value)=>list.find(b=>b.ids.includes(address.toLowerCase()))
export const bookUrl=(id:string)=>'/?'+new URLSearchParams({book:findBook(id)?.ids[0]??id.toLowerCase()})
export function reloadBook(){
  history.replaceState(null,'',bookUrl(book))
  location.reload()
}
export function openNewAccount(book?:string){
  // Only the transition from successful registration carries the offer. No account data in the URL.
  history.replaceState({offerOtp:true,theme:themeMode.value},'',book?bookUrl(book):'/')
  location.reload()
}
function startBook(){
  if(requested)return findBook(requested)?.book??requested
  try {
    const last=localStorage.getItem('drengi:lastBook:'+account.value!.id)
    if(last && books.value.some(b=>b.book===last))return last
  } catch { /* Storage can be disabled. */ }
  return books.value[0].book
}
export const items = computed<Record<string,Item>>(()=>Object.fromEntries((state.value?.objects||[]).map(o=>[o.id,o])))
// Inherit visibility without changing a child's own archive flag.
export const archivedBy=computed(()=>{
  const rows=state.value?.objects||[]
  const children=Map.groupBy(rows,o=>o.parent)
  const hidden=new Map(rows.filter(o=>o.hidden).map(o=>[o.id,o]))
  for(const [id,root] of hidden)for(const child of children.get(id)||[])
    if(!hidden.has(child.id))hidden.set(child.id,root)
  return hidden
})
export const units = computed<Record<string,Asset>>(()=>Object.fromEntries((state.value?.assets||[]).map(c=>[c.id,c])))
export function assetKind(a:Asset){
  const kind=state.value?.instruments.find(i=>i.id===a.instrument)?.kind
  return kind?{fiat:'Фиат',metal:'Металл',native:'Нативная монета',token:'Токен',unit:'Расчётная единица'}[kind]:
    a.crypto?'Своя криптовалюта':'Своя валюта'
}
export const mainAsset = computed(()=>state.value?.assets.find(a=>a.main)?.id||'')
const currencyNames=new Intl.DisplayNames('ru',{type:'currency',fallback:'none'})
function unitTitle(c:Asset) {
  if(!c.instrument)return ''
  if(c.code==='BTC')return 'Биткоин'
  return !c.crypto && /^[A-Z]{3}$/.test(c.code)?currencyNames.of(c.code)||'':''
}
export const instruments=computed(()=>(state.value?.instruments||[]).map(i=>{
  const title=i.kind==='fiat'||i.kind==='metal'?currencyNames.of(i.code):i.name
  const name=i.kind==='token'?i.name:i.code
  const hint=[title!==name?title:'',i.archived?'Историческая':'',i.series?'':'Ручная оценка'].filter(Boolean).join(' · ')
  return {...i,name,hint}
}))
export const unitOptions = computed(()=>{
  const assets=state.value?.assets||[]
  const byName=Map.groupBy(assets,c=>c.name)
  return assets.map(c=>({...c,
    hint:c.code!==c.name && byName.get(c.name)!.length>1?c.code:'',
    keywords:[c.code!==c.name?c.code:'',unitTitle(c)].filter(Boolean).join(' · ')}))
})
export function displayAsset(id:string){
  if(id&&!units.value[id])for(const o of state.value?.merged||[])if(o.kind==='asset'&&o.id===id)id=o.into
  return units.value[id]?id:mainAsset.value
}
export const quoteSource:Record<string,string>={base:'Евро',peg:'Привязка',fixed:'Фиксированный курс ЕЦБ',
  CBR:'Банк России',NBU:'Национальный банк Украины',ECB:'Европейский центральный банк',
  fiat:'Frankfurter',crypto:'Coin Metrics · USD',stellar:'Stellar · MTL/EURMTL',gold:'Золото · 1 г',trade:'Обмен в книге',manual:'Вручную'}
// Retired names and scales belong in historical snapshots only, never in pickers.
const retired=computed(()=>new Map(state.value?.merged.map(o=>[(o.kind==='asset'?'a':'o')+o.id,o])))
export const knownUnit=(id:string)=>units.value[id]||retired.value.get('a'+id)
const knownItem=(id:string)=>items.value[id]||retired.value.get('o'+id)
export const label = (id?:string|null) => id ? knownItem(id)?.name || 'Из архива' : ''
export const icon = (id?:string) => id && state.value?.icons[id] ? 'data:image/png;base64,' + state.value.icons[id] : ''
export const kindOf = (rows:Line[]) => rows.find(r=>r.kind==='transfer'||r.kind==='exchange')?.kind || rows[0].kind
export function sharedValue<T,V>(rows:T[],field:(row:T)=>V){
  if(!rows.length)return
  const first=field(rows[0])
  return rows.every(r=>field(r)===first)?first:undefined
}
export function pairedLines(rows:Line[]){
  const from=rows.find(r=>(r.kind==='transfer'||r.kind==='exchange')&&BigInt(r.minor)<0n)
  if(!from)return
  const to=rows.find(r=>r.kind===from.kind&&BigInt(r.minor)>0n)
  if(to)return {from,to,fee:rows.find(r=>r.kind==='expense')}
}
export const same = (r:Line) => r.matched!==false
export const manualTags=(r:Line)=>r.mentions?.manual??r.tags
export const tagKey=(s:string)=>s.toLowerCase().trim().replace(/\s+/gu,' ')
export const tagOptions=computed(()=>list('tag'))
export const tagsByName=computed(()=>new Map(tagOptions.value.map(o=>[tagKey(o.name),o])))
export const tagPattern=/\[([^\[\]\r\n]+)\]/gu
export function updatesCatalog(data:object){
  return 'previousFee' in data||('lines' in data&&Array.isArray(data.lines)&&data.lines.some((row:{note:string})=>
    [...row.note.matchAll(tagPattern)].some(([,name])=>!tagsByName.value.has(tagKey(name)))))
}
export const clean = (s:string) => s.toLocaleLowerCase('ru').replaceAll('ё','е').trim()

const en="`qwertyuiop[]asdfghjkl;'zxcvbnm,."
const ru='ёйцукенгшщзхъфывапролджэячсмитьбю'
const keys=new Map(Array.from(en+ru+'~{}:"<>',(c,i)=>[c,(ru+en+'ёхъжэбю')[i]]))
export function listSearch(input:string,normalize=clean){
  const typed=normalize(input)
  if(!typed)return
  // Меняем раскладку до нормализации: ё и е находятся на разных клавишах.
  const other=normalize(Array.from(input.toLowerCase(),c=>keys.get(c)??c).join(''))
  const match=(key:string)=>key.includes(typed)?typed:other!==typed&&key.includes(other)?other:''
  function ranked(options:Choice[],terms?:(o:Choice)=>string|undefined){
    const hits=[]
    for(const o of options){
      const name=normalize(o.name), extra=normalize(terms?.(o)||'')
      const q=match(name+' '+extra)
      if(!q)continue
      const names=name.split(' · ')
      const score=names.includes(q)?3:extra.split(' · ').includes(q)?2:names.some(t=>t.startsWith(q))?1:0
      hits.push({o,score:score+(q===typed?4:0)})
    }
    return hits.sort((a,b)=>b.score-a.score).map(r=>r.o)
  }
  return {matches:(s:string)=>!!match(normalize(s)),ranked}
}

export function path(id?:string|null): string {
  const chain = []
  for (let o = id && knownItem(id); o && chain.length<32; o=o.parent && knownItem(o.parent)) chain.unshift(o.name)
  return chain.join(' / ')
}

export type Go = (page:Page,preset?:Partial<Filters>)=>void
export function list(kind:ObjKind, folders=false):Choice[] {
  return (state.value?.objects||[]).filter(o=>o.kind===kind || (kind==='account'&&folders&&o.kind==='folder'))
    .map(o=>({...o,hidden:archivedBy.value.has(o.id),hint:[o.excluded?'Скрытые суммы':o.debt?'Долги':'',path(o.parent)].filter(Boolean).join(' / ')}))
}
export const excludedFolder={id:':excluded',name:'Скрытые суммы'}
export function canNest(id:string, item?:Item) {
  if(id===item?.parent)return true
  const seen=new Set([item?.id])
  for(let folder:Item|undefined=items.value[id];folder;folder=folder.parent?items.value[folder.parent]:undefined){
    if(folder.is_default || seen.has(folder.id) || (folder.hidden&&!item?.hidden))return false
    seen.add(folder.id)
  }
  return true
}
export const parentKind=(item:Item)=>item.kind==='account'?'folder':item.kind
export function parentsFor(kind:ObjKind,debt=false,item?:Item,archive=false) {
  const account=kind==='account'
  const excluded=!account&&!!item?.excluded
  const rows=list(account?'folder':kind).filter(row=>{
    const o=items.value[row.id]
    return o.id===item?.parent || (o.debt===debt && o.excluded===excluded && (archive||!o.hidden) && canNest(o.id,item))
  })
  if(account&&!debt)rows.push(excludedFolder)
  return rows
}
export function placement(value:string) {
  const excluded=value===excludedFolder.id || !!items.value[value]?.excluded
  return {parent:value && value!==excludedFolder.id?value:null,excluded}
}
export const accounts = computed(()=>list('account'))
export const groupAccounts = computed(()=>list('account',true))
export const favoriteFields={account:'favoriteAccounts',category:'favoriteCategories',source:'favoriteSources',tag:'favoriteTags',asset:'favoriteAssets'} as const
export type FavoriteKind=keyof typeof favoriteFields
// После удаления, слияния или смены основной валюты в настройках могут остаться старые ID.
export function canFavorite(kind:FavoriteKind,id:string){
  if(kind==='asset')return !!units.value[id]&&!units.value[id].main
  const o=items.value[id]
  return !!o&&!o.is_default&&(o.kind===kind||kind==='account'&&o.kind==='folder')
}
export function favoriteIds(kind:FavoriteKind){
  return prefs[favoriteFields[kind]].filter(id=>canFavorite(kind,id))
}
export const favoriteAccounts=computed(()=>favoriteIds('account'))
export function favoriteName(kind:FavoriteKind,id:string){
  if(kind!=='asset')return path(id)
  const a=units.value[id]
  return a.name===a.code?a.name:a.name+' · '+a.code
}
export function toggleFavorite(kind:FavoriteKind,id:string){
  const ids=favoriteIds(kind)
  prefs[favoriteFields[kind]]=ids.includes(id)?ids.filter(key=>key!==id):[...ids,id]
}
export function permits(rules:string[], asset:string) {
  return !rules.length || rules.includes(asset) || rules.includes(units.value[asset]?.crypto?'crypto':'fiat')
}
export function allowed(id:string, asset:string) {
  return permits(items.value[id]?.allowed||[],asset)
}
export function preferred(id:string) {
  const a=items.value[id]
  if(a?.preferred && allowed(id,a.preferred))return a.preferred
  if(!a?.allowed.length)return ''
  const choices=unitOptions.value.filter(c=>allowed(id,c.id))
  if(choices.length===1)return choices[0].id
  return allowed(id,mainAsset.value)?'':(choices.find(c=>!c.hidden)||choices[0])?.id||''
}
const systemZone=()=>Intl.DateTimeFormat().resolvedOptions().timeZone
const device=ref(systemZone())
export function refreshDeviceZone(){device.value=systemZone()}
const favoriteZones = [
  ['UTC','UTC'],['Europe/Belgrade','Белград'],['Europe/Berlin','Берлин'],['Asia/Jerusalem','Иерусалим'],
  ['Europe/London','Лондон'],['Europe/Moscow','Москва'],['America/New_York','Нью-Йорк'],
  ['Europe/Paris','Париж'],['Europe/Podgorica','Подгорица'],['Europe/Sofia','София'],
  ['Europe/Istanbul','Стамбул'],['Asia/Tbilisi','Тбилиси'],['Asia/Tokyo','Токио'],['Europe/Helsinki','Хельсинки']
].map(([id,name])=>({id,name,hint:id}))
const supportedZones=new Set(Intl.supportedValuesOf('timeZone'))
function supported(id:string){
  if(supportedZones.has(id))return true
  // PHP and Intl can use different canonical names for the same zone.
  try{new Intl.DateTimeFormat('ru',{timeZone:id});supportedZones.add(id);return true}catch{return false}
}
export const deviceZone=computed(()=>{
  const id=device.value, zones=state.value?.zones
  if(!zones||zones.includes(id))return id
  // Some browsers still report aliases such as Asia/Calcutta.
  return zones.find(z=>supported(z)&&new Intl.DateTimeFormat('en',{timeZone:z}).resolvedOptions().timeZone===id)
})
export const myZone=computed(()=>state.value?.viewer.timezone??state.value?.book.default_timezone??'device')
export const zone=computed(()=>myZone.value==='device'?deviceZone.value||'UTC':myZone.value)
// A shared selection can have different calendar boundaries. Never change the entry clock.
export const selectionZone=ref('')
export const viewZone=computed(()=>selectionZone.value||zone.value)
export const timezones=computed(()=>[
  ...favoriteZones,...(state.value?.zones||setupZones.value||[...supportedZones]).filter(id=>!favoriteZones.some(x=>x.id===id)&&supported(id))
    .map(id=>({id,name:id.replaceAll('_',' '),hint:id.includes('_')?id:undefined}))
])
export const zoneName=(id:string)=>timezones.value.find(z=>z.id===id)?.name||id
export const defaultZoneLabel=(fallback:string)=>'По умолчанию ('+zoneName(state.value?.book.default_timezone??fallback)+')'
export const zoneOptions=computed(()=>[
  {id:'device',name:'По устройству ('+zoneName(device.value)+')',disabled:!deviceZone.value},
  ...timezones.value
])
export const now=()=>localDate(new Date(),zone.value)
export const instant=(row:Line)=>new Date(row.moment.replace(' ','T').replace(/([+-]\d\d)$/,'$1:00'))
export const historyTime=(row:Line)=>localDate(instant(row),zone.value)
export const operationTime=(when:string)=>formatDay(when,true)+' · '+when.slice(11,prefs.fineTime?19:16)
export function recordedOffset(row:Line){
  const delta=(utc(row.wall)-instant(row).valueOf())/1000
  return Math.abs(delta)<=50400?offsetText(delta):null
}
export function recordedTime(row:Line){
  const offset=recordedOffset(row)
  const source=row.zone==='archive'?'Время из архива · расчётное смещение':/^[+-]/.test(row.zone)?'':zoneName(row.zone)
  return [iso(row.wall)+' '+row.wall.slice(11,19),source,offset?'UTC'+offset:'Смещение неизвестно'].filter(Boolean).join(' · ')
}
export function originalTime(row:Line){
  if(prefs.fineTime){
    const utc=instant(row).toISOString()
    return recordedTime(row)+' · '+iso(utc)+' '+utc.slice(11,19)+' UTC'
  }
  if(row.wall.slice(0,16)===row.when.slice(0,16))return ''
  return operationTime(row.wall)+' · '+(row.zone==='archive'?'Архив':zoneName(row.zone))
}
export const today = ref(now().slice(0,10))
export const viewToday=ref(today.value)
export const afterCut=(through:string)=>localDate(new Date(Date.parse(through)+1000),viewZone.value)
export function cutLabel(through:string,tz=zone.value){
  if(through.length===10)return iso(through) // Historical settings records.
  const local=localDate(new Date(through),tz)
  return iso(local)+' '+local.slice(11)
}
export const day = ref(today.value)
export const entryKind = ref<Kind>('expense')
export const asof = ref(today.value)
export const addDays = (d:string,n:number) => new Date(Date.parse(d+'T00:00:00Z') + n*86400000).toISOString().slice(0,10)
export const iso = (s:string) => s.slice(0,10).split('-').reverse().join('.')
export function cutSummary(through:string,tz=zone.value){
  const local=localDate(new Date(through),tz)
  return formatDay(local,true,true)+' в '+local.slice(11,16)
}
export function formatDay(s:string, full=false, alwaysYear=false) {
  if (!s) return ''
  const opts:Intl.DateTimeFormatOptions = {day:'numeric',month:full?'long':'short',timeZone:'UTC'}
  if (alwaysYear||s.slice(0,4)!==today.value.slice(0,4)) opts.year='numeric'
  return new Date(s.slice(0,10)+'T12:00:00Z').toLocaleDateString('ru',opts).replace(/\sг\.$|[.]$/,'')
}
export const monthStart=(d:string)=>d.slice(0,7)+'-01'
export const period=()=>({from:monthStart(viewToday.value),to:viewToday.value})
export const closePeriod=(d:string)=>d.length===10?d:d.length===4?d+'-12-31':
  new Date(Date.UTC(Number(d.slice(0,4)), Number(d.slice(-2)),0)).toISOString().slice(0,10)

export type Reply = {revision:number}
export type ImportField = 'asset'|'account'|'source'|'category'|'tag'
export type ImportChoice = {target:string;name:string;code?:string;scale?:number;crypto?:boolean}
export type ImportItem = {id:string;kind:ImportField;name:string;path:string;uses:number;is_default?:boolean;code?:string;scale?:number;
  target:string;into:string;draft:Omit<ImportChoice,'target'>;error:string|null;default:string}
export type TagMode='link'|'wide'|'plain'
export type ImportTags={mentioned:string[];newTags:string[]}
export type ImportLine = Pick<Line,'account'|'asset'|'ref'|'minor'|'when'|'wall'|'tags'|'note'>&{kind:Kind;scale:number;mentions?:{parts:string[]}|null}
export type ImportRow = {number:string;lines:ImportLine[];error:string|null;ignored:boolean;duplicate:string|null;sample:string}
type ImportZone = {zone:string;offsets:number[]}
export type ImportPreview = ImportTags & {applied:false;confirm:string;format:string;warnings:string[];openings:number;author:string;
  zoneHint:{suggestion:ImportZone&{matches:number;current:number}|null;
    groups:(ImportZone&{accounts:{id:string;matches:number}[];matches?:number})[]}|null;
  columns:{header:boolean;roles:string[];sample:string[]}|null;sheets:string[];items:ImportItem[];rows:ImportRow[]}
export type ImportResult = {applied:true;added:number;created:number;replayed:boolean}
type Counts = {name:string;operations:number;entries:number;openings:number;accounts:number;assets:number;
  users:number;icons:number;linkedIcons:number;history:number;from:string|null;to:string|null}
export type ArchivePreview = ImportTags & {starter:boolean;tagMode:TagMode;format:string;before:Counts;after:Counts;warnings:string[];canConvert:boolean;confirm:string;applied:boolean;
  authors:{id:string;name:string;total:number;canReplace:boolean;grouped:boolean}[];
  replacementWarnings:string[];replaceError:string|null;createConfirm:string|null;createError:string|null;createdBook:string|null}
export type BookDeletion = {deleted:false;name:string;entries:number;sensitive:boolean;confirm:string}
export type ActiveSession = {id:string;created:number;expires:number;current:boolean}
const catalogWrites=['add','settings','asset','move','remove','bulk','icon'] as const
type Answers = {
  debtList:{links:DebtLink[]}
  debtView:DebtView
  debtChange:{account:string;id?:string;code?:string;expires?:string;disconnected?:boolean}
  receipts:{count:number;more:boolean;rows:ReceiptRow[]};receipt:ReceiptReview
  fiscalReceipt:{document:Pick<ReceiptData,'seller'|'currency'|'total'|'items'|'payments'>&{instant:string}}
  previewReceipt:{debit:string;amounts:string[];matches:ReceiptReview['matches']}
  receiptRule:{ref:string|null;template:string|null}
  addReceipt:ReceiptReview&{duplicate:boolean};uploadReceipt:ReceiptReview&{duplicate:boolean}
  changeReceipt:ReceiptReview|{deleted:true;count:number}
  receiptBatches:{batches:{id:string;count:number;bytes:number}[];fits:boolean;missing:number;transfer:ExportJob|null}
  storedReceipts:{batches:{id:string;count:number;bytes:number;first:string;last:string}[]}
  releaseReceiptFiles:{removed:number}
  prepareExport:{transfer:ExportJob};exportStatus:{transfer:ExportJob|null}
  exportReceiptFiles:File;restoreReceiptFiles:{added:number};receiptFile:File
  session:Overview; signIn:Overview; reauthenticate:Overview; credentials:Overview; maskAmounts:{ok:boolean}; moveBook:{ok:boolean}
  oauthPreview:OAuthRequest; oauthApprove:{redirect:string}; oauthExtend:{ok:boolean}
  passkeyStart:PublicKeyCredentialCreationOptionsJSON|PublicKeyCredentialRequestOptionsJSON
  passkeyFinish:Overview&{book?:string;addedKeyId?:string};passkeyList:Overview&{keys:Passkey[]};passkeyRevoke:Overview&{keys:Passkey[]}
  signup:Overview; registrationSave:TelegramConfig&{remainingMs:number}; telegramUnlink:Overview
  telegramStart:{url:string}
  telegramExchange:{step:'login'|'recover'|'link'|'choose'|'reauth';invite:InviteInfo|null;installationInvite:InstallationInvite|null;canCreate:boolean;firstBook:boolean;telegramRequired:boolean;passkeys:PasskeyMode;otp:boolean;name:string;firstName:string;username:string;login:string|null}
  telegramComplete:{ok:true;book?:string;chat?:string;session?:Overview}
  installationStats:InstallationStats&{remainingMs:number}
  installationRights:InstallationRights;saveInstallationRights:InstallationRights
  installationUsers:{users:InstallationUser[];total:number;remainingMs:number}
  installationUnlinkTelegram:{ok:true;remainingMs:number}
  installationInvites:InstallationInvites;revokeInstallationInvite:InstallationInvites
  createInstallationInvite:InstallationInvites&{token:string;expires:number}
  installationAi:AiConfig&{remainingMs:number};saveInstallationAi:AiConfig
  budgetAi:AiConfig;saveBudgetAi:AiConfig
  telegramSettings:TelegramConfig&{remainingMs:number}; telegramCheck:{bot:TelegramBot}; telegramSave:TelegramConfig; telegramRemove:TelegramConfig
  telegramAccess:{chat:TelegramAccess|null}; saveTelegramAccess:{chat:TelegramAccess}
  otpSetup:{qr:string;secret:string;uri:string}; otpDisable:Overview; resetMemberOtp:{ok:boolean}
  otpEnable:Overview&{recoveryCodes:string[]}; otpRegenerate:Overview&{recoveryCodes:string[]}
  createBook:{book:string}; join:{book:string}; register:{book:string}; setup:{book:string}; inviteInfo:InviteInfo|InstallationInvite
  deleteBook:BookDeletion|{deleted:true}
  resourceUsage:{items:ResourceUsage[]}
  resourceInfo:unknown;resourceChange:unknown;resourceAdmin:{remainingMs:number}
  sessions:{sessions:ActiveSession[]}; revokeSession:{sessions:ActiveSession[]}
  people:{people:Person[];invitations:Invitation[];canInviteUser:boolean;transfer?:{holder:string}}
  peopleTotals:{totals:Record<string,number>;edits:Record<string,number>}
  transferBook:{ok:boolean}
  invite:{id:string;token:string;expires:number;canRegister:boolean}; revoke:{ok:boolean}
  createServiceAccount:{id:string}; apiKeys:KeyDirectory; createApiKey:{id:string;owner:string;token:string}; revokeApiKey:{ok:boolean}
  access:{ok:boolean}; assignAuthor:{ok:boolean}; profile:{name:string;icon:string|null}; preferences:{ok:boolean}; renameBook:{name:string}
  export:File; convert:File; exportTable:File; import:ArchivePreview; append:ImportPreview|ImportResult
  syncState:{receiptCount:number;admin:boolean;name:string;icon:string|null;title:string;bookId:string;links?:DebtLink[];resources?:unknown}
  myTimezone:{timezone:string|null}
  catalog:Catalog; balances:BalanceData; quotes:{quotes:Quotes;rules:Rule[];used:boolean|null}; previewRates:RatePreview
  rateHistory:{points:{day:string;n:string|null;d:string|null;asof:string|null;source:string|null;target_day:string|null;target_source:string|null}[]}
  statement:Statement; journal:Journal; report:ReportData
  reconcile:{receipts:{id:string;seller:string|null;moment:string;total:number}[]}
  openings:{through:string|null;rows:Line[]}
  operation:Operation; linkTarget:{note:string;related:RelatedOperation[];externalLinks:ExternalLink[]}; history:History; logout:{ok:boolean}
  removalCheck:{name:string;blocked:string|null}
  bulkPreview:BulkPlan; timePreview:TimePreview
} & Record<'save'|'void'|'timeChange'|'saveOpenings'|typeof catalogWrites[number],{op:string;version:number;replayed:boolean}>
export class Failure extends Error {
  constructor(message:string, public extras:{code?:string;unavailable?:boolean;allowOnce?:boolean;offsets?:string[];existing?:string;step?:string;appOnly?:boolean;passwordOnly?:boolean;field?:string;transactionsOnly?:boolean}={}, public status=0){super(message)}
}
const sync = new BroadcastChannel('drengi')
function clearBook(){
  resourceLimit.value=undefined
  exportJob.value=null
  state.value=undefined;replaced.value=false;networkError.value='';notice.value=''
  for(const k of Object.keys(pending) as (keyof Preferences)[])delete pending[k]
  setPrefs({})
  loadLayout('')
}
function closeBook(reason:{error:string}|{deleted:string}){
  clearBook()
  books.value=books.value.filter(b=>b.book!==book)
  unavailable.value=reason
  if('deleted' in reason)history.replaceState(null,'','/')
}
export function lock(){
  clearBook()
  account.value=undefined;books.value=[];locked.value=true;unavailable.value=undefined;themeMode.value='auto'
}
sync.onmessage=({data})=>{
  if(data==='logout' || (data?.identity && account.value && data.identity!==account.value.id))lock()
  else if(data?.theme && account.value)themeMode.value=data.theme
  else if(account.value && data?.sessionId===account.value.sessionId && typeof data.masked==='boolean')
    account.value={...account.value,masked:data.masked}
  else if(account.value && data?.identity===account.value.id && typeof data.sessionId==='string' && typeof data.otp==='boolean' &&
    (account.value.sessionId!==data.sessionId || account.value.otp!==data.otp || account.value.passkey!==data.passkey || account.value.recoveryLeft!==data.recoveryLeft || account.value.passwordReset!==data.passwordReset))
    account.value={...account.value,sessionId:data.sessionId,passkey:data.passkey,otp:data.otp,recoveryLeft:data.recoveryLeft,passwordReset:data.passwordReset}
  else if(data?.replaced===book && state.value && data.generation===state.value.book.generation) replaced.value=true
  else if(state.value && data?.book===book){
    if(data.action==='deleted')closeBook({deleted:state.value.book.name})
    else if(data.action==='catalog') void bootstrap().then(()=>changes.value++)
    else changes.value++
  }
}
type Answer<K extends keyof Answers> = K extends 'import'|'export'|'exportTable'|'convert'|'append'|'receiptFile'|'exportReceiptFiles' ? Answers[K] : Answers[K]&Reply
export async function api<K extends keyof Answers>(action:K,data:object={}, signal?:AbortSignal):Promise<Answer<K>> {
  if(replaced.value) throw new Failure('Данные бюджета заменены. Перезагрузи страницу.')
  const catalog=action==='myTimezone'||action==='saveOpenings'||catalogWrites.some(k=>k===action)||(action==='save'&&updatesCatalog(data))
  const write=catalog||action==='save'||action==='void'||action==='timeChange'||action==='addReceipt'||action==='uploadReceipt'
  const identity=account.value?.id
  const context=state.value?{member:state.value.viewer.member,access:state.value.viewer.access_id,generation:state.value.book.generation}:undefined
  const global=['session','credentials','otpSetup','otpEnable','otpDisable','otpRegenerate','signIn','reauthenticate','register','setup','maskAmounts','moveBook','createBook','inviteInfo','join','logout',
    'passkeyStart','passkeyFinish','passkeyList','passkeyRevoke',
    'signup','registrationSave','telegramUnlink','telegramStart','telegramExchange','telegramComplete','oauthPreview','oauthApprove',
    'sessions','revokeSession','installationStats','installationRights','saveInstallationRights','installationAi','saveInstallationAi','resourceAdmin',
    'installationUsers','installationUnlinkTelegram','installationInvites','createInstallationInvite','revokeInstallationInvite',
    'telegramSettings','telegramCheck','telegramSave','telegramRemove'].includes(action)
  const headers=new Headers({'X-Drengi':'1'})
  let body:string|FormData
  if(data instanceof FormData){
    if(!context || !['import','convert','append','uploadReceipt','restoreReceiptFiles'].includes(action)) throw new Failure('Открой бюджет заново.')
    body=data
    body.set('book',book)
    body.set('zone',zone.value)
    body.set('member',context.member)
    body.set('access',context.access)
    body.set('identity',identity!)
    body.set('generation',context.generation)
  }else{
    headers.set('Content-Type','application/json')
    const selection=['journal','report','statement','balances','debtView','exportTable','bulkPreview','bulk'].includes(action)
    body=JSON.stringify(global?{...data,identity}:{zone:selection?viewZone.value:zone.value,...data,book,identity,...context})
  }
  const number=++requestNumber
  let res:Response
  for(let attempt=0;;attempt++){
    try {
      res=await fetch('/api/'+action,{method:'POST',body,signal,credentials:'same-origin',cache:'no-store',headers,
        keepalive:(action==='preferences'||action==='maskAmounts'||action==='moveBook')&&typeof body==='string'&&body.length<16000})
      if (res.status>=500 && !attempt && write) continue
      break
    } catch (e) {
      if (signal?.aborted) throw e
      if (!attempt && write) continue
      throw new Failure(write?'Связь прервалась. Повтори без изменений или проверь журнал.':'Нет связи с сервером.')
    }
  }
  // An older request can finish on the previous server after the switch.
  const build=res.headers.get('X-Drengi-Version')
  if(build && number>buildRequest){
    buildRequest=number
    serverBuild.value=build
  }
  const download=action==='export'||action==='convert'||action==='exportTable'||action==='receiptFile'||action==='exportReceiptFiles'
  const mime=res.headers.get('Content-Type')?.split(';')[0]||''
  const binary=download && res.ok && (action==='receiptFile'?['image/jpeg','image/webp','image/png','application/pdf'].includes(mime):action==='exportTable'?
    ['text/csv','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/vnd.oasis.opendocument.spreadsheet'].includes(mime):
    mime==='application/zip')
  const answer=await (binary?res.blob():res.json()).catch(()=>null)
  if(identity && identity!==account.value?.id)throw new Failure('Сеанс изменился.')
  if(res.status===401 && action!=='signIn')lock()
  if(answer?.step==='passwordReset' && account.value)account.value={...account.value,passwordReset:true}
  if(res.status===403 && answer?.unavailable && !unavailable.value)closeBook({error:answer.error})
  if(res.status===409 && answer?.replaced===true) replaced.value=true
  if(res.status===409 && answer?.code==='resource_limit' && state.value && (!global || action==='createBook'))
    resourceLimit.value={resource:answer.resource,message:answer.error}
  if(!res.ok || !answer || (download&&!binary)) throw new Failure(answer?.error||'Не удалось прочитать ответ сервера.', answer||{},res.status)
  if(binary){
    const name=res.headers.get('Content-Disposition')?.match(/^attachment; filename="(Drengi-[a-z0-9_-]+\.(?:csv|xlsx|ods|drengi|zip)|receipt-[a-f0-9-]{36}\.(?:jpg|png|webp|pdf))"$/)?.[1]
    if(!name)throw new Failure('Не удалось получить имя файла. Повтори экспорт.')
    return new File([answer],name,{type:answer.type}) as Answer<K>
  }
  if(answer.firstJoin===true){
    try { sessionStorage.setItem('drengi:joined',answer.book) } catch { /* Help remains available in Settings. */ }
  }
  if(action==='import' && answer.applied===true){
    if(answer.authors.length>1){
      try { sessionStorage.setItem('drengi:imported',answer.createdBook||book) } catch { /* Storage is optional. */ }
    }
    if(answer.createdBook)location.assign(bookUrl(data instanceof FormData && data.get('bookId') || answer.createdBook))
    else{
      sync.postMessage({replaced:book,generation:context?.generation})
      reloadBook()
    }
  }
  if(action==='logout'){sync.postMessage('logout');lock()}
  if(action==='deleteBook' && answer.deleted){
    sync.postMessage({identity,book,action:'deleted'})
    if(state.value)closeBook({deleted:state.value.book.name})
  }
  if(write||action==='changeReceipt'||['profile','preferences','renameBook','access','assignAuthor','createServiceAccount'].includes(action)||(action==='append'&&answer.applied))
    sync.postMessage({identity,book,action:catalog||(!write&&action!=='changeReceipt')?'catalog':'reload'})
  return answer
}
export function saveDownload(file:File){
  const a=document.createElement('a')
  a.href=URL.createObjectURL(file)
  a.download=file.name
  a.click()
  window.setTimeout(()=>URL.revokeObjectURL(a.href),30000)
}
export function requestKey() {
  let last='', key=''
  return (data:object)=>{
    const json=JSON.stringify([zone.value,data])
    if (last!==json) { key=crypto.randomUUID(); last=json }
    return {...data,request:key}
  }
}
export const telegramConfirmation=(state:string)=>new BroadcastChannel('drengi:confirm:'+state)
export async function startTelegram(intent:'login'|'link'|'recover',back?:'preferences'){
  const {url}=await api('telegramStart',{intent,token:intent==='login'?inviteToken:undefined})
  try{
    const section=operationLink() || viewLink() || (intent==='login' && location.hash==='#change-password')?location.hash:''
    sessionStorage.setItem('drengi:telegramReturn',(state.value?.viewer.bookId||requested||'')+(back?'#'+back:section))
  }catch{ /* Storage is optional. */ }
  location.assign(url)
}
export function useSession(info:Overview){
  if(info.registration)registration.value=info.registration
  if(info.passkeys)passkeyMode.value=info.passkeys
  if(info.telegramRequired!==undefined){
    telegramRequired.value=info.telegramRequired
    installationInvitePassword.value=!!info.installationInvitePassword
  }
  if(info.telegramLogin!==undefined)telegramLogin.value=info.telegramLogin
  if(info.telegramChat!==undefined)telegramChat.value=info.telegramChat
  if(info.firstBook!==undefined)offerFirstBook.value=info.firstBook
  setupZones.value=info.setup ? info.zones : undefined
  if(!info.user){lock();return}
  const changed=account.value?.id!==info.user.id
  account.value=info.user
  if(changed){
    const initial=history.state?.offerOtp && history.state.theme
    if(initial==='dark'||initial==='light')theme.value=initial
    else{
      themeMode.value='auto'
      try{
        const saved=localStorage.getItem(themeKey(info.user.id))
        if(saved==='dark'||saved==='light')themeMode.value=saved
      }catch{ /* Follow the system when storage is disabled. */ }
    }
  }
  protectAmounts()
  books.value=info.books
  locked.value=false
  sync.postMessage({identity:info.user.id,sessionId:info.user.sessionId,passkey:info.user.passkey,otp:info.user.otp,recoveryLeft:info.user.recoveryLeft,passwordReset:info.user.passwordReset})
}
// These keys predate accounts. Import them only for the original local profile.
async function legacySettings(next:Catalog){
  const viewer=next.viewer
  if(book!=='personal'||viewer.member!=='me'||!account.value?.launcher)return
  let raw,old
  try {
    raw=JSON.parse(localStorage.getItem('drengi-ui')||'null')
    old=localStorage.getItem('drengi-zone')
  }catch{return}
  const context={generation:next.book.generation,member:viewer.member,access:viewer.access_id}
  if(viewer.timezone===null && !next.book.default_timezone && old && next.zones.includes(old)){
    await api('myTimezone',{previous:null,timezone:old,...context})
    viewer.timezone=old
    localStorage.removeItem('drengi-zone')
  }
  if(raw && typeof raw==='object' && !Object.keys(viewer.preferences).length){
    if(raw.masked===true)hidden.value=true
    const values:Partial<Preferences>={}
    for(const [key,v] of Object.entries(defaults)){
      if(key.startsWith('favorite'))continue
      const value=raw[key]
      if(Array.isArray(v)?Array.isArray(value)&&value.length<=4000&&value.every(i=>typeof i==='string'&&i.length<=128):
        typeof v==='boolean'?typeof value==='boolean':key!=='headerColor'&&key!=='defaultAccount'&&next.assets.some(a=>a.id===value))
        Object.assign(values,{[key]:value})
    }
    if(typeof raw.balanceConvert!=='boolean')values.balanceConvert=!!values.balanceUnit
    if(Array.isArray(raw.folded))values.includeExcluded=!raw.folded.includes('excluded')
    if(Object.keys(values).length){
      await api('preferences',{values,...context})
      viewer.preferences=values
    }
    for(const k of Object.keys(deviceDefaults))if(k in raw)Object.assign(viewer.preferences,{[k]:raw[k]})
    localStorage.removeItem('drengi-ui')
  }
}
let reloadId=0
export async function bootstrap(background?:{signal:AbortSignal;summary?:(data:unknown)=>void}) {
  const id=++reloadId
  networkError.value=''
  try {
    if(!account.value){
      useSession(await api('session'))
      if(!account.value || inviteToken!==null)return
    }
    if(inviteToken!==null || unavailable.value)return
    const link=operationLink()
    if(!state.value && link && !findBook(link.book)){
      unavailable.value={error:'Операция недоступна. Проверь ссылку и доступ к бюджету.'}
      return
    }
    if(!state.value && requested && viewLink() && !findBook(requested)){
      unavailable.value={error:'Выборка недоступна. Проверь ссылку и доступ к бюджету.'}
      return
    }
    if(!books.value.length)return
    if(!state.value)book=startBook()
    await savePreferences()
    const sent=snapshot
    const next=await api('catalog',background?.summary?{resources:true}:{},background?.signal)
    if(background?.signal.aborted || id!==reloadId || !account.value || unavailable.value)return
    if(state.value && next.book.generation!==state.value.book.generation){
      replaced.value=true
      return
    }
    book=next.book.book
    if(!state.value)await legacySettings(next)
    if(id!==reloadId || !account.value || unavailable.value)return
    if(!state.value && !link && !location.hash.includes('?')){
      try { localStorage.setItem('drengi:lastBook:'+account.value.id,next.book.book) } catch { /* Optional. */ }
    }
    const url=new URL(location.href)
    if(!link && url.searchParams.get('book')!==next.viewer.bookId){
      url.searchParams.set('book',next.viewer.bookId)
      history.replaceState(history.state,'',url)
    }
    const key='drengi:layout:'+next.viewer.access_id+':'+next.book.viewStamp
    if(key!==layoutKey)loadLayout(key,next.viewer.preferences)
    if(sent===snapshot && !Object.keys(pending).length)setPrefs(next.viewer.preferences)
    state.value=next;receiptCount.value=next.receiptCount;locked.value=false
    if(next.resources)background?.summary?.(next.resources)
  }
  catch(e){
    if(background)throw e
    if(id===reloadId && !locked.value && !unavailable.value)networkError.value=(e as Error).message
  }
}
let timer=0
export function toast(text:string) {
  notice.value=text
  window.clearTimeout(timer)
  timer=window.setTimeout(()=>notice.value='',4500)
}
