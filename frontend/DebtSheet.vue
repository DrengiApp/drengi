<script setup lang="ts">
import {computed,nextTick,onMounted,ref,watch} from 'vue'
import {initial,useView} from './navigation'
import {initialPeriod,followPeriod} from './periods'
import {api,cutLabel as cut,iso,requestKey,saveDownload,toast,viewToday as today,viewZone as zone,type Filters} from './model'
import {instants,localDate,offsetText,utc} from './dateTime'
import {amountUnit,refreshLinks,requestSync,type DebtLink,type Unit} from './debts'
import {useData} from './useData'
import DebtCurrencies from './DebtCurrencies.vue'
import DebtTimeline from './DebtTimeline.vue'
import Icon from './Icon.vue'
import Money from './Money.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const p=defineProps<{link:DebtLink;initial?:Partial<Filters>}>()
const emit=defineEmits<{disconnect:[]}>()
const cutLabel=(instant:string)=>cut(instant,zone.value)
const seed=p.initial?initial.value:{}
const f=ref<Filters>(initialPeriod(p.initial))
delete f.value.account
followPeriod(f)
const offset=ref(seed.offset||0),stamps=ref(!!seed.stamps),busy=ref(false),updating=ref(false),failure=ref('')
const modal=ref<''|'time'|'more'|'currencies'|'export'>('')
const day=ref(''),clock=ref(''),choice=ref<number>()
const through=ref(''),sheet=ref<HTMLElement>(),history=ref<HTMLElement>()
const wall=(instant:string)=>localDate(new Date(instant),zone.value)
const zulu=(stamp:number)=>new Date(stamp).toISOString().slice(0,19)+'Z'
const exact=computed(()=>day.value+' '+clock.value+(clock.value.length===5?':00':''))
const options=computed(()=>instants(exact.value,zone.value))
const chosen=computed(()=>options.value.length===1?options.value[0]:options.value.find(t=>t===choice.value))
const datesError=computed(()=>!f.value.from||!f.value.to||f.value.from>f.value.to?'Проверь границы периода.':'')
const end=(d:string)=>{
  const last=instants(d+' 23:59:59',zone.value).at(-1)
  return last?zulu(last):''
}
const periodEnd=computed(()=>f.value.to&&f.value.to<today.value?end(f.value.to):'')
watch([()=>f.value.to,zone],()=>{through.value=periodEnd.value},{immediate:true,flush:'sync'})
if(seed.through)through.value=seed.through==='now'?'':seed.through
useView(()=>({filters:{...f.value,account:p.link.account},through:through.value===periodEnd.value?undefined:through.value||'now',
  stamps:stamps.value,offset:offset.value}))
