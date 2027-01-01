<script setup lang="ts">
import {computed,nextTick,onMounted,onBeforeUnmount,reactive,ref,useId,watch} from 'vue'
import {defaultAccount} from './tree'
import {accounts,allowed,api,archivedBy,bootstrap,changes,cutSummary,day,entryKind,Failure,formatDay,instant,iso,items,kindOf,kinds,label,list,mainAsset,
  manualTags,now,prefs,preferred,requestKey,sharedValue,singular,state,tagKey,tagPattern,tagsByName,toast,today,unitOptions,units,updatesCatalog,zone,type ExternalLink,type Kind,type Line,type Operation} from './model'
import {amount,decimal,exchangeRate} from './money'
import {instants,offsetText,parseDateTime,seconds,utc} from './dateTime'
import Picker from './Picker.vue'
import AccountShortcuts from './AccountShortcuts.vue'
import Money from './Money.vue'
import Icon from './Icon.vue'
import DateNav from './DateNav.vue'
import ReceiptUpload from './ReceiptUpload.vue'
import TagInput from './TagInput.vue'
import LineTags from './LineTags.vue'
import WebLinks from './WebLinks.vue'

const props=defineProps<{operation?:Operation;copy?:boolean}>()
const emit=defineEmits<{saved:[d:string];busy:[value:boolean];reconcile:[account:string]}>()
const origin=props.operation
const editing=!!origin && !props.copy
const openedZone=zone.value
const mode=origin?ref<Kind>(kindOf(origin.lines) as Kind):entryKind
const initial=mode.value
const isPair=(k:Kind)=>k==='transfer'||k==='exchange'
const wasPair=isPair(initial)
const changing=computed(()=>editing&&mode.value!==initial)
const visited=new Set([initial])
const dropFee=ref(false)
const date=ref(editing?origin!.lines[0].when.slice(0,10):day.value)
const chosen=computed<string>({
  get:()=>origin?date.value:day.value,
  set:value=>{
    if(origin)date.value=value
    else day.value=value
    for(const p of d.value.parts)p.date=undefined
  }
})
const currentTime=ref(now().slice(11,16))
const clockTime=(stamp:string)=>stamp.slice(11,stamp.slice(17,19)==='00'?16:19)
const baseTime=ref(editing?clockTime(origin!.lines[0].when):currentTime.value)
const dateText=ref<string|null>(null), dateInput=ref<HTMLInputElement>(), dateError=ref('')
const dateErrorId=useId()
const dateAction=computed(()=>dateText.value===null?'Ввести дату и время текстом':'Применить дату и время')
const manualTime=ref(editing)
const form=ref<HTMLFormElement>()
const saving=ref(false), error=ref(''), exception=ref(false), offsets=ref<string[]>([])
const calc=ref(false)
const foldChoice=ref<{index:number;explicit?:boolean}>()
let request=requestKey()
const refKind=(kind:Kind)=>kind==='income'?'source':'category'
const refs=computed(()=>list(refKind(mode.value)))
const defaultRef=(kind:Kind)=>state.value?.objects.find(o=>o.is_default&&o.kind===refKind(kind))?.id||''

function part(kind:Kind,old?:Line){
  const account=old?.account||defaultAccount.value
  const asset=old?.asset||preferred(account)||mainAsset.value
  // В другом часовом поясе позиции одного чека могут попасть на разные дни.
  const when=editing&&old?old.when:''
  return {old,account,asset,manual:!!old,picked:false,opposite:'',n:old?decimal(old.minor,units.value[asset].scale):'',
    clock:when&&clockTime(when)!==baseTime.value?clockTime(when):undefined,
    date:when&&when.slice(0,10)!==chosen.value?when.slice(0,10):undefined,
    ref:old?.ref||defaultRef(kind),
    note:old?.note||'',tags:old?manualTags(old).slice():[] as string[]}
}
type Part=ReturnType<typeof part>
const destination=(from:string)=>accounts.value.find(o=>!o.hidden && !items.value[o.id].debt && o.id!==from)?.id||''
function feeDraft(fee?:Line){
  const commission=part('expense',fee)
  if(!fee)commission.account=commission.asset=commission.ref=''
  return {hasFee:!!fee,commission,previousFee:undefined as string|null|undefined}
}
function draft(k:Kind,lines:Line[]=[]){
  const paired=isPair(k)
  const a=paired?lines.find(o=>o.kind===k&&BigInt(o.minor)<0n):undefined
  const b=paired?lines.find(o=>o.kind===k&&BigInt(o.minor)>0n):undefined
  const fee=paired?lines.find(o=>o.kind==='expense'):undefined
  const base=part(k,paired?a:lines[0])
  const dest=b?.account||destination(base.account)
  const other=unitOptions.value.filter(c=>!c.hidden&&c.id!==base.asset&&allowed(base.account,c.id))
  const second=b?.asset||other.find(c=>c.code==='USD')?.id||other[0]?.id||unitOptions.value.find(c=>c.id!==base.asset)?.id||''
  return {parts: !paired && lines.length?lines.map(x=>part(k,x)):[base],dest,second,
    incoming:b,received:b?decimal(b.minor,units.value[b.asset].scale):'',convert:k==='exchange'||!!(b&&a?.asset!==b.asset),
    related:editing&&lines.length?origin?.related?.filter(r=>!r.incoming)??[]:[],
    externalLinks:editing&&lines.length?origin?.externalLinks?.map(link=>({...link}))??[]:[],
    ...feeDraft(fee)}
}
const drafts=reactive<Record<Kind,ReturnType<typeof draft>>>(Object.fromEntries(
  (Object.keys(kinds) as Kind[]).map(k=>[k,draft(k,k===mode.value?origin?.lines:[])])) as Record<Kind,ReturnType<typeof draft>>)
