<script setup lang="ts">
import {computed,nextTick,onBeforeUnmount,ref} from 'vue'
import {account,api,books,bookTint,bookUrl,currencyList,prefs,resourceLimit,savePreferences,state,useSession,type ResourceUsage} from './model'
import {extension} from './extension'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'
import Notice from './Notice.vue'
import BookId from './BookId.vue'

const p=defineProps<{draft?:boolean}>()
const emit=defineEmits<{close:[]}>()
const form=ref(false), busy=ref(false), error=ref(''), listError=ref('')
const name=ref(''), bookId=ref(''), profile=ref(''), main=ref('eur')
const created=ref('')
const quota=computed(()=>account.value?.bookQuota)
const full=computed(()=>quota.value && quota.value.used>=quota.value.limit)
const usage=ref<ResourceUsage[]>([])
function amount(value:number,unit?:'bytes'){
  return unit==='bytes'?(value/1_000_000).toLocaleString('ru',{maximumFractionDigits:6})+' МБ':value.toLocaleString('ru')
}
const choices=computed(()=>books.value.map(b=>({...b,tint:bookTint(b.book===state.value?.book.book?prefs.headerColor:b.headerColor)})))
const sortable=computed(()=>choices.value.length>1)
const savingOrder=ref(false), steps=ref(''), status=ref('')
const dragging=ref(-1), target=ref(-1)
let grab:{pointer:number;from:number;start:number;y:number;top:number;row:HTMLElement;list:HTMLElement;dialog:HTMLElement|null}|undefined
let frame=0, moved=false

