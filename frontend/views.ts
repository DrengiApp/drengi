import {account,bookUrl,closePeriod,items,kinds,pages,passkeyMode,state,timezones,units,viewZone,type Filters,type Kind,type Page} from './model'
import {precisePeriod} from './dateTime'
import {presets} from './periods'
import {extension} from './extension'

export const settingsTitles={menu:'Настройки',account:'Логин и пароль',passkeys:'Ключи доступа',otp:'Одноразовые коды',profile:'Мой профиль',preferences:'Предпочтения',
  resources:extension?.bookTitle,resourceAdmin:extension?.adminTitle,
  sessions:'Активные сеансы',keys:'API и MCP',properties:'Свойства бюджета',people:'Участники и приглашения',archive:'Импорт и экспорт',
  installationAi:'Нейросеть установки',users:'Пользователи',linking:'Вход через Telegram',installation:'Сведения об установке',telegram:'Telegram-бот'}
export type Screen=keyof typeof settingsTitles
export type Card={op?:string;receipt?:string;settings?:Screen;member?:string;item?:string;openings?:boolean;change?:number}
export type View={
  filters?:Partial<Filters>;tz?:string;offset?:number;form?:Kind;day?:string;follow?:boolean;running?:boolean
  section?:'expense'|'income';byAccount?:boolean;include?:boolean;search?:string;archive?:boolean
  asof?:string;debts?:boolean;zeros?:boolean;excluded?:boolean;balanceAccount?:string;balanceTarget?:string
  mine?:boolean;completed?:boolean;through?:string;stamps?:boolean;timeOnly?:boolean
}
const textKeys=['account','asset','ref','tag','author','kind','type','text','min','max','mode','exceptions','recordedZone','recordedOffset','tab','since'] as const
const flags=['follow','running','include','archive','debts','zeros','excluded','mine','completed','stamps','timeOnly'] as const
const articles='account asset ref tag author text min max exact exceptions'
const periodKeys='period from to'
const totals='target mode'
const balances='asof search archive balanceAccount balanceTarget debts zeros excluded'
const allowed:Record<Page,string>={
  home:articles+' kind form day follow page '+balances,
  journal:articles+' kind type asc running page since basis start end zone offset startChoice endChoice recordedZone recordedOffset '+periodKeys+' '+totals,
  report:articles+' since section by include '+periodKeys+' '+totals,
  statement:'account asset text asc since page item openings '+periodKeys+' '+totals,
  balances,settlements:'account through stamps asc page '+periodKeys,
  receipts:'mine completed page',catalog:'tab search date item archive',history:'timeOnly page change'
}
const calendar=(page:Page)=>!['history','receipts','catalog'].includes(page)
const pageSize=(page:Page)=>page==='receipts'?50:60
const absolute=(start:string,end:string)=>{
  if(start===end)return start
  for(const size of [4,7]){
    const key=start.slice(0,size)
    if(start===key+(size===4?'-01-01':'-01')&&end===closePeriod(key))return key
  }
}

// Only selection fields belong here. Never serialize a form, preferences or a whole store.
export function address(page:Page,view:View={},card:Card={}){
  const f=view.filters||{}, q=new URLSearchParams()
  function put(key:string,value?:string|number|boolean){
    if(value!==undefined&&value!=='')q.set(key,typeof value==='boolean'?String(+value):String(value))
  }
  if(f.interval){
    const r=f.interval
    put('basis',r.basis);put('start',r.start);put('end',r.end)
    if(r.basis==='instant'){
      put('zone',r.zone);if(!r.zone)put('offset',r.offset)
      put('startChoice',r.startChoice);put('endChoice',r.endChoice)
    }
  }else if(f.preset)put('period',f.preset)
  else if(f.from&&f.to){
    const period=absolute(f.from,f.to)
    if(period)put('period',period)
    else{put('from',f.from);put('to',f.to)}
  }else if(page==='catalog')put('date',f.from)
  for(const key of textKeys)put(key,f[key])
  if(f.asc)put('asc',1)
  if(f.ref&&f.exactRef)put('exact',1)
  if(f.target!==undefined)put('target',f.target||'-')
  put('balanceAccount',view.balanceAccount)
  if(view.balanceTarget!==undefined)put('balanceTarget',view.balanceTarget||'-')
  if(view.byAccount!==undefined)put('by',view.byAccount?'account':'article')
  for(const key of ['form','day','asof','section','search','through'] as const)put(key,view[key])
  for(const key of flags)put(key,view[key])
  if(view.offset)put('page',1+view.offset/pageSize(page))
  if(calendar(page))put('tz',view.tz||viewZone.value)
  for(const key of ['item','openings','settings','member','receipt','op','change'] as const)put(key,card[key])
  put('v',state.value!.book.viewStamp)
  return bookUrl(state.value!.viewer.bookId)+'#'+page+'?'+q.toString().replaceAll('%2F','/').replaceAll('%3A',':')
}