const started=(row:ReturnType<typeof draft>)=>row.related.length>0||row.externalLinks.length>0||row.parts.length>1||row.parts.some(p=>p.n||p.note||p.tags.length)||row.hasFee||!!row.received
const hasDraft=computed(()=>Object.values(drafts).some(started))
const upload=ref(false)
const purchase=ref<ReturnType<typeof prepare>[number]>()
const paused=computed(()=>dateText.value!==null || saving.value || upload.value || !!error.value)
const keepDay=computed(()=>manualTime.value || hasDraft.value || paused.value)
defineExpose({hasDraft,keepDay,tick})
watch(defaultAccount,(id,previous)=>{
  if(origin)return
  for(const [kind,row] of Object.entries(drafts)){
    const p=row.parts[0]
    if(started(row)||p.account!==previous)continue
    pickAccount(p,id,false)
    if(kind==='transfer'&&row.dest===id)row.dest=destination(id)
    if(row.convert&&row.second===p.asset)row.second=draft(kind as Kind).second
  }
})
// The entry page stays mounted while editing the catalog. Keep any started transaction intact.
watch(archivedBy,(now,old)=>{
  const replace=(id:string)=>!items.value[id]||now.has(id)&&!old.has(id)
  for(const k of Object.keys(kinds) as Kind[]){
    const row=drafts[k], p=row.parts[0]
    for(const line of row.parts)if(line.tags.some(t=>!items.value[t]))line.tags=line.tags.filter(t=>items.value[t])
    if(origin||started(row))continue
    if(!units.value[p.asset]){p.manual=false;pickAccount(p,p.account,p.picked)}
    if(replace(p.account))pickAccount(p,defaultAccount.value,false)
    if((k==='income'||k==='expense')&&replace(p.ref))p.ref=part(k).ref
    if(k==='transfer'&&(replace(row.dest)||row.dest===p.account))row.dest=destination(p.account)
    if(row.convert&&!units.value[row.second])row.second=unitOptions.value.find(u=>!u.hidden&&u.id!==p.asset)?.id||''
  }
})
const d=computed(()=>drafts[mode.value])
const existingLinks=new Set(editing?origin?.related?.filter(r=>!r.incoming).map(r=>r.links.web):[])
const related=computed(()=>d.value.related.map(r=>r.links.web).filter(url=>!existingLinks.has(url)))
const removed=ref<string[]>([])
const removedUrls=computed(()=>editing?origin?.externalLinks?.filter(r=>!d.value.externalLinks.some(l=>l.url===r.url)).map(r=>r.url):undefined)
function rename(link:ExternalLink){
  const target=d.value.externalLinks.find(r=>r.url===link.url)
  if(target)target.title=link.title
}
function unlink(index:number){
  const url=d.value.related.splice(index,1)[0].links.web
  if(existingLinks.has(url))removed.value.push(url)
}
async function changeNote(part:Part,note:string,finished=false){
  const inserted=note.length-part.note.length
  part.note=note
  // A URL typed one character at a time has no known end until a delimiter or blur.
  if(!/https?:\/\//i.test(note)||(!finished&&inserted<=1&&!/\s$/.test(note))||Array.from(note).length>6000)return
  const links=d.value.related
  const external=d.value.externalLinks
  try{
    const result=await api('linkTarget',{note,op:editing?origin!.op:undefined})
    if(part.note!==note || d.value.related!==links || saving.value)return
    for(const item of result.related){
      removed.value=removed.value.filter(url=>url!==item.links.web)
      if(!links.some(r=>r.links.web===item.links.web))links.push(item)
    }
    for(const item of result.externalLinks){
      if(!external.some(r=>r.url===item.url))external.push(item)
    }
    part.note=result.note
  }catch(e){
    if(part.note===note && d.value.related===links)error.value=(e as Error).message
  }
}
const first=computed(()=>d.value.parts[0])
const paired=computed(()=>isPair(mode.value))
function feeOf(row:ReturnType<typeof draft>){
  const f=row.commission, source=row.parts[0]
  const account=f.account||source.account
  const asset=f.asset||(account!==source.account&&preferred(account))||source.asset
  const category=state.value?.book.fee_category
  return {...f,account,asset,ref:f.ref||(category&&!archivedBy.value.has(category)?category:defaultRef('expense'))}
}
const fee=computed(()=>feeOf(d.value))
const lostFee=computed(()=>changing.value&&mode.value==='income'&&wasPair?drafts[initial].commission.old:undefined)
const cannotPair=computed(()=>editing&&!wasPair&&(origin!.lines.length>1||drafts[initial].parts.length>1))
const split=computed(()=>d.value.parts.length>1)
const expanded=ref<Part>()
const article=computed(()=>mode.value==='income'?'Источник':'Категория')
const commonAccount=computed(()=>sharedValue(d.value.parts,p=>p.account))
const commonRef=computed(()=>sharedValue(d.value.parts,p=>p.ref))
const digits=computed(()=>Math.max(...d.value.parts.map(p=>p.n.length)))
const clockOf=(p:Part)=>p.clock??baseTime.value
const commonTime=computed(()=>sharedValue(d.value.parts,clockOf))
const typedDate=computed(()=>{
  if(dateText.value===null||(!dateText.value&&commonTime.value===undefined))return
  try{return parseDateTime(dateText.value,zone.value)}
  catch(e){return {when:'',fold:undefined,error:(e as Error).message}}
})
const stamp=(p:Part)=>typedDate.value?.when??seconds((p.date??chosen.value)+' '+clockOf(p))
const moments=computed(()=>{
  const result=new Map<string,number[]>()
  for(const when of new Set(d.value.parts.map(stamp)))result.set(when,instants(when,zone.value))
  return result
})
function foldFor(p:Part){
  if(typedDate.value)return typedDate.value.fold
  // Уточнение повторного часа для одной строки не должно менять момент остальных.
  if(editing&&!foldChoice.value?.explicit&&p.old?.when===stamp(p))return
  return foldChoice.value?.index
}
const time=computed({
  get:()=>commonTime.value??'',
  set:(v:string)=>{
    baseTime.value=v
    for(const p of d.value.parts)p.clock=undefined
  }
})
const offTime=computed(()=>time.value!==currentTime.value)
const differentAuthors=computed(()=>editing&&sharedValue(d.value.parts,author)===undefined)
function author(p:Part){
  const id=p.old?.author??state.value?.viewer.member
  return id&&items.value[id]?.assigned_to||id
}
function changeClock(p:Part,value:string){
  manualTime.value=true
  p.clock=value
  if(commonTime.value!==undefined)expanded.value=p
  foldChoice.value=undefined
}
function setAll(field:'account'|'ref',id:string){
  for(const p of d.value.parts){
    if(field==='account')pickAccount(p,id)
    else p.ref=id
  }
}
const labelSave=computed(()=>editing?'Сохранить изменения':'Создать '+({expense:'расход',income:'доход',transfer:'перевод',exchange:'обмен'}[mode.value]))
const warning=computed(()=>{
  const accounts=d.value.parts.map(p=>[p.account,p.asset])
  if(mode.value==='transfer')accounts.push([d.value.dest,d.value.convert?d.value.second:first.value.asset])
  if(mode.value==='exchange')accounts.push([first.value.account,d.value.second])
  if(d.value.hasFee)accounts.push([fee.value.account,fee.value.asset])
  const original=editing&&origin!.lines.find(row=>{
    const cut=items.value[row.account]?.through
    return cut&&instant(row).valueOf()<=Date.parse(cut)
  })
  const blocked=original?original.account:accounts.find(([a],i)=>{
    const cut=items.value[a]?.through
    const p=d.value.parts[i]||first.value
    if(!cut)return false
    const old=editing?(p.old||origin!.lines[0]):undefined
    const when=stamp(p), fold=foldFor(p)
    const times=old&&when===old.when&&fold===undefined?[instant(old).valueOf()]:moments.value.get(when)!
    const ms=times.length===1?times[0]:times.at(fold??-1)
    return ms!==undefined&&ms<=Date.parse(cut)
  })?.[0]
  if(blocked){
    const text='«'+label(blocked)+'» сверено по '+cutSummary(items.value[blocked].through!)+'. '
    return {account:blocked,text:text+(original?'Чтобы изменить операцию,':'Выбери другой счёт или время. Ну или')}
  }
  const wrong=accounts.find(([a,u])=>units.value[u]&&!allowed(a,u))
  return wrong?{text:units.value[wrong[1]]?.code+' вне списка счёта «'+label(wrong[0])+'». Смени валюту или подтверди исключение при записи.'}:undefined
})
function focus(selector?:string){
  if(selector||!matchMedia('(pointer: coarse)').matches)
    nextTick(()=>form.value?.querySelector<HTMLInputElement>(selector||'.amount-input')?.focus({preventScroll:!selector}))
}
onMounted(focus)
const idleLimit=10*60*1000
const canExpire=computed(()=>!origin && !hasDraft.value && !paused.value && (manualTime.value || chosen.value!==today.value))
let expiresAt=0, idleTimer:number|undefined
function scheduleReset(){
  window.clearTimeout(idleTimer)
  expiresAt=canExpire.value?Date.now()+idleLimit:0
  if(expiresAt)idleTimer=window.setTimeout(tick,idleLimit)
}
watch([canExpire,chosen,time],scheduleReset,{immediate:true})
function activity(){
  if(!expiresAt)return
  // The first tap after sleep can arrive before the suspended timer.
  if(Date.now()>=expiresAt)tick()
  else scheduleReset()
}
function goNow(stamp=now()){
  chosen.value=stamp.slice(0,10)
  time.value=currentTime.value=stamp.slice(11,16)
  manualTime.value=editing
  foldChoice.value=undefined
}
function tick(){
  const stamp=now()
  currentTime.value=stamp.slice(11,16)
  if(expiresAt && Date.now()>=expiresAt && canExpire.value)goNow(stamp)
  else if(!paused.value && !manualTime.value && chosen.value===stamp.slice(0,10))time.value=currentTime.value
}
const timer=window.setInterval(tick,15000)
onBeforeUnmount(()=>{window.clearInterval(timer);window.clearTimeout(idleTimer)})
watch([zone,today,chosen,paused],tick)
function resetMessages(){error.value='';exception.value=false;offsets.value=[]}
watch([mode,chosen,time,d,zone],resetMessages,{deep:true})
watch([chosen,time,zone],()=>foldChoice.value=undefined,{flush:'sync'})
function editDate(){
  dateText.value=time.value?stamp(first.value).slice(11)+' '+iso(chosen.value):''
  nextTick(()=>dateInput.value?.focus())
}
function closeDate(){
  dateText.value=null
  dateError.value=''
  focus('.date-toggle')
}
function applyDate(){
  if(dateText.value===null)return true
  const typed=typedDate.value
  if(typed&&'error' in typed){
    dateError.value=typed.error
    dateInput.value?.focus()
    return false
  }
  if(typed){
    chosen.value=typed.when.slice(0,10)
    time.value=clockTime(typed.when)
    manualTime.value=true
    if(typed.fold!==undefined)foldChoice.value={index:typed.fold,explicit:true}
  }
  closeDate()
  return true
}
// Разбитая покупка остаётся целиком в расходах. Остальные вкладки делят одну позицию.
let single=initial
if(!origin)watch(mode,next=>{
  const previous=single, from=drafts[previous], to=drafts[next]
  if(to.parts.length>1)return
  single=next
  const p=from.parts[0], target=to.parts[0]
  const carry=started(from)||p.picked||p.manual
  if(isPair(next)){
    const other=drafts[next==='transfer'?'exchange':'transfer']
    if(other.hasFee){
      Object.assign(to,{hasFee:true,commission:other.commission,previousFee:other.previousFee})
      Object.assign(other,feeDraft())
    }
  }
  if(!carry||previous===next||from.parts.length>1)return
  from.parts=[{...part(previous),ref:p.ref,account:p.account,asset:p.asset}]
  to.parts=[p]
  p.ref=target.ref
  to.related=from.related
  from.related=[]
  to.externalLinks=from.externalLinks
  from.externalLinks=[]
  // Даже через несколько вкладок доход относится к зачислению, расход — к списанию.
  if(previous==='transfer')p.opposite=from.dest
  if(previous==='income'&&next==='transfer'&&!p.opposite)
    p.opposite=target.account===p.account?destination(p.account):target.account
  if(p.opposite&&(previous==='income'||next==='income')){
    ;[p.account,p.opposite]=[p.opposite,p.account]
  }
  if(next==='transfer'){
    to.dest=p.opposite||to.dest
    if(to.dest===p.account)to.dest=destination(p.account)
  }
  if(to.convert&&!to.received&&to.second===p.asset)
    to.second=unitOptions.value.find(c=>!c.hidden&&c.id!==p.asset)?.id||''
},{flush:'sync'})
// При правке сохраняем исходные позиции и обе стороны операции до подтверждения.
function changeKind(k:Kind){
  const source=drafts[initial], target=drafts[k]
  const copy=(p:Part)=>({...p,tags:p.tags.slice()})
  const base=copy(source.parts[0])
  target.related=source.related
  target.externalLinks=source.externalLinks
  if(isPair(k)){
    target.parts=[base]
    target.dest=''
    target.second=''
    if(wasPair){
      target.incoming=source.incoming
      target.hasFee=source.hasFee
      target.commission=copy(source.commission)
      target.previousFee=source.previousFee
      if(source.convert){
        target.convert=true
        target.second=source.second
        target.received=source.received
      }
    }else if(initial==='income'){
      target.incoming=base.old
      if(k==='transfer'){
        target.dest=base.account
        base.account=''
      }else{
        target.second=base.asset
        target.received=base.n
        base.asset=base.n=''
      }
    }
  }else if(wasPair){
    const credit=source.incoming!
    if(k==='income'){
      base.old=credit
      if(initial==='transfer')base.account=source.dest
      if(source.convert){base.n=source.received;base.asset=source.second}
    }
    const debit=source.parts[0].old!
    if(base.note===debit.note)base.note=[...new Set([base.note,credit.note].filter(Boolean))].join('\n')
    if(JSON.stringify(base.tags)===JSON.stringify(manualTags(debit)))base.tags=[...new Set([...base.tags,...manualTags(credit)])]
    base.ref=defaultRef(k)
    target.parts=[base]
    if(k==='expense'&&source.hasFee)target.parts.push(copy(feeOf(source)))
  }else{
    target.parts=source.parts.map(p=>({...copy(p),ref:defaultRef(k)}))
  }
}
function switchKind(k:Kind){
  if(editing&&!visited.has(k)){
    changeKind(k)
    visited.add(k)
  }
  mode.value=k
  expanded.value=undefined
  calc.value=false
  focus()
}
function pickAccount(p:Part,id:string,picked=true){
  p.picked=picked
  p.account=id
  if(!p.manual)p.asset=preferred(id)||mainAsset.value
}
function pickFeeCategory(id:string){
  const previous=state.value!.book.fee_category
  d.value.previousFee=id===previous||id===d.value.commission.old?.ref?undefined:previous
  d.value.commission.ref=id
}
function amountKey(e:KeyboardEvent){
  if(e.key==='='&&!split.value){ e.preventDefault(); calcNow() }
  if(e.key==='Tab' && !e.shiftKey && !d.value.convert) {
    const memo=(e.target as HTMLElement).closest('.part')?.querySelector('textarea')
    if(memo){e.preventDefault();memo.focus()}
  }
}
function addPart(){
  const p=part(mode.value)
  p.asset=first.value.asset;p.account=first.value.account;p.manual=first.value.manual
  if(split.value&&commonRef.value)p.ref=commonRef.value
  p.clock=first.value.clock
  d.value.parts.push(p)
  nextTick(()=>Array.from(form.value!.querySelectorAll<HTMLInputElement>('.amount-input')).at(-1)?.focus())
}
function removePart(i:number){
  d.value.parts.splice(i,1)
  if(!split.value){
    single=mode.value
    expanded.value=undefined
    chosen.value=first.value.date??chosen.value
    time.value=clockOf(first.value)
  }
}
function toggleConvert(){
  if(changing.value&&initial==='income'){
    const f=first.value,row=d.value
    if(row.convert){
      row.second=f.asset
      row.received=f.n
      f.asset=f.n=''
      focus('.amount-input')
    }else{
      f.asset=row.second
      f.n=row.received
    }
    return
  }
  if(!d.value.convert)return
  const target=preferred(d.value.dest)
  const u=first.value.asset
  const match=unitOptions.value.find(c=>units.value[u]?.instrument==='iso:EUR'?c.instrument?.startsWith('stellar:EURMTL:'):c.instrument==='iso:EUR')
  d.value.second=target && target!==u?target:match?.id||unitOptions.value.find(c=>!c.hidden && c.id!==u)?.id||''
  focus('.received')
}
function swap(){
  const f=first.value, p=d.value
  f.picked=true
  ;[p.dest,f.account]=[f.account,p.dest]
  if(p.convert){
    ;[p.second,f.asset]=[f.asset,p.second]
    ;[p.received,f.n]=[f.n,p.received]
    f.manual=true
  }
  if(!p.convert&&!f.manual)f.asset=preferred(f.account)||mainAsset.value
}
function calcNow(){
  try{
    if(!units.value[first.value.asset])throw Error('Выбери валюту.')
    const p=first.value,s=units.value[p.asset].scale
    p.n=decimal(amount(p.n,s),s)
    calc.value=false; focus()
  }catch(e){error.value=(e as Error).message}
}
const parity=computed(()=>{
  const f=first.value,p=d.value
  const pair=[units.value[f.asset]?.instrument,units.value[p.second]?.instrument]
  if(!p.convert||!pair.includes('iso:EUR')||!pair.some(i=>i?.startsWith('stellar:EURMTL:')))return ''
  try {
    const scale=units.value[p.second].scale
    return decimal(amount(f.n,scale),scale)
  } catch {return ''}
})
const rate=computed(()=>{
  if(!d.value.convert)return ''
  const a=units.value[first.value.asset], b=units.value[d.value.second]
  try{
    return exchangeRate(amount(first.value.n,a.scale),a,amount(d.value.received,b.scale),b)
  }catch{return ''}
})
const splitTotals=computed(()=>{
  const r:Record<string,bigint>={}
  for(const p of d.value.parts)try{r[p.asset]=(r[p.asset]||0n)+amount(p.n,units.value[p.asset].scale)}catch{continue}
  return r
})
const remainder=computed(()=>{
  if(!editing || origin!.lines.length!==1 || !split.value)return
  const r=origin!.lines[0]
  if(d.value.parts.some(p=>p.asset!==r.asset))return
  const n=(r.kind==='income'?1n:-1n)*BigInt(r.minor)-(splitTotals.value[r.asset]||0n)
  const blank=d.value.parts.filter(p=>!p.n)
  return {n,asset:r.asset,blank:n>0n && blank.length===1?blank[0]:undefined}
})
const partLimit=editing?Math.max(150,origin!.lines.length):150
function prepare(){
  const k=mode.value, o=d.value, base=first.value
  if(o.parts.some(p=>!units.value[p.asset]) || (o.convert&&!units.value[o.second]) || (o.hasFee&&!units.value[fee.value.asset]))
    throw Error('Выбери валюту.')
  const value=(p:Part)=>amount(p.n,units.value[p.asset].scale)
  const one=(p:Part,kind:Kind,n:bigint,asset=p.asset,account=p.account,old:Line|null|undefined=p.old)=>({
    id:editing?old?.id:undefined,when:stamp(p),fold:foldFor(p),kind,account,asset,minor:String(n),
    ref:kind==='expense'||kind==='income'?p.ref:null,note:p.note,tags:p.tags,manualTags:true,
    previousNote:editing&&old?.mentions?old.note:undefined})
  if(!paired.value) return o.parts.map(p=>one(p,k,(k==='income'?1n:-1n)*value(p)))
  if(k==='transfer' && base.account===o.dest)throw Error('Выбери разные счета.')
  if(o.convert && base.asset===o.second) throw Error('Выбери две разные валюты.')
  const a=value(base), b=o.convert?amount(o.received,units.value[o.second].scale):a
  const rows=[one(base,k,-a,base.asset,base.account,base.old?.kind==='income'?null:base.old),
    one(base,k,b,o.convert?o.second:base.asset,k==='transfer'?o.dest:base.account,o.incoming??null)]
  // A filtered bulk edit can affect just one side. Keep that difference on unrelated edits.
  if(o.incoming&&base.old){
    if(base.note===base.old.note)rows[1].note=o.incoming.note
    if(JSON.stringify(base.tags)===JSON.stringify(manualTags(base.old)))rows[1].tags=manualTags(o.incoming)
  }
  if(o.hasFee) {
    if(!fee.value.ref)throw Error('Выбери категорию комиссии.')
    rows.push(one(fee.value,'expense',-value(fee.value)))
  }
  return rows
}
function clearDraft(){
  request=requestKey()
  single=mode.value
  for(const k of Object.keys(kinds) as Kind[]){
    const row=drafts[k], fresh=draft(k)
    const {account,asset}=row.parts[0]
    if(!archivedBy.value.has(account))Object.assign(fresh.parts[0],{account,asset:preferred(account)||(allowed(account,asset)?asset:mainAsset.value)})
    fresh.dest=archivedBy.value.has(row.dest)||row.dest===fresh.parts[0].account?destination(fresh.parts[0].account):row.dest
    fresh.second=row.second
    drafts[k]=fresh
  }
  expanded.value=undefined
  calc.value=false;focus()
}
function attach(){
  if(!applyDate())return
  resetMessages()
  try{
    purchase.value=first.value.n.trim()?prepare()[0]:undefined
    upload.value=true
  }catch(e){error.value=(e as Error).message}
}
function attached(){
  upload.value=false
  if(purchase.value){
    clearDraft()
    emit('saved',chosen.value)
  }
}
// Ноль и незавершённое выражение при наборе не должны сдвигать форму предупреждением.
function unfinished(text:string){
  const s=text.trim()
  return !s||/^0+([.,]0*)?$/.test(s)||/[.,+*×÷/-]$/.test(s)
}
const originals=new Map(editing?origin!.lines.map(row=>[row.id,row]):[])
function tagProblem(row:ReturnType<typeof prepare>[number],old?:Line){
  if(row.tags.some(id=>items.value[id]?.kind!=='tag'))return 'Проверь теги операции.'
  const tags=new Set(row.tags)
  // В старых комментариях скобки могли быть простым текстом.
  if(!old||row.note!==old.note||old.mentions)for(const [,raw] of row.note.matchAll(tagPattern)){
    const key=tagKey(raw)
    if(!key)continue
    const tag=tagsByName.value.get(key)
    if(!tag&&Array.from(raw.trim()).length>64)return 'В названии тега может быть до 64 знаков.'
    tags.add(tag?.id??'['+key+']')
  }
  if(tags.size>50)return 'В одной позиции может быть до 50 тегов.'
}
// Кнопка, Enter и быстрый ввод из справочника используют одни и те же готовые строки.
const prepared=computed(()=>{
  const o=d.value
  if(lostFee.value&&!dropFee.value)return
  if(warning.value?.account||typedDate.value?.when===''||o.parts.some(p=>unfinished(p.n))||
    (o.convert&&unfinished(o.received))||(o.hasFee&&unfinished(o.commission.n)))return
  if(editing&&zone.value!==openedZone)return {problem:'Часовой пояс изменился. Открой операцию заново, чтобы проверить время.'}
  if(o.parts.length>partLimit)return {problem:'В одной операции допустимо до '+partLimit+' позиций.'}
  if(!typedDate.value&&o.parts.some(p=>!clockOf(p)))return {problem:'Укажи время операции.'}
  try{
    const lines=prepare()
    for(const row of lines){
      if(items.value[row.account]?.kind!=='account')return {problem:'Выбери счёт.'}
      if(row.ref&&items.value[row.ref]?.kind!==refKind(row.kind))return {problem:'Выбери статью заново.'}
      const old=row.id?originals.get(row.id):undefined
      if(row.note!==old?.note&&row.note.length>1500&&Array.from(row.note).length>1500)
        return {problem:'В комментарии можно оставить до 1500 знаков. Длинные ссылки вставляй по одной.'}
      const problem=tagProblem(row,old)
      if(problem)return {problem}
      if(editing&&row.fold===undefined&&row.when===(old??origin!.lines[0]).when)continue
      const times=moments.value.get(row.when)!
      if(!times.length)return {problem:'При переводе часов такого времени нет. Выбери другое время.'}
      if(times.length>1&&row.fold===undefined)return {problem:'Это время было дважды. Выбери смещение.',
        offsets:times.map(ms=>offsetText((utc(row.when)-ms)/1000))}
    }
    return {lines}
  }catch(e){return {problem:(e as Error).message}}
})
function chooseOffset(index:number){
  if(!applyDate())return
  resetMessages()
  foldChoice.value={index}
}
async function submit(once=false){
  if(saving.value||!applyDate())return
  resetMessages()
  try{
    const lines=prepared.value?.lines
    if(!lines||!form.value?.reportValidity())return
    const date=chosen.value, title=singular[mode.value]
    const {hasFee,previousFee}=d.value
    const catalog=state.value!
    const remember=catalog.viewer.admin && hasFee && previousFee!==undefined
    const payload={op:editing?origin!.op:undefined,version:editing?origin!.version:undefined,lines,once,
      externalLinks:d.value.externalLinks,removeExternalLinks:removedUrls.value,
      related:related.value,removeRelated:removed.value,...(remember?{previousFee}:{})}
    saving.value=true;emit('busy',true)
    const saved=await api('save',request(payload))
    if(updatesCatalog(payload))await bootstrap()
    // Only our own next revision is accounted for. Gaps and retries still need the normal catalog check.
    else if(state.value===catalog && !saved.replayed && saved.version===catalog.revision+1 &&
      saved.revision===saved.version){
      catalog.revision=saved.revision
    }
    if(!origin)clearDraft()
    changes.value++;toast(editing?'Изменения сохранены':title+' · записано')
    emit('saved',date)
  } catch(e) {
    if(e instanceof Failure&&e.extras.code==='account_reconciled'){
      await bootstrap()
      if(warning.value?.account)return
    }
    error.value=(e as Error).message
    if(e instanceof Failure){exception.value=!!e.extras.allowOnce;offsets.value=e.extras.offsets||[]}
  } finally {saving.value=false;emit('busy',false)}
}
</script>

<template>
  <section class="composer" :class="{panel:!origin}" @pointerdown.capture="activity" @keydown.capture="activity" @beforeinput.capture="activity">
    <nav v-if="!props.copy" class="modes" aria-label="Вид операции">
      <button v-for="(name,k) in kinds" :key="k" :class="k" type="button" :aria-pressed="mode===k"
        :disabled="saving || (editing && k!==initial && (origin?.receiptPending || (cannotPair && (k==='transfer'||k==='exchange'))))" @click="switchKind(k)">
        <Icon :name="k"/>{{editing?(k==='exchange'?'Обмен':singular[k]):name}}
      </button>
    </nav>
    <form ref="form" autocomplete="off" @submit.prevent="submit()">
      <fieldset :disabled="saving" :style="split?{'--digits':digits+'ch'}:undefined" :class="{'long-amounts':split&&digits>9}">
        <p v-if="editing&&origin?.receiptPending" class="muted micro">Сменить вид можно после завершения разбора чека.</p>
        <p v-else-if="cannotPair" class="muted micro">Для перевода или обмена нужна одна позиция. При смене расхода на доход и обратно сохранятся все позиции.</p>
        <p v-if="changing" class="muted micro" role="status">
          {{singular[initial]}} → {{singular[mode]}}.
          <template v-if="mode==='transfer'&&(!first.account||!d.dest)">Выбери счёт {{!first.account?'списания':'зачисления'}}.</template>
          <template v-else-if="mode==='exchange'&&initial==='transfer'">Для обеих сторон выбран счёт списания.</template>
          <template v-else-if="wasPair&&!paired">Останется {{mode==='expense'?'списание':'зачисление'}}. Комментарии и теги обеих сторон объединены.</template>
          <template v-if="wasPair&&mode==='expense'&&d.parts.some(p=>p.old?.kind==='expense')">Комиссия сохранена отдельной позицией.</template>
        </p>
        <div class="between form-date">
          <template v-if="dateText===null">
            <DateNav v-model="chosen" :off-time="offTime" @now="goNow()"/>
            <label class="clock" :class="{pinned:!origin && manualTime && offTime}" :title="commonTime===undefined?'Разное время позиций':zone">
              <Icon name="time" :size="16"/>
              <input type="time" v-model="time" :step="time.length>5?1:60" :aria-label="split?'Время для всех':'Время'" :required="commonTime!==undefined" @input="manualTime=true">
            </label>
          </template>
          <input v-else ref="dateInput" v-model="dateText" class="date-text" aria-label="Дата и время операции"
            :aria-invalid="!!dateError" :aria-describedby="dateError?dateErrorId:undefined" :title="zone"
            placeholder="ЧЧ:ММ:СС ДД.ММ.ГГГГ" spellcheck="false" enterkeyhint="done" @input="dateError=''"
            @keydown.enter.stop.prevent="!$event.isComposing && applyDate()" @keydown.esc.stop.prevent="closeDate">
          <button type="button" class="iconbtn date-toggle" :aria-label="dateAction" :title="dateAction"
            @click="dateText===null?editDate():applyDate()"><Icon :name="dateText===null?'edit':'check'" :size="16"/></button>
        </div>
        <p v-if="dateError" :id="dateErrorId" class="warn" role="alert">{{dateError}}</p>
        <div v-if="split" class="pick-row with-article common-fields">
          <div class="field"><span>Счёт для всех</span>
            <Picker label="Счёт для всех" glyph="wallet" :options="accounts" create="account" :model-value="commonAccount"
              placeholder="Разные счета" @pick="setAll('account',$event)"/>
          </div>
          <div class="field"><span>{{article}} для всех</span>
            <Picker :label="article+' для всех'" glyph="catalog" :options="refs" :create="refKind(mode)" :model-value="commonRef"
              :placeholder="mode==='income'?'Разные источники':'Разные категории'" @pick="setAll('ref',$event)"/>
          </div>
          <AccountShortcuts v-if="prefs.showAccountShortcuts" :account="commonAccount||''" label="Избранные счета для всех позиций" @pick="setAll('account',$event)"/>
        </div>
        <div v-for="(p,i) of d.parts" :key="p.old?.id??i" class="part" :class="{divided:split}"
          :role="split?'group':undefined" :aria-label="split?'Позиция '+(i+1):undefined">
          <div class="amount-group" :class="{dual:d.convert}">
            <div class="amount-shell">
              <span v-if="d.convert" class="caption"><Icon class="amount-kind" :class="mode" :name="mode" :size="17"/>{{mode==='exchange'?'Продали':'Списать'}}</span>
              <div class="flex">
                <Icon v-if="!split&&!d.convert" class="amount-kind" :class="mode" :name="mode" :size="24"/>
                <input class="amount-input" v-model="p.n" :aria-label="i?'Сумма позиции '+(i+1):'Сумма'" inputmode="decimal" placeholder="0,00" maxlength="100" required @keydown="amountKey">
                <button v-if="!split && !d.convert" class="iconbtn" title="Калькулятор" aria-label="Калькулятор" type="button" @click="calc=!calc"><Icon name="cal" :size="19"/></button>
                <Picker v-model="p.asset" label="Валюта" :options="unitOptions" create="asset" :preferred="[mainAsset,preferred(p.account)]" @pick="p.manual=true" small/>
              </div>
            </div>
            <template v-if="d.convert">
              <Icon name="next" class="muted"/>
              <div class="amount-shell">
                <span class="caption">{{mode==='exchange'?'Купили':'Зачислить'}}</span>
                <div class="flex">
                  <input class="amount-input received" aria-label="Сумма зачисления" v-model="d.received" inputmode="decimal" required placeholder="0,00" maxlength="100">
                  <Picker v-model="d.second" label="Валюта зачисления" :options="unitOptions" create="asset" small/>
                </div>
              </div>
            </template>
          </div>
          <div class="between" v-if="d.convert && (parity||rate)"><span class="muted micro">{{rate}}</span>
            <button v-if="parity" type="button" class="link" @click="d.received=parity">Подставить 1:1</button></div>
          <div v-if="calc && !split && !d.convert" class="calc">
            <button type="button" class="soft" v-for="key in ['+','-','×','÷']" :key="key" @click="p.n+=key;focus()">{{key}}</button>
            <button type="button" class="soft" @click="p.n='';focus()">Сбросить</button>
            <button type="button" class="soft" @click="calcNow">=</button>
          </div>
          <TagInput :model-value="p.note" @update:model-value="changeNote(p,$event)" @change="changeNote(p,p.note,true)" :label="split?'Название или комментарий':'Комментарий'" quick @confirm="submit()"/>
          <template v-if="split">
            <LineTags icon v-model:note="p.note" v-model:manual="p.tags" :caption="'Теги позиции '+(i+1)"/>
            <div class="part-actions flex">
              <button v-if="commonRef||commonAccount||commonTime!==undefined" class="iconbtn" type="button"
                :aria-label="'Настройки позиции '+(i+1)" :title="'Счёт, '+article.toLowerCase()+' и время позиции'" :aria-expanded="expanded===p"
                @click="expanded=expanded===p?undefined:p"><Icon name="filter" :size="16"/></button>
              <button class="iconbtn" type="button" :aria-label="'Убрать позицию '+(i+1)" title="Убрать позицию" @click="removePart(i)"><Icon name="close"/></button>
            </div>
            <div class="part-fields flex wrap">
              <Picker v-if="!commonAccount||expanded===p" label="Счёт" :model-value="p.account" glyph="wallet" :options="accounts" create="account" @pick="pickAccount(p,$event)" small/>
              <Picker v-if="!commonRef||expanded===p" :label="article" glyph="catalog" v-model="p.ref" :options="refs" :create="refKind(mode)" small/>
              <label v-if="commonTime===undefined||expanded===p||p.date" class="clock" :title="zone">
                <Icon name="time" :size="15"/><span v-if="p.date">{{iso(p.date)}}</span>
                <input type="time" :value="clockOf(p)" :step="clockOf(p).length>5?1:60" :aria-label="'Время позиции '+(i+1)" :disabled="dateText!==null"
                  required @input="changeClock(p,($event.target as HTMLInputElement).value)">
              </label>
              <small v-if="differentAuthors&&author(p)" class="inline"><Icon name="person" :size="15"/>{{label(author(p))}}</small>
            </div>
          </template>
          <div v-else class="pick-row" :class="{betweenAccounts:mode==='transfer','with-article':!paired}">
            <div class="field"><span>{{mode==='income'?'На счёт':mode==='exchange'?'Счёт обмена':'Со счёта'}}</span>
              <Picker label="Счёт" :model-value="p.account" glyph="wallet" :options="accounts" create="account" @pick="pickAccount(p,$event)" :quick-submit="!paired" @confirm="submit()"/>
            </div>
            <div v-if="!paired" class="field"><span>{{article}}</span>
              <Picker :label="article" glyph="catalog" v-model="p.ref" :options="refs" :create="refKind(mode)" quick-submit @confirm="submit()"/>
            </div>
            <template v-if="mode==='transfer'">
              <button type="button" class="swap iconbtn" title="Поменять счета местами" aria-label="Поменять счета местами" @click="swap" :disabled="d.convert && d.hasFee && !!d.commission.n"><Icon name="transfer"/></button>
              <div class="field"><span>На счёт</span>
                <Picker label="Счёт зачисления" v-model="d.dest" glyph="wallet" :options="accounts" create="account" @pick="p.picked=true"/>
              </div>
            </template>
            <template v-if="prefs.showAccountShortcuts">
              <AccountShortcuts :account="p.account" :other="mode==='transfer'?d.dest:undefined" :label="mode==='transfer'?'Избранные счета списания':'Избранные счета'" @pick="pickAccount(p,$event)"/>
              <AccountShortcuts v-if="mode==='transfer'" :account="d.dest" :other="p.account" label="Избранные счета зачисления" @pick="d.dest=$event;p.picked=true"/>
            </template>
          </div>
        </div>
        <div v-if="d.related.length" class="flex wrap related-chips">
          <button v-for="(r,i) in d.related" :key="r.links.web" type="button" class="chip"
            :aria-label="'Убрать связь с операцией «'+(r.article||singular[r.kind])+'» · '+r.budgetName" @click="unlink(i)">
            <Icon name="link" :size="14"/>
            <span>{{r.budgetName}} · {{r.article||singular[r.kind]}} · {{formatDay(r.when)}} в {{r.when.slice(11,16)}}</span>
            <Money v-if="r.minor!==null" :n="r.minor" :asset="r.asset" signed/><Icon name="close" :size="14"/>
          </button>
        </div>
        <WebLinks v-if="d.externalLinks.length" draft :links="d.externalLinks" :rename="rename" @remove="d.externalLinks.splice($event,1)"/>
        <div class="flex wrap extras">
          <LineTags v-if="!split" v-model:note="first.note" v-model:manual="first.tags" caption="Теги операции"/>
          <button v-if="mode==='expense' || split" type="button" class="link muted" :disabled="d.parts.length>=partLimit" @click="addPart"><Icon name="split" :size="16"/>{{split?'Ещё позиция':'Разбить'}}</button>
          <button v-if="mode==='expense'&&!split&&!origin" type="button" class="link muted" @click="attach"><Icon name="sheet" :size="16"/>Чек</button>
          <label v-if="paired" class="link muted"><input type="checkbox" v-model="d.hasFee" @change="d.hasFee && focus('.fee input')">Комиссия</label>
          <label v-if="mode==='transfer'" class="link muted"><input type="checkbox" v-model="d.convert" @change="toggleConvert">Другая валюта</label>
        </div>
        <div v-if="split" class="totalsRow">
          <span>Итого</span>
          <span class="split-values"><Money v-for="(n,c) in splitTotals" :key="c" :n="n" :asset="String(c)"/></span>
        </div>
        <div v-if="remainder" class="flex wrap remainder">
          <template v-if="remainder.n">
            {{remainder.n>0n?'Осталось распределить':'Сверх прежней суммы'}}
            <Money :n="remainder.n" :asset="remainder.asset" absolute/>
            <button v-if="remainder.blank" type="button" class="link"
              @click="remainder.blank.n=decimal(remainder.n,units[remainder.asset].scale)">Заполнить</button>
          </template>
          <span class="mint inline" v-else><Icon name="check" :size="15"/>Сумма совпадает</span>
        </div>
        <div v-if="d.hasFee" class="fee">
          <div class="flex">
            <input type="text" inputmode="decimal" required v-model="d.commission.n" maxlength="100" placeholder="Сумма комиссии" aria-label="Комиссия">
            <Picker :model-value="fee.asset" @pick="d.commission.asset=$event" :options="unitOptions" create="asset" label="Валюта комиссии" small
              :preferred="[mainAsset,first.asset,d.convert?d.second:'',preferred(fee.account)]"/>
          </div>
          <div class="pick-row">
            <div class="field"><span>Списать комиссию с</span><Picker label="Счёт комиссии" :model-value="fee.account" @pick="d.commission.account=$event" :options="accounts" create="account"/></div>
            <div class="field"><span>Категория комиссии</span><Picker label="Категория комиссии" placeholder="Выбрать категорию" :model-value="fee.ref" @pick="pickFeeCategory" :options="list('category')" create="category"/></div>
          </div>
          <div class="fee-note">
            <TagInput :model-value="d.commission.note" @update:model-value="changeNote(d.commission,$event)" @change="changeNote(d.commission,d.commission.note,true)" label="Комментарий к комиссии" quick @confirm="submit()"/>
            <LineTags icon v-model:note="d.commission.note" v-model:manual="d.commission.tags" caption="Теги комиссии"/>
          </div>
        </div>
        <label v-if="lostFee" class="warn">
          <span><input type="checkbox" required v-model="dropFee">
            Убрать комиссию <Money :n="lostFee.minor" :asset="lostFee.asset" absolute/> из операции. В доходе её сохранить нельзя.</span>
        </label>
        <div v-if="error||prepared?.problem||warning" class="warn" role="alert">
          <span v-if="warning?.account">{{warning.text}} <button type="button" class="unlock" aria-haspopup="dialog" @click="emit('reconcile',warning.account)">сними блокировку</button>.</span>
          <template v-else>
            {{error||prepared?.problem||warning?.text}}
            <button v-if="exception&&prepared?.lines" class="soft" type="button" @click="submit(true)">Разрешить один раз</button>
            <button v-for="(offset,i) in prepared?.offsets||offsets" :key="offset" class="soft" type="button" @click="chooseOffset(i)">UTC{{offset}}</button>
          </template>
        </div>
        <button class="primary create" type="submit" :disabled="!prepared?.lines"><Icon :name="editing?'check':'add'" :size="19"/>{{saving?'Сохраняю…':labelSave}}<Icon name="enter" :size="16"/></button>
      </fieldset>
    </form>
    <ReceiptUpload v-if="upload" :line="purchase" :related="related" :external-links="d.externalLinks" :from-account="first.account" @close="upload=false" @added="attached"/>
  </section>
</template>