async function move(from:number,to:number,control:EventTarget|null){
  const before=books.value
  if(grab||savingOrder.value||from===to||!before[from]||!before[to])return
  const row=(control as HTMLElement).closest('li')!
  const next=before.slice()
  next.splice(to,0,...next.splice(from,1))
  steps.value=listError.value=status.value=''
  savingOrder.value=true
  books.value=next
  nextTick(()=>{
    row.querySelector<HTMLButtonElement>('.grip')?.focus({preventScroll:true})
    row.scrollIntoView({block:'nearest'})
  })
  try{
    await api('moveBook',{previous:before.map(b=>b.book),from,to})
    status.value=before[from].name+' · '+(to+1)+' из '+before.length
  }catch(e){
    if(books.value===next){
      books.value=before
      await refresh()
      listError.value=(e as Error).message
    }
  }finally{savingOrder.value=false}
}
function begin(e:PointerEvent,from:number){
  if(!e.isPrimary||grab)return
  moved=false
  const handle=e.currentTarget as HTMLElement
  if(!sortable.value||savingOrder.value||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||
    (handle.tagName==='A'&&e.pointerType!=='mouse'))return
  const row=handle.parentElement!,list=row.parentElement!
  handle.setPointerCapture(e.pointerId)
  grab={pointer:e.pointerId,from,start:e.clientY,y:e.clientY,top:list.getBoundingClientRect().top,row,list,dialog:list.closest('dialog')}
  window.addEventListener('keydown',escape)
}
function track(e:PointerEvent){
  if(!grab||e.pointerId!==grab.pointer)return
  grab.y=e.clientY
  if(!moved){
    if(Math.abs(grab.y-grab.start)<9)return
    moved=true
    steps.value=''
    dragging.value=grab.from
    grab.list.style.setProperty('--travel',grab.row.offsetHeight+parseFloat(getComputedStyle(grab.list).rowGap)+'px')
  }
  cancelAnimationFrame(frame)
  draw()
}
function draw(){
  if(!grab)return
  const {row,list,start,top,from,y,dialog}=grab
  const area=dialog?.getBoundingClientRect()??{top:0,bottom:innerHeight,height:innerHeight}
  const bounds=list.getBoundingClientRect()
  const edge=Math.min(54,area.height/4)
  const speed=(bounds.top<area.top?Math.min(0,y-area.top-edge):0)+(bounds.bottom>area.bottom?Math.max(0,y-area.bottom+edge):0)
  if(speed){
    const scroller=dialog??window
    scroller.scrollBy(0,Math.sign(speed)*Math.min(14,Math.ceil(Math.abs(speed)/3)))
    frame=requestAnimationFrame(draw)
  }
  const dy=y-start+top-list.getBoundingClientRect().top
  const pos=Math.max(0,Math.min(row.offsetTop+dy,list.offsetHeight-row.offsetHeight))
  row.style.setProperty('--lift',(pos-row.offsetTop)+'px')
  // offsetTop stays fixed while the other rows slide out of the way.
  let to=from
  for(const [i,item] of Array.from(list.children as HTMLCollectionOf<HTMLElement>).entries()){
    const mid=item.offsetTop+item.offsetHeight/2
    if(i<from&&pos<mid){to=i;break}
    if(i>from&&pos+row.offsetHeight>mid)to=i
  }
  target.value=to
}
function end(e?:PointerEvent){
  if(!grab||e&&e.pointerId!==grab.pointer)return
  const {from,row}=grab
  cancelAnimationFrame(frame)
  window.removeEventListener('keydown',escape)
  grab=undefined
  if(moved&&e?.type==='pointerup')void move(from,target.value,row)
  dragging.value=target.value=-1
}
function escape(e:KeyboardEvent){
  if(e.key==='Escape'){e.preventDefault();moved=true;end();status.value='Перемещение отменено'}
}
onBeforeUnmount(()=>end())
function stopClick(e:MouseEvent){
  if(!moved||!e.detail)return
  moved=false
  e.preventDefault()
  e.stopPropagation()
}
function showSteps(e:Event,id=''){
  const row=(e.currentTarget as HTMLElement).closest('li')!
  steps.value=id
  nextTick(()=>row.querySelector<HTMLButtonElement>('button:not(:disabled)')?.focus({preventScroll:true}))
}
function open(){
  name.value=bookId.value=error.value=''
  form.value=true
}
async function refresh(){
  listError.value=''
  const current=books.value
  try{
    const info=await api('session')
    if(books.value!==current||(grab&&info.user))return
    useSession(info)
    if(info.user?.bookQuota&&state.value)usage.value=(await api('resourceUsage')).items
  }catch(e){listError.value=(e as Error).message}
}
void refresh()
async function choose(id:string,event?:MouseEvent){
  if(p.draft&&id!==state.value?.book.book)return
  event?.preventDefault()
  if(id===state.value?.book.book){emit('close');return}
  await savePreferences()
  location.assign(bookUrl(id))
}
async function save(){
  if(busy.value)return
  error.value='';busy.value=true
  try{
    const result=await api('createBook',{name:name.value,bookId:bookId.value,profile:profile.value,main:main.value})
    if(!p.draft){await choose(bookId.value||result.book);return}
    created.value=result.book;profile.value=''
    form.value=false;await refresh()
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div class="stack book-menu">
    <Notice :error="listError"/>
    <small v-if="draft">{{created?'Бюджет создан. ':''}}Другой бюджет откроется в новой вкладке. Черновик останется здесь.</small>
    <span class="sr-only" role="status">{{status}}</span>
    <TransitionGroup v-if="books.length" tag="ol" name="books" class="people-list book-list" role="list"
      :class="{sortable}" :aria-busy="savingOrder" @pointermove="track" @pointerup="end" @pointercancel="end" @lostpointercapture="end" @click.capture="stopClick">
      <li v-for="(b,i) in choices" :key="b.book" :class="{dragging:i===dragging,
        'shift-down':i>=target&&i<dragging,'shift-up':i<=target&&i>dragging}">
        <a class="between identity" :class="{colored:b.tint}" :style="b.tint" :href="bookUrl(b.book)" :aria-current="state?.book.book===b.book?'true':undefined"
          :draggable="!sortable" @pointerdown="begin($event,i)"
          :target="draft&&b.book!==state?.book.book?'_blank':undefined" rel="noopener"
          @click.exact="choose(b.book,$event)">
          <Icon name="wallet" class="book-icon" :size="20"/>
          <span><strong>{{b.name}}</strong><small>{{b.profile}} · {{b.admin?'Администратор':'Участник'}}<template v-if="quota?.owned.includes(b.book)"> · Свой бюджет</template></small></span>
          <Icon v-if="state?.book.book===b.book" name="check"/>
          <small v-else-if="created===b.book" class="mint">Создан</small>
          <Icon v-else name="next" :size="15"/>
        </a>
        <div v-if="steps===b.book" class="book-steps" @keydown.esc.prevent="showSteps($event)">
          <button class="iconbtn" type="button" :disabled="i===0" :aria-label="'Выше · '+b.name" @click="move(i,i-1,$event.currentTarget)"><Icon name="up"/></button>
          <button class="iconbtn" type="button" :disabled="i===choices.length-1" :aria-label="'Ниже · '+b.name" @click="move(i,i+1,$event.currentTarget)"><Icon name="down"/></button>
        </div>
        <button v-else-if="sortable" type="button" class="iconbtn grip" :aria-label="'Переместить бюджет · '+b.name"
          title="Перетащить или выбрать направление" @pointerdown="begin($event,i)" @click="showSteps($event,b.book)"
          @keydown.up.prevent="move(i,i-1,$event.currentTarget)" @keydown.down.prevent="move(i,i+1,$event.currentTarget)">
          <Icon name="grip"/>
        </button>
      </li>
    </TransitionGroup>
    <p v-else-if="account?.canCreateBook">Пока нет доступных бюджетов. Создай свой или открой ссылку с приглашением.</p>
    <p v-else>Пока нет доступных бюджетов. Открой ссылку с приглашением или попроси владельца установки разрешить создание бюджетов.</p>
    <div v-if="quota" class="quotas">
      <div class="between"><strong>{{quota.label}}</strong><strong>{{quota.used}} из {{quota.limit}}</strong></div>
      <small v-if="full">Все места заняты. По приглашению по-прежнему можно вступить в чужой бюджет.</small>
      <button v-if="full && state && extension && quota.help" class="link" @click="resourceLimit={resource:'books',message:quota.help}">Как освободить место</button>
      <details v-if="usage.length && state" :open="usage.some(row=>row.used>=row.limit*.8)">
        <summary>Лимиты бюджета «{{state.book.name}}»</summary>
        <div v-for="row in usage" :key="row.label" class="quota-item" :class="{near:row.used>=row.limit*.8}">
          <div class="between"><span>{{row.label}}</span><span>{{amount(row.used,row.unit)}} из {{amount(row.limit,row.unit)}}</span></div>
          <div class="track"><div :style="{width:Math.min(100,100*row.used/row.limit)+'%'}"/></div>
        </div>
      </details>
    </div>
    <button v-if="account?.canCreateBook" class="primary" :disabled="!!full" @click="open"><Icon name="add"/>Создать бюджет</button>
  </div>
  <Modal v-if="form && account?.canCreateBook" title="Новый бюджет" :busy="busy" @close="form=false">
    <form class="stack" method="post" @submit.prevent="save">
      <label class="field">Название бюджета
        <input name="budget" required maxlength="80" v-model="name" autocomplete="off" placeholder="Например, Семья">
      </label>
      <BookId v-model="bookId" :busy="busy"/>
      <label class="field">Моё имя в новом бюджете
        <input name="nickname" required maxlength="80" v-model="profile" autocomplete="nickname">
      </label>
      <div class="field">
        <span>Основная валюта</span>
        <Picker v-model="main" label="Основная валюта нового бюджета" :options="currencyList"/>
      </div>
      <small>В бюджете уже будут счета и категории. Можно сразу записать покупку или перенести данные из файла.</small>
      <Notice :error="error"/>
      <button type="submit" class="primary" :disabled="busy">{{draft?'Создать бюджет':'Создать и открыть'}}</button>
    </form>
  </Modal>
</template>
<style scoped>
.quotas {display:grid;gap:8px;padding:12px 14px;background:var(--layer);border-radius:12px}
.quotas summary {cursor:pointer}
.quotas .between {flex-wrap:wrap;gap:2px 8px}
.quota-item {margin-top:10px;font-size:.9rem}
.track {height:4px;border-radius:4px;overflow:hidden;margin-top:4px;background:var(--edge)}
.track div {height:100%;background:var(--mint)}
.near {color:var(--gold)}
.near .track div {background:currentColor}
</style>
