import {computed,nextTick,onScopeDispose,ref,shallowRef,watch,watchEffect,type Ref} from 'vue'
import {addDays,day,entryKind,findBook,operationLink,prefs,selectionZone,state,viewToday,viewZone,zone,type Filters,type Page} from './model'
import {localDate} from './dateTime'
import {address,readAddress,type Card,type View} from './views'

type Visit={page:Page;id:string;initial:View;error?:string}
type Step={id:string;index:number;depth:number;y?:number;report?:{expanded:string[];limit:number;selected:string}}
const visit=shallowRef<Visit>({page:'home',id:'',initial:{}})
export const page=computed(()=>visit.value.page)
export const initial=computed(()=>visit.value.initial)
export const visitId=computed(()=>visit.value.id)
export const routeError=computed(()=>visit.value.error)
export const card=shallowRef<Card>({})
export const shortLink=shallowRef<ReturnType<typeof operationLink>>()
export const saving=ref(false)
const live=shallowRef<View>({}), balances=shallowRef<View>({})
const current=computed(()=>({...live.value,...balances.value,tz:viewZone.value}))
let step:Step, lastHome:View={}
const pending=ref(0)
const guards=new Set<()=>boolean>()
export function guard(check:()=>boolean){
  guards.add(check)
  onScopeDispose(()=>guards.delete(check))
}
const leave=()=>!saving.value&&[...guards].reverse().every(check=>check())
export function protect(busy:()=>boolean,dirty:()=>boolean){
  guard(()=>!busy()&&(!dirty()||confirm('Есть несохранённые изменения. Выйти без сохранения?')))
  const unload=(e:BeforeUnloadEvent)=>{if(busy()||dirty()){e.preventDefault();e.returnValue=true}}
  window.addEventListener('beforeunload',unload)
  onScopeDispose(()=>window.removeEventListener('beforeunload',unload))
}
export const relativeDay=(s?:string)=>s==='yesterday'?addDays(viewToday.value,-1):!s||s==='today'?viewToday.value:s

// A calendar date that happens to be today stays fixed when opened from a bookmark.
export function useDay(date:Ref<string>,seed='today',hold?:()=>boolean){
  const relative=ref(seed==='today'||seed==='yesterday'?seed:'')
  watch(viewToday,()=>{
    if(hold?.())relative.value=''
    if(relative.value)date.value=relativeDay(relative.value)
  })
  watch(date,d=>{
    if(!relative.value||relativeDay(relative.value)!==d)relative.value=d===viewToday.value?'today':''
  },{flush:'sync'})
  return computed(()=>relative.value||date.value)
}

// Screens publish only their selection. The immutable seed changes on navigation, never while typing.
export function useView(snapshot:()=>View,aside=false){
  const id=visitId.value
  watchEffect(()=>{
    if(id===visitId.value)(aside?balances:live).value=snapshot()
  })
}
export function reportPosition(snapshot:()=>NonNullable<Step['report']>){
  const previous=step.report
  const id=visitId.value
  watchEffect(()=>{
    if(id!==visitId.value)return
    step.report=snapshot()
    if(!pending.value)remember()
  },{flush:'post'})
  return previous
}
export function preference<K extends keyof typeof prefs>(key:K,override?:typeof prefs[K]){
  const local=shallowRef(override)
  return computed({
    get:()=>local.value??prefs[key],
    set:(v:typeof prefs[K])=>{local.value=undefined;prefs[key]=v}
  })
}
export function refreshCalendar(){
  viewToday.value=localDate(new Date(),viewZone.value).slice(0,10)
}
watch(viewZone,refreshCalendar,{flush:'sync'})

function setView(to:Page,view:View,layer:Card={},error?:string){
  selectionZone.value=view.tz&&view.tz!==zone.value?view.tz:''
  if(to==='home'&&!error){
    entryKind.value=view.form||entryKind.value
    day.value=relativeDay(view.day)
  }
  visit.value={page:to,id:step.id,initial:view,error}
  live.value=view;balances.value={}
  card.value=layer
}
function remember(){
  if(!step||!state.value||pending.value)return
  if(page.value==='home'&&!routeError.value)lastHome=current.value
  step.y=window.scrollY
  history.replaceState({...history.state,drengi:step},'')
}
window.addEventListener('scrollend',remember)
function write(push=false){
  if(!state.value||!step||routeError.value||shortLink.value||pending.value)return
  const url=address(page.value,current.value,card.value)
  if(push)history.pushState({drengi:step},'',url)
  else if(location.pathname+location.search+location.hash!==url||!history.state?.drengi)
    history.replaceState({...history.state,drengi:step},'',url)
}
watchEffect(()=>write(),{flush:'post'})