export function canOpen(screen:Screen){
  if(screen==='passkeys')return passkeyMode.value!=='off'
  if(screen==='resources')return !!(extension && state.value)
  if(screen==='resourceAdmin')return !!(extension && account.value?.installationOwner && (account.value.otp || account.value.passkey))
  if(screen==='properties')return !!state.value?.viewer.admin
  if(['installation','telegram','users','installationAi'].includes(screen))return !!(account.value?.installationOwner && (account.value.otp || account.value.passkey))
  return true
}
const invalid='Не удалось открыть выборку. Проверь параметры ссылки.'
function check(ok:unknown,error=invalid):asserts ok{
  if(!ok)throw Error(error)
}
function date(s:string){
  check(/^(19\d\d|20\d\d|2100)-\d\d-\d\d$/.test(s)&&Number.isFinite(Date.parse(s))&&new Date(s).toISOString().startsWith(s))
  return s
}
function period(f:Partial<Filters>,s:string){
  if(Object.hasOwn(presets,s)){f.preset=s as Filters['preset'];return}
  check(/^\d{4}(-\d\d(-\d\d)?)?$/.test(s))
  f.from=date(s.length===4?s+'-01-01':s.length===7?s+'-01':s)
  f.to=closePeriod(s)
}
const timeZone=(id:string)=>timezones.value.some(z=>z.id===id)
const validId=(id:string)=>/^[\w-]{1,160}$/.test(id)
const missing='Элемент из ссылки больше недоступен в этом бюджете.'
const tabs=['account','asset','category','source','tag']
export function readAddress(hash:string):{page:Page;view:View;card:Card}{
  if(['#change-password','#preferences'].includes(hash))return {page:'home',view:{},card:{settings:hash==='#preferences'?'preferences':'account'}}
  let [section,params]=hash.slice(1).split(/\?(.*)/s)
  if(section==='settings'||section.startsWith('settings/')){
    check(!params)
    params='settings='+(section.split('/')[1]||'menu')
    section='home'
  }
  const page=(section||'home') as Page
  check(Object.hasOwn(pages,page))
  if(!params)return {page,view:{},card:{}}
  const q=new URLSearchParams(params)
  const keys=new Set((allowed[page]+' tz v op receipt settings member').split(' '))
  for(const key of q.keys())check(keys.has(key))
  function get(key:string){
    const v=q.get(key)
    if(v===null)return
    check(v&&q.getAll(key).length===1&&v.length<=(key.startsWith('recorded')?4096:1000)&&!v.includes('\0'))
    q.delete(key)
    return v
  }
  function flag(key:string){
    const s=get(key)
    if(s===undefined)return
    check(s==='1'||s==='0')
    return s==='1'
  }
  const stamp=get('v')
  if(stamp!==undefined)check(stamp===state.value!.book.viewStamp,'Ссылка устарела. Данные этого бюджета были заменены.')
  const f:Partial<Filters>={}, view:View={filters:f}, card:Card={}
  const tz=get('tz')
  if(tz){check(calendar(page)&&timeZone(tz));view.tz=tz}
  const n=get('page')
  if(n){check(/^[1-9]\d{0,5}$/.test(n));view.offset=(+n-1)*pageSize(page);check(view.offset<=1e7)}
  for(const key of flags)if(q.has(key))view[key]=flag(key)
  for(const key of textKeys)if(q.has(key))Object.assign(f,{[key]:get(key)})
  if(q.has('asc'))f.asc=flag('asc')
  if(q.has('exact'))f.exactRef=flag('exact')
  for(const key of ['target','balanceTarget'] as const){
    const id=get(key)
    if(id===undefined)continue
    check(id==='-'||Object.hasOwn(units.value,id),missing)
    if(key==='target')f.target=id==='-'?'':id
    else view.balanceTarget=id==='-'?'':id
  }
  if(q.has('balanceAccount')){
    view.balanceAccount=get('balanceAccount')
    check(stamp&&view.balanceAccount&&items.value[view.balanceAccount]?.kind==='account',missing)
  }
  if(f.tab)check(page==='catalog'&&tabs.includes(f.tab))
  if(f.type)check(!f.kind&&page==='journal'&&Object.hasOwn(kinds,f.type))
  if(f.kind)check(Object.hasOwn(kinds,f.kind))
  if(f.mode)check(['current','historical'].includes(f.mode))
  if(f.exceptions)check(['only','exclude'].includes(f.exceptions))
  if(f.text)check(f.text.length<=160)
  if(f.min||f.max)check(f.asset)
  if(f.exactRef)check(f.ref)
  if(f.asset)check(Object.hasOwn(units.value,f.asset),missing)
  for(const [key,types] of Object.entries({account:['account','folder'],ref:['category','source'],tag:['tag'],author:['author']}) as [keyof Pick<Filters,'account'|'tag'|'ref'|'author'>,string[]][]){
    const id=f[key]
    if(id)check(types.includes(items.value[id]?.kind),missing)
  }
  if(f.account&&['statement','settlements'].includes(page))check(items.value[f.account].kind==='account')
  if(page==='catalog'&&q.has('date'))f.from=date(get('date')!)
  const range=get('period')
  if(range){
    check(['journal','statement','report','settlements'].includes(page))
    period(f,range)
    if(f.preset==='after')check(f.account&&page!=='settlements'&&items.value[f.account].kind==='account')
  }else if(q.has('basis')){
    const basis=get('basis'),start=get('start'),end=get('end'),zone=get('zone')||'',offset=get('offset')
    check(page==='journal'&&(basis==='instant'||basis==='wall')&&start&&end&&(!zone||timeZone(zone)))
    for(const value of [start,end])check(/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?$/.test(value)&&Number.isFinite(Date.parse(value+'Z')))
    f.interval={basis,start,end,zone,offset}
    if(q.has('startChoice'))f.interval.startChoice=Number(get('startChoice'))
    if(q.has('endChoice'))f.interval.endChoice=Number(get('endChoice'))
    precisePeriod(f.interval)
  }else if(q.has('from')||q.has('to')){
    f.from=date(get('from')||'');f.to=date(get('to')||'');check(f.from<=f.to)
  }
  if(f.since)check(f.account&&f.from&&!f.interval&&/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(f.since))
  for(const key of ['day','asof'] as const){
    const value=get(key)
    if(value)view[key]=['today','yesterday'].includes(value)?value:date(value)
  }
  const form=get('form'),sectionMode=get('section'),by=get('by')
  if(form){check(page==='home'&&Object.hasOwn(kinds,form));view.form=form as Kind}
  if(sectionMode){check(sectionMode==='expense'||sectionMode==='income');view.section=sectionMode}
  if(by){check(by==='article'||by==='account');view.byAccount=by==='account'}
  if(q.has('search'))view.search=get('search')
  if(q.has('through')){
    view.through=get('through')
    check(view.through==='now'||view.through&&/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(view.through)&&Number.isFinite(Date.parse(view.through)))
  }
  const screen=get('settings') as Screen|undefined
  if(screen){
    check(Object.hasOwn(settingsTitles,screen))
    check(canOpen(screen),'Для этих настроек недостаточно прав.')
    card.settings=screen
  }
  for(const key of ['op','receipt','item','member'] as const){
    const id=get(key)
    if(id!==undefined){check(validId(id));card[key]=id}
  }
  if(q.has('openings')){check(page==='statement'&&f.account);card.openings=flag('openings')}
  if(q.has('change')){
    card.change=Number(get('change'))
    check(page==='history'&&Number.isSafeInteger(card.change)&&card.change>0)
  }
  if(card.member)check(screen==='people')
  check([card.item||card.receipt||card.op,card.openings,card.settings].filter(Boolean).length<=1)
  if(card.item&&card.op)check(card.receipt)
  if(card.item){
    const kind=items.value[card.item]?.kind
    check(page==='statement'?card.item===f.account:page==='catalog'&&(f.tab==='asset'?Object.hasOwn(units.value,card.item):
      !!kind&&(kind==='folder'?'account':kind)===(f.tab||'account')),missing)
  }
  if(card.item||card.op||card.receipt||card.member||card.change||card.openings||f.ref||f.asset||f.account||f.author||f.tag||f.target||view.balanceTarget)
    check(stamp,'В ссылке нет версии данных бюджета.')
  check(!q.size)
  return {page,view,card}
}