watch([f,zone],()=>offset.value=0,{deep:true})
const balancesOnly=computed(()=>p.link.scope==='balances')
const query=()=>balancesOnly.value?{account:p.link.account,link:p.link.id}:datesError.value?null:{account:p.link.account,link:p.link.id,from:f.value.from,to:f.value.to,asc:f.value.asc,through:through.value||undefined,offset:offset.value}
const {data,loading,error,refresh}=useData('debtView',query,65)
const view=computed(()=>data.value?.equal==null?undefined:data.value)
const statement=computed(()=>view.value&&'rows' in view.value?view.value:undefined)
const confirmed=computed(()=>view.value?.marks.some(m=>m.side==='own'&&!m.previous&&m.through===view.value?.through&&!m.changed))
const unmatched=computed(()=>view.value?.balances.filter(b=>!b.own||!b.peer).map(b=>(b.own||b.peer)!.code)||[])
const proposed=computed(()=>{
  const mapping=view.value?.mapping
  return mapping?.proposals.some(pair=>!mapping.pairs.some(p=>p.own===pair.peer&&p.peer===pair.own))
})
const saving=requestKey()
const formats={xlsx:'Excel',ods:'ODS',csv:'CSV'}
const format=ref<keyof typeof formats>('xlsx')
const momentTitle=computed(()=>through.value?cutLabel(through.value):'Сейчас')
const age=computed(()=>{
  if(!p.link.checked)return ''
  const minutes=Math.max(0,Math.floor((Date.now()-Date.parse(p.link.checked))/60000))
  if(minutes===0)return 'Обновлено только что'
  if(minutes<60)return 'Обновлено '+minutes+' мин назад'
  return 'Обновлено '+cutLabel(p.link.checked)
})
const number=(unit:Unit|null,scale:number)=>amountUnit(unit||{code:'',scale},'')
const tick=()=>nextTick(()=>sheet.value?.scrollIntoView({block:'start'}))
function select(instant:string){
  if(instant){
    const d=wall(instant).slice(0,10)
    if(d<f.value.from||d>f.value.to)f.value={from:d,to:d}
  }
  through.value=instant
  modal.value=''
  failure.value=''
  void tick()
}
function pickTime(){
  const instant=through.value||view.value?.through||zulu(Date.now()),local=wall(instant)
  day.value=local.slice(0,10)
  clock.value=through.value?local.slice(11):'23:59:59'
  choice.value=Date.parse(instant)
  modal.value='time'
}
function showDay(instant:string|null){
  const keep=through.value
  const date=instant?wall(instant).slice(0,10):'1900-01-01'
  f.value={from:date,to:instant?date:f.value.to,asc:true}
  through.value=keep
  offset.value=0
  stamps.value=false
  nextTick(()=>history.value?.scrollIntoView({block:'start'}))
}
async function update(){
  if(updating.value)return
  updating.value=true
  failure.value=''
  try{await requestSync(p.link);refresh()}
  catch(e){failure.value=(e as Error).message}
  finally{updating.value=false}
}
onMounted(()=>{if(p.link.origin&&!p.link.busy)void update()})
watch(()=>p.link,(link,previous)=>{
  if(!link.origin||link.checked!==previous.checked||link.pendingMark!==previous.pendingMark||previous.busy&&!link.busy)refresh()
})
async function confirmBalance(){
  const v=view.value
  if(!v?.quote||busy.value||loading.value||p.link.pendingMark||confirmed.value)return
  busy.value=true
  failure.value=''
  try{
    await api('debtChange',saving({action:'stamp',account:p.link.account,link:p.link.id,through:v.through,quote:v.quote}))
    if(!p.link.origin)toast('Остатки подтверждены')
    stamps.value=true
    await refreshLinks()
    refresh()
  }catch(e){failure.value=(e as Error).message;refresh()}
  finally{busy.value=false}
}
async function download(){
  if(busy.value||!statement.value)return
  busy.value=true
  failure.value=''
  try{
    const file=await api('exportTable',{...query(),view:'peer',format:format.value,snapshot:statement.value.snapshot})
    saveDownload(file)
    modal.value=''
  }catch(e){failure.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div ref="sheet" class="debt-sheet" :aria-busy="loading">
    <div class="between wrap debt-toolbar">
      <div v-if="balancesOnly" class="inline wrap">
        <span>Только остатки</span>
        <small v-if="view">на {{cutLabel(view.through)}} · {{zone}}</small>
      </div>
      <div v-else class="inline wrap">
        <button class="link" @click="pickTime"><Icon name="calendar" :size="16"/>{{momentTitle}}</button>
        <button v-if="through" class="link muted" @click="select('')">Сейчас</button>
        <small v-if="through">{{zone}}</small>
      </div>
      <div class="inline wrap">
        <small v-if="age" :class="{incomplete:link.stale}" :title="cutLabel(link.checked!)">{{age}}{{link.stale?' · больше часа назад':''}}</small>
        <button class="iconbtn" :class="{spinning:link.busy||updating}" :disabled="link.busy||updating" title="Обновить" aria-label="Обновить взаиморасчёты" @click="update">
          <Icon name="refresh" :size="17"/>
        </button>
        <button class="link muted" aria-haspopup="dialog" @click="modal='more'">Ещё<Icon name="down" :size="14"/></button>
      </div>
    </div>
    <Notice :error="datesError||error||failure||link.issue||link.markIssue||''"/>
    <p v-if="data?.equal===null" class="muted">Ожидаем встречные данные</p>
    <template v-if="view">
      <table class="debt-matrix">
        <thead><tr><th>Валюта</th><th>У нас</th><th>У них</th><th>Разница</th></tr></thead>
        <tbody>
          <tr v-for="b in view.balances" :key="b.own?'a'+b.own.key:'b'+b.peer!.key">
            <th scope="row"><bdi :title="(b.own||b.peer)!.name">{{(b.own||b.peer)!.code}}</bdi>
              <small v-if="b.own&&b.peer&&(b.manual||b.own.code!==b.peer.code)"> = <bdi>{{b.peer.code}}</bdi>{{b.manual?' · вручную':''}}</small>
            </th>
            <td><Money :asset="number(b.own,b.scale)" :n="b.ownMinor" signed/></td>
            <td><Money :asset="number(b.peer,b.scale)" :n="b.peerMinor" signed/></td>
            <td :class="{incomplete:b.difference!=='0'}">
              <Money v-if="b.difference!=='0'" :asset="number(null,b.scale)" :n="b.difference" signed/>
              <span v-else class="muted">0</span>
            </td>
          </tr>
          <tr v-if="!view.balances.length"><td colspan="4">Оба остатка нулевые</td></tr>
        </tbody>
      </table>
      <div class="between wrap debt-key">
        <small>Плюс — нам должны, минус — мы должны</small>
        <button v-if="proposed" class="link incomplete" @click="modal='currencies'">
          Предложены пары валют<Icon name="next" :size="14"/>
        </button>
        <button v-else-if="unmatched.length" class="link incomplete" @click="modal='currencies'">
          Без пары · {{unmatched.join(', ')}}<Icon name="next" :size="14"/>
        </button>
      </div>
      <div class="between wrap debt-verdict">
        <span v-if="view.equal" class="inline mint"><Icon name="check" :size="17"/>Остатки совпадают</span>
        <span v-else-if="balancesOnly" class="incomplete">Остатки расходятся</span>
        <button v-else class="link incomplete" @click="showDay(view.since)">
          {{view.since?'Расхождение с '+cutLabel(view.since):'Разные начальные остатки'}}<Icon name="next" :size="14"/>
        </button>
        <button v-if="view.equal&&!balancesOnly" class="primary" :disabled="!view.quote||busy||loading||link.pendingMark||confirmed" @click="confirmBalance">
          {{link.pendingMark?'Проверяем…':confirmed?'Подтверждено':!view.quote?'Будущий остаток':'Всё верно'}}
        </button>
      </div>
    </template>
    <div v-if="!balancesOnly" ref="history" class="segment flex wrap debt-tabs">
      <button :aria-pressed="!stamps" @click="stamps=false">Движения</button>
      <button :aria-pressed="stamps" @click="stamps=true">Подтверждения{{view?.marks.length?' · '+view.marks.length:''}}</button>
    </div>
    <DebtTimeline v-if="!balancesOnly&&!stamps" v-model="f" v-model:offset="offset" :view="statement" :selected="through"
      @at="select" @download="failure='';modal='export'"/>
    <div v-else-if="view&&!balancesOnly" class="debt-marks">
      <p v-if="!view.marks.length&&!link.pendingMark" class="empty">Подтверждений пока нет</p>
      <article v-for="(m,i) in view.marks" :key="i">
        <div class="between wrap">
          <button class="link" @click="select(m.through)">На {{cutLabel(m.through)}}<Icon name="next" :size="14"/></button>
          <small>{{m.side==='own'?'Мы подтвердили':'Другая сторона подтвердила'}} · {{cutLabel(m.at)}}{{m.previous?' · прежняя связь':''}}</small>
        </div>
        <div v-for="(list,k) in (m.changed?[m.amounts,m.own!,m.peer!]:[m.amounts])" :key="k" class="inline wrap mark-line">
          <small v-if="m.changed">{{['Было','Теперь у нас','Теперь у них'][k]}}</small>
          <Money v-for="a in list" :key="a.key" :n="a.minor" :asset="amountUnit(a)" signed/>
          <span v-if="!list.length">0</span>
        </div>
      </article>
    </div>
    <Modal v-if="modal==='time'" title="Остатки на момент" @close="modal=''">
      <form class="stack" @submit.prevent="chosen!==undefined&&select(zulu(chosen))">
        <div class="flex wrap debt-time">
          <label class="field">Дата<input type="date" v-model="day" required min="1900-01-01" max="2100-12-31" @input="choice=undefined"></label>
          <label class="field">Время<input type="time" v-model="clock" required step="1" @input="choice=undefined"></label>
        </div>
        <div class="between wrap"><small>{{zone}}</small><button type="button" class="link" @click="clock='23:59:59'">На конец дня</button></div>
        <div class="radio-options" v-if="options.length>1">
          <label v-for="t in options" :key="t"><input type="radio" v-model="choice" :value="t">UTC{{offsetText((utc(exact)-t)/1000)}}</label>
        </div>
        <small v-if="day&&clock&&!options.length" class="negative">При переводе часов такого времени нет.</small>
        <button class="primary" :disabled="chosen===undefined">Показать остатки</button>
      </form>
    </Modal>
    <Modal v-if="modal==='more'" title="Взаиморасчёты" @close="modal=''">
      <div class="stack">
        <small>{{link.origin||'Одна установка'}} · Протокол {{link.protocol}} · {{balancesOnly?'Только остатки':link.notes?'С примечаниями':'Без примечаний'}}</small>
        <button class="soft" :disabled="!view" @click="modal='currencies'">Согласование валют</button>
        <button class="link negative" @click="modal='';emit('disconnect')">Разорвать связь</button>
      </div>
    </Modal>
    <DebtCurrencies v-if="modal==='currencies'&&view" :view="view" :link="link" @close="modal=''" @saved="modal='';refresh()"/>
    <Modal v-if="modal==='export'" title="Встречная выписка" :busy="busy" @close="modal=''">
      <form class="stack" @submit.prevent="download">
        <p>{{iso(f.from)}} — {{iso(f.to)}} · {{zone}}</p>
        <small>Только встречные движения и остатки. Плюс означает долг перед нами.</small>
        <div class="radio-options">
          <label v-for="(name,id) of formats" :key="id"><input type="radio" v-model="format" :value="id">{{name}}</label>
        </div>
        <Notice :error="failure"/>
        <button class="primary" :disabled="busy||loading||!view">Скачать {{formats[format]}}</button>
      </form>
    </Modal>
  </div>
</template>