function restore(y:number){
  const id=step.id
  nextTick(()=>{
    if(id!==step.id)return
    window.scrollTo({top:y,behavior:'instant'})
    if(!y||window.scrollY>=y-1)return
    // Data is fetched asynchronously. Stop restoring as soon as the reader takes over.
    const observer=new ResizeObserver(()=>{
      if(id!==step.id)return stop()
      window.scrollTo({top:y,behavior:'instant'})
      if(window.scrollY>=y-1)stop()
    })
    function stop(){
      observer.disconnect()
      for(const type of ['wheel','touchstart','pointerdown','keydown','popstate'])window.removeEventListener(type,stop)
    }
    for(const type of ['wheel','touchstart','pointerdown','keydown','popstate'])window.addEventListener(type,stop)
    observer.observe(document.body)
    setTimeout(stop,3000)
  })
}
function start(index=0):Step{return {id:crypto.randomUUID(),index,depth:0}}
// A cancelled traversal or a missing history entry won't dispatch popstate.
function traverse(delta:number,fallback:()=>void){
  function recover(){
    clearTimeout(pending.value)
    pending.value=0
    if(state.value)fallback()
  }
  pending.value=window.setTimeout(recover,500)
  try{history.go(delta)}catch{recover()}
}
function read(next:Step){
  clearTimeout(pending.value)
  pending.value=0
  const same=visitId.value===next.id
  step=next
  shortLink.value=operationLink()
  try{
    const link=shortLink.value
    if(link&&findBook(link.book)?.book!==state.value!.book.book){location.reload();return}
    const {page:to,view,card:layer}=link
      ?{page:'journal' as const,view:{},card:{op:link.op}}:readAddress(location.hash)
    if(same&&!link&&!routeError.value)card.value=layer
    else setView(to,view,layer)
  }catch(e){setView('home',{},{},(e as Error).message)}
  history.replaceState({...history.state,drengi:step},'')
  if(!same)restore(step.y||0)
}
export function startNavigation(){
  history.scrollRestoration='manual'
  read(history.state?.drengi||start())
}
window.addEventListener('hashchange',()=>{
  if(/^#(invite|debt|oauth)=/.test(location.hash)||!state.value&&location.hash==='#change-password')location.reload()
})
window.addEventListener('popstate',e=>{
  if(!state.value||!step||/^#(invite|debt|oauth)=/.test(location.hash))return
  const next:Step|undefined=e.state?.drengi
  if(!pending.value&&!leave()){
    const stay=()=>history.pushState({drengi:step},'',address(page.value,current.value,card.value))
    if(next&&next.index!==step.index)traverse(step.index-next.index,stay)
    else stay()
    return
  }
  if(page.value==='home'&&!routeError.value)lastHome=current.value
  read(next||start(step.index+1))
})

function selection(to:Page,f?:Partial<Filters>):View{
  if(!f&&to===page.value&&!routeError.value)return current.value
  if(to==='home'&&!f)return lastHome
  if(to==='balances'&&page.value==='home')return {...balances.value,tz:viewZone.value}
  if(to==='catalog'&&f?.asset)return {filters:{tab:'asset',from:f.from}}
  return {filters:f,tz:f?viewZone.value:zone.value}
}
export function navigate(to:Page,f?:Partial<Filters>,view=selection(to,f)){
  if(pending.value||!leave())return
  if(page.value===to&&!f&&!routeError.value&&!Object.keys(card.value).length){window.scrollTo(0,0);return}
  remember()
  step=start(step.index+1)
  shortLink.value=null
  setView(to,view,to==='catalog'&&f?.asset?{item:f.asset}:{})
  write(true)
  restore(0)
}
export function showCard(layer:Card,replace=false){
  if(saving.value||pending.value)return
  if(routeError.value){card.value=layer;return}
  if(!replace){
    remember()
    step={...step,index:step.index+1,depth:step.depth+1}
  }
  shortLink.value=null
  card.value=layer
  write(!replace)
}
export function closeCard(fallback:Card={},all=false){
  if(pending.value)return
  shortLink.value=null
  function close(){
    step.depth=0
    card.value=fallback
    write()
  }
  if(step.depth)traverse(all?-step.depth:-1,close)
  else close()
}
export function link(to:Page,f?:Partial<Filters>){
  return address(to,selection(to,f),to==='catalog'&&f?.asset?{item:f.asset}:{})
}
export const cardUrl=(layer:Card)=>address(page.value,current.value,layer)
function selectingText(event:MouseEvent){
  if(!event.detail||event.button)return false
  const selection=window.getSelection()
  return selection&&!selection.isCollapsed&&selection.containsNode(event.currentTarget as Node,true)
}
export function follow(event:MouseEvent,action:()=>void){
  if((event.currentTarget as HTMLElement)?.getAttribute('aria-disabled')==='true'||selectingText(event)){event.preventDefault();return}
  if(event.button||event.ctrlKey||event.metaKey||event.altKey||event.shiftKey)return
  event.preventDefault()
  action()
}
export function destination(to:Page,f?:Partial<Filters>){
  return {href:link(to,f),onClick:(e:MouseEvent)=>follow(e,()=>navigate(to,f))}
}
// Notes have their own links, and amounts must still receive pointer events for privacy mode.
function openRow(event:MouseEvent){
  if(event.button>1||event.defaultPrevented||selectingText(event)||(event.target as Element).closest('a,button'))return
  const anchor=(event.currentTarget as HTMLElement).querySelector<HTMLAnchorElement>('a.op-title')!
  if(event.button===1||event.ctrlKey||event.metaKey||event.shiftKey)window.open(anchor.href,'_blank','noopener')
  else anchor.click()
}
export const rowLinks={onClick:openRow,onAuxclick:openRow}

export function details(layer:Card){
  return {href:cardUrl(layer),draggable:false,onClick:(e:MouseEvent)=>follow(e,()=>showCard(layer))}
}
