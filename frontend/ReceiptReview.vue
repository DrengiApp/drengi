<script setup lang="ts">
import {guard,details as operation,card} from './navigation'
import {computed,nextTick,onBeforeUnmount,onMounted,ref,shallowRef,useId,watch} from 'vue'
import {accounts,api,changes,Failure,iso,label,path,receiptCount,saveDownload,toast,unitOptions,units,zone,
  type ReceiptData,type ReceiptItem,type ReceiptReview} from './model'
import {instants,localDate} from './dateTime'
import {description,itemSource,missing,numberPattern,numberText,price,receiptIssue,showQuantity} from './receipt'
import {useData} from './useData'
import Modal from './Modal.vue'
import Icon from './Icon.vue'
import Money from './Money.vue'
import Picker from './Picker.vue'
import ReceiptPosition from './ReceiptPosition.vue'

const p=defineProps<{id:string;next:boolean}>()
const emit=defineEmits<{close:[];next:[];receipt:[id:string];open:[op:string]}>()
const id=useId(), review=shallowRef<ReceiptReview>(), data=ref<ReceiptData>(), newer=shallowRef<ReceiptReview>()
const row=computed(()=>review.value?.receipt), original=computed(()=>review.value?.original)
const completedElsewhere=computed(()=>newer.value?.receipt.completed)
const busy=ref(false),error=ref(''),warning=ref<HTMLElement>(),details=ref(false),only=ref(false),different=ref(false)
const ask=ref<'delete'|'leave'|'retry'|'replace'>(), edit=ref<number>()
const before=ref(''), dirty=computed(()=>data.value&&JSON.stringify(data.value)!==before.value)
const preset=ref<ReceiptItem>()
const file=shallowRef<File>(), picture=ref('')
const printed=ref(false)
const {data:response,error:printError}=useData('fiscalReceipt',()=>printed.value?{id:p.id}:null)
const fiscal=computed(()=>response.value?.document)
const foreign=computed(()=>!!data.value?.asset && units.value[data.value.asset]?.code!==data.value.currency)
const when=computed({
  get:()=>data.value?.when.replace(' ','T')||'',
  set:(v:string)=>{
    data.value!.when=v.replace('T',' ')+(v.length===16?':00':'')
    delete data.value!.fold
    delete data.value!.estimated
  }
})
const repeated=computed(()=>!!data.value&&!row.value?.op&&instants(data.value.when,data.value.zone).length===2)
const currency=computed({
  get:()=>data.value?.currency||'',
  set:(code:string)=>{
    const d=data.value!
    const auto=!d.asset||!row.value?.op&&units.value[d.asset]?.code===d.currency
    d.currency=code.toUpperCase().trim()
    const matches=unitOptions.value.filter(o=>!o.hidden&&o.code===d.currency)
    if(auto&&!row.value?.op)d.asset=matches.length===1?matches[0].id:''
  }
})
const items=computed(()=>(data.value?.items||[]).map((item,i)=>({
  item,i,source:itemSource(item),missing:missing(item),ai:!item.checked&&(item.ai||item.origin!==undefined)
})))
const pending=computed(()=>items.value.filter(r=>r.missing||r.ai))
const visible=computed(()=>only.value?pending.value:items.value)
const retryQr=computed(()=>row.value?.fiscal&&!row.value.evidence&&!row.value.completed&&!row.value.pending
  &&!data.value?.duplicate&&!items.value.length)
const free=computed(()=>numberText(data.value?.total)==='0')
const method=(code:string)=>code==='CASH'?'Наличные':code==='CARD'?'Карта':code
const singlePayment=computed(()=>{
  const d=data.value
  const p=d?.payments?.[0]
  return p&&d?.payments?.length===1&&numberText(p.amount)===numberText(d.total)?method(p.method):''
})
const issue=computed(()=>!row.value?.completed&&data.value&&(!data.value.asset||!data.value.currency||!data.value.total
  ||!data.value.when||(repeated.value&&data.value.fold===undefined)||(!data.value.account&&!free.value)||(foreign.value&&!data.value.debit)))
const {data:preview,error:calculation,loading:calculating}=useData('previewReceipt',()=>{
  const d=data.value
  if(!d||row.value?.completed||row.value?.pending||!d.total||!d.asset||!d.currency||foreign.value&&!d.debit
    ||!d.items.length||d.items.some(i=>!i.amount))return null
  const {zone,when,fold,currency,asset,total,discount,debit}=d
  return {data:{zone,when,fold,currency,asset,total,discount,debit,items:d.items.map(({amount,exclude})=>({amount,exclude}))}}
},350)
const matches=computed(()=>row.value?.op?[]:preview.value?.matches??review.value?.matches??[])
const sameDebit=computed(()=>original.value&&preview.value&&original.value.asset===data.value?.asset
  && original.value.minor==='-'+preview.value.debit)
watch(()=>matches.value.map(m=>m.op).join(','),()=>different.value=false)
function set(result:ReceiptReview){
  review.value=result
  data.value=structuredClone(result.receipt.data)
  receiptCount.value=result.count
  before.value=JSON.stringify(data.value)
  newer.value=undefined
  details.value=!!issue.value||!data.value.items.length
  if(result.receipt.completed||!data.value.items.length)only.value=false
  different.value=false
  error.value=''
}
function fail(message:string){
  error.value=message
  nextTick(()=>warning.value?.focus())
}
let timer=0, active=true, sequence=0
async function load(){
  clearTimeout(timer)
  const request=++sequence
  try{
    const result=await api('receipt',{id:p.id})
    if(!active||request!==sequence)return
    if(dirty.value){
      newer.value=result
      return
    }
    const posted=row.value?.op
    set(result)
    if(posted===null&&row.value?.op)changes.value++
    if(row.value?.pending)timer=window.setTimeout(load,3000)
  }catch(e){if(request===sequence)fail((e as Error).message)}
}
function leave(){
  if(dirty.value)ask.value='leave'
  else emit('close')
}
guard(()=>{
  if(busy.value)return false
  if(!dirty.value||card.value.op)return true
  leave()
  return false
})
function unload(e:BeforeUnloadEvent){
  if(dirty.value){e.preventDefault();e.returnValue=true}
}
onMounted(()=>{window.addEventListener('beforeunload',unload);load()})
onBeforeUnmount(()=>{active=false;clearTimeout(timer);window.removeEventListener('beforeunload',unload)})
function update(item?:ReceiptItem){
  const list=data.value!.items
  if(item)list[edit.value!]=item
  else list.splice(edit.value!,1)
  edit.value=preset.value=undefined
  if(!pending.value.length)only.value=false
  error.value=''
}
function single(){
  const d=data.value!
  preset.value={name:d.seller||'Покупка',amount:d.total,ref:original.value?.ref||''}
  edit.value=0
}
async function source(fileId:string){
  busy.value=true
  try{
    const original=await api('receiptFile',{id:fileId})
    if(original.type==='application/pdf')return saveDownload(original)
    const reader=new FileReader()
    reader.onload=()=>{picture.value=String(reader.result);file.value=original}
    reader.readAsDataURL(original)
  }catch(e){fail((e as Error).message)}
  finally{busy.value=false}
}
const moment=(v:string)=>localDate(new Date(v.replace(' ','T').replace(/([+-]\d\d)$/,'$1:00')),data.value!.zone)
function confirm(){
  if(issue.value){
    details.value=true
    return fail('Заполни время, сумму, валюту и счёт списания в данных покупки.')
  }
  if(matches.value.length&&!different.value)return fail('Есть похожая покупка. Выбери «Та же покупка» или «Другая покупка».')
  const first=pending.value.find(v=>v.missing)
  if(first){edit.value=first.i;return}
  if(calculation.value){details.value=true;return fail(calculation.value)}
  change('confirm')
}
async function change(action:'confirm'|'delete'|'draft'|'retry'|'link',op?:string,opVersion?:number){
  if(busy.value||!row.value)return
  const exit=ask.value==='leave'
  sequence++
  ask.value=undefined;busy.value=true;error.value=''
  clearTimeout(timer)
  try{
    const result=await api('changeReceipt',{id:p.id,version:row.value.revision,action,op,opVersion,
      data:action==='delete'||action==='retry'?undefined:data.value,different:different.value})
    changes.value++
    if('deleted' in result){receiptCount.value=result.count;toast('Чек удалён');emit('close');return}
    set(result)
    if(action==='confirm'){
      toast('Чек разобран')
      if(p.next)emit('next')
      else emit('close')
      return
    }
    if(action==='retry')timer=window.setTimeout(load,1500)
    if(action==='draft'&&exit)emit('close')
    if(action==='draft'&&!exit)toast('Черновик сохранён')
  }catch(e){
    fail((e as Error).message)
    if(e instanceof Failure&&e.status===409){
      try{
        const fresh=await api('receipt',{id:p.id})
        if(fresh.receipt.revision!==row.value.revision)newer.value=fresh
        else review.value=fresh
      }catch{/* Keep the draft and the original error. */}
    }
  }finally{busy.value=false}
}
</script>

<template>
  <Modal class="receipt-review" :title="row?.completed?'Чек':'Разбор чека'" wide :busy="busy" @close="leave">
    <p v-if="error" class="warn" role="alert" ref="warning" tabindex="-1">
      {{error}}
      <button v-if="!row" class="link" @click="load">Повторить</button>
    </p>
    <div v-if="newer" class="stack comparison">
      <strong>Данные в бюджете</strong>
      <span>{{newer.receipt.data.seller}} · {{newer.receipt.data.when}} · {{price(newer.receipt.data.total,newer.receipt.data.currency)}}</span>
      <small>{{newer.receipt.completed?'Чек уже разобран. ':''}}Твой вариант остался в форме.</small>
      <details>
        <summary>Сравнить позиции</summary>
        <p v-for="(v,i) in newer.receipt.data.items" :key="i">{{i+1}}. {{description(v)}} · {{label(v.ref)}} · {{price(v.amount,newer.receipt.data.currency)}}</p>
      </details>
      <button class="soft" @click="ask='replace'">Загрузить версию из бюджета</button>
    </div>
    <template v-if="row&&data">
      <div class="between headline">
        <div class="field">
          <h3>{{data.seller||(retryQr?'Чек по QR-коду':'Без названия')}}</h3>
          <small>{{label(row.buyer)}} · {{iso(data.when)}} {{data.when.slice(11,16)}}<template v-if="zone!==data.zone"> · {{data.zone}}</template></small>
          <small v-if="data.estimated&&!row.completed">Взято время отправки чека</small>
        </div>
        <strong v-if="data.total">{{price(data.total,data.currency)}}</strong>
      </div>
      <div class="between wrap">
        <a v-if="row.op" class="link" v-bind="operation({...card,op:row.op})">
          <Icon name="list" :size="16"/>Операция в журнале
          <Money v-if="original" :asset="original.asset" :n="original.minor"/>
        </a>
        <small v-else>{{row.completed?'Без списания':'Деньги пока не списаны'}}</small>
        <small v-if="data.account||singlePayment">{{[singlePayment,data.account&&path(data.account)].filter(Boolean).join(' · ')}}</small>
      </div>
      <div v-if="row.source||data.qr||row.files.length" class="flex wrap">
        <button v-if="row.evidence" class="chip" @click="printed=true"><Icon name="sheet"/>Чек продавца</button>
        <details v-if="row.source||data.qr" class="source">
          <summary class="micro">{{row.fiscal?'Данные QR-кода':'Исходный текст'}}</summary>
          <p v-if="data.qr" dir="auto">{{data.qr}}</p>
          <p v-if="row.source!==data.qr&&row.source" dir="auto">{{row.source}}</p>
        </details>
        <button v-for="f in row.files" :key="f.id" class="chip" :disabled="busy||!f.stored" @click="source(f.id)">
          <Icon :name="f.mime==='application/pdf'?'download':'eye'" :size="15"/>
          {{f.mime==='application/pdf'?'PDF':'Снимок'}} {{f.page}}{{f.stored?'':' · нет файла'}}
        </button>
      </div>
      <div v-if="row.issue||retryQr" class="warn">
        <span role="status"><template v-if="retryQr">QR-код прочитан. </template>{{receiptIssue(row.issue)||'Чек продавца не сохранён.'}}</span>
        <button v-if="retryQr" type="button" class="soft" :disabled="busy" @click="ask='retry'">Распознать заново</button>
      </div>
      <div v-if="row.pending" class="stack">
        <p class="inline muted" role="status"><Icon name="time"/>Чек в обработке. Можно закрыть и вернуться позже.</p>
        <button class="soft" :disabled="busy" @click="change('draft')">Перейти к ручному вводу</button>
      </div>
      <button v-else-if="data.duplicate" class="soft" @click="emit('receipt',data.duplicate)">Открыть первую копию</button>
      <template v-else>
        <p v-if="data.ai" class="inline ai micro">
          <Icon name="sparkle" :size="17"/>Распознал ИИ. {{data.calculated?'Итог рассчитан по товарам. ':''}}{{row.completed?'':'Сверь с оригиналом.'}}
        </p>
        <div v-if="data.payments?.length&&!singlePayment" class="flex wrap">
          <small v-for="(payment,i) in data.payments" :key="i">
            {{method(payment.method)}} · {{price(payment.amount,data.currency)}}
          </small>
        </div>
        <p v-if="(data.payments?.length||0)>1" class="warn">Оплата с нескольких счетов. Сохрани чек и внеси платежи вручную.</p>
        <template v-if="!row.completed">
          <p class="warn" v-if="data.unpaid">Возможно, счёт ещё не оплачен. Подтверди разбор только после оплаты.</p>
          <button v-if="original&&original.version!==row.op_version" class="soft" :disabled="busy"
            @click="change('link',row.op!,original.version)">Обновить привязку к расходу</button>
          <div class="comparison stack" v-if="matches.length">
            <h3>Одна покупка?</h3>
            <div v-for="m in matches" :key="m.op" class="between wrap">
              <button class="link" @click="emit('open',m.op)">{{iso(moment(m.moment))}} {{moment(m.moment).slice(11,16)}} · {{label(m.account)}} · {{m.note||'Расход'}}</button>
              <button v-if="!m.receipt&&m.lines===1" class="soft" :disabled="busy" @click="change('link',m.op,m.version)">Та же покупка</button>
              <small v-else>{{m.receipt?'Уже есть чек':'Группа расходов'}}</small>
            </div>
            <label class="inline"><input name="different" type="checkbox" v-model="different">Другая покупка</label>
          </div>
          <details class="purchase" :open="details" @toggle="details=($event.target as HTMLDetailsElement).open">
            <summary>{{issue?'Заполни данные покупки':'Данные покупки и скидка'}}</summary>
            <form class="purchase-grid" aria-label="Данные покупки" autocomplete="off" method="post" @submit.prevent>
              <div class="field">
                <label :for="id+'-seller'">Продавец</label>
                <input :id="id+'-seller'" v-model="data.seller" name="seller" maxlength="500" dir="auto">
              </div>
              <div class="field">
                <label :for="id+'-date'">Дата и время · {{data.zone}}</label>
                <input type="datetime-local" step="1" :id="id+'-date'" name="when" v-model="when" :readonly="!!row.op">
                <template v-if="repeated">
                  <label :for="id+'-fold'">Часы перевели назад</label>
                  <select :id="id+'-fold'" name="fold" v-model="data.fold">
                    <option :value="undefined" disabled>Уточни время</option>
                    <option :value="0">До перевода часов</option>
                    <option :value="1">После перевода часов</option>
                  </select>
                </template>
              </div>
              <div class="field">
                <label :for="id+'-total'">Итого по чеку</label>
                <input :id="id+'-total'" v-model="data.total" name="total" maxlength="40" :pattern="numberPattern" inputmode="decimal">
              </div>
              <div class="field">
                <label :for="id+'-currency'">Валюта чека</label>
                <input :id="id+'-currency'" v-model="currency" name="currency" :list="id+'-codes'" maxlength="32" placeholder="EUR" spellcheck="false">
                <datalist :id="id+'-codes'"><option v-for="c in unitOptions" :key="c.id" :value="c.code">{{c.name}}</option></datalist>
              </div>
              <div class="field">
                <span>Счёт списания</span>
                <Picker create="account" label="Счёт списания" :options="accounts" v-model="data.account" :disabled="!!row.op"/>
              </div>
              <div class="field">
                <span>Валюта списания</span>
                <Picker create="asset" label="Валюта списания" :options="unitOptions" v-model="data.asset" :disabled="!!row.op"/>
              </div>
              <div class="field" v-if="foreign">
                <label :for="id+'-debit'">Фактически списано, {{units[data.asset]?.code}}</label>
                <input :id="id+'-debit'" v-model="data.debit" name="debit" :readonly="!!row.op" maxlength="40" :pattern="numberPattern" inputmode="decimal">
              </div>
              <div class="field">
                <label :for="id+'-discount'">Общая скидка {{data.currency}}</label>
                <input :id="id+'-discount'" v-model="data.discount" name="discount" maxlength="40" :pattern="numberPattern" inputmode="decimal" placeholder="0">
              </div>
            </form>
            <small>Укажи общую скидку суммой, только если она ещё не учтена в товарах. Доли посчитаем по итоговой сумме.</small>
          </details>
        </template>
        <div class="between wrap" v-if="data.items.length||!row.completed">
          <h3>Товары</h3>
          <div class="segment flex" v-if="!row.completed&&data.items.length">
            <button type="button" :aria-pressed="!only" @click="only=false">Все {{items.length}}</button>
            <button type="button" :aria-pressed="only" @click="only=true">Проверить {{pending.length}}</button>
          </div>
        </div>
        <ol v-if="visible.length" class="positions" role="list">
          <li v-for="r in visible" :key="r.i">
            <button type="button" class="position" :disabled="row.completed||busy" @click="edit=r.i"
              :class="{missing:!row.completed&&r.missing,suggested:!row.completed&&!r.missing&&r.ai}">
              <span class="micro muted">{{r.i+1}}</span>
              <span class="field">
                <strong dir="auto">{{r.item.note||description(r.item)||'Без названия'}}</strong>
                <small v-if="r.item.name&&description(r.item)!==r.item.name" dir="auto">{{r.item.name}}</small>
                <small v-if="!row.completed&&r.missing" class="negative">{{r.missing}}</small>
                <small v-else>{{path(r.item.ref)}}</small>
                <small v-if="r.item.sourceLines&&!r.source.list">{{r.source.label}}</small>
                <small v-if="!row.completed&&r.ai" class="inline ai"><Icon name="sparkle" :size="14"/>{{r.item.ai?'Предложил ИИ':'Распознал ИИ'}}{{r.item.page?' · '+r.source.label:''}}</small>
                <small v-if="r.ai&&r.item.overlap&&!row.completed" class="negative">Возможный повтор на стыке</small>
                <small v-if="r.item.skip">Не запоминать</small>
              </span>
              <span class="field price">
                <strong v-if="numberText(r.item.amount)==='0'">Подарок</strong>
                <strong v-else-if="r.item.amount">{{price(r.item.amount,data.currency)}}</strong>
                <small v-if="showQuantity(r.item)">{{r.item.unit?'':'× '}}{{numberText(r.item.quantity)}} {{r.item.unit}}</small>
                <Money v-if="(foreign||Number(data.discount?.replace(',','.'))>0)&&
                    (r.item.minor||preview?.amounts[r.i])" :asset="data.asset" :n="r.item.minor||preview!.amounts[r.i]"/>
              </span>
              <Icon v-if="!row.completed" name="next" :size="16" class="muted"/>
            </button>
            <details v-if="r.source.list" class="source micro">
              <summary>{{r.source.label}}</summary>{{r.source.list}}
            </details>
          </li>
        </ol>
        <p v-else-if="only" class="muted micro">Нет спорных позиций. Подтверждение сохранит весь чек.</p>
        <small v-else-if="!row.completed">{{row.evidence?'В чеке продавца нет списка товаров.':'Список товаров пуст.'}} Добавь позиции вручную<template v-if="data.total"> или внеси итог одной строкой</template>.</small>
        <div v-if="!row.completed&&!data.fiscalItems" class="flex wrap">
          <button type="button" class="link" :disabled="busy" @click="edit=data.items.length"><Icon name="add" :size="17"/>Добавить позицию</button>
          <button type="button" v-if="!data.items.length&&data.total" class="soft" :disabled="busy" @click="single">Внести итог одной строкой</button>
        </div>
        <p v-if="calculation&&!calculating" class="warn">{{calculation}}</p>
        <div v-if="!row.completed&&!completedElsewhere" class="stack review-actions" :class="{fixed:!details&&items.length}">
          <div class="between wrap">
            <small v-if="sameDebit">Деньги уже списаны. Остаток не изменится.</small>
            <small v-else-if="row.op&&preview" class="negative">Сумма отличается от расхода</small>
            <small v-else-if="row.op">Расход уже в журнале</small>
            <small v-else>{{free?'Без списания':'К списанию'}}</small>
            <Money v-if="preview&&!sameDebit" :asset="data.asset" :n="preview.debit"/>
          </div>
          <div class="flex wrap">
            <button class="soft" type="button" :disabled="busy" @click="change('draft')">Сохранить черновик</button>
            <button class="primary" type="button" :disabled="busy||!items.length" @click="confirm">{{next?'Подтвердить и далее':'Подтвердить разбор'}}</button>
          </div>
        </div>
      </template>
      <div class="between wrap">
        <button type="button" v-if="!row.pending&&!row.completed&&!completedElsewhere&&!retryQr" class="link muted" :disabled="busy" @click="ask='retry'">Распознать заново</button>
        <button type="button" class="link negative" :disabled="busy" @click="ask='delete'">Удалить чек</button>
      </div>
      <ReceiptPosition v-if="edit!==undefined" :position="edit+1" :item="data.items[edit]||preset" :currency="data.currency"
        :fixed="!!data.fiscalItems" :seller="data.seller" :issuer="data.issuer" :discount="data.discount"
        @save="update" @remove="update()" @close="edit=preset=undefined"/>
    </template>
    <p v-else-if="!error" class="empty">Открываю чек…</p>
  </Modal>
  <Modal v-if="ask==='leave'" :title="completedElsewhere?'Выйти без сохранения?':'Сохранить черновик?'" @close="ask=undefined">
    <p v-if="completedElsewhere">Чек уже разобран. При выходе твои несохранённые правки пропадут. Чек в бюджете не изменится.</p>
    <template v-else>
      <p>Позиции сохранятся в очереди. Деньги и правила не изменятся.</p>
      <button class="primary" @click="change('draft')">Сохранить и выйти</button>
    </template>
    <button class="soft" @click="emit('close')">Выйти без сохранения</button>
  </Modal>
  <Modal v-if="ask==='replace'&&newer" title="Загрузить версию из бюджета?" @close="ask=undefined">
    <p>Несохранённые изменения формы будут потеряны.</p>
    <button class="primary" @click="set(newer);ask=undefined">Загрузить</button>
  </Modal>
  <Modal v-if="ask==='delete'" title="Удалить чек?" @close="ask=undefined">
    <p>Чек и его вложения будут удалены. Операция в журнале и сохранённые правила останутся.</p>
    <button class="danger" @click="change('delete')">Удалить чек</button>
  </Modal>
  <Modal v-if="ask==='retry'" title="Распознать чек заново?" @close="ask=undefined">
    <p>Новые данные могут заменить черновик. {{row?.op?'Привязанный расход останется в журнале. Повторного списания не будет.':'Для чека без расхода действуют настройки автоматического списания.'}}</p>
    <button class="primary" @click="change('retry')">Распознать заново</button>
  </Modal>
  <Modal v-if="printed" title="Чек продавца" wide @close="printed=false">
    <p v-if="printError" class="warn" role="alert">{{printError}}</p>
    <template v-else-if="fiscal">
      <div class="between headline">
        <h3 dir="auto">{{fiscal.seller||'Без названия'}}</h3>
        <strong>{{price(fiscal.total,fiscal.currency)}}</strong>
      </div>
      <small>{{iso(fiscal.instant)}} {{fiscal.instant.slice(11,19)}} · UTC{{fiscal.instant.slice(19)}}</small>
      <ol class="positions" role="list">
        <li class="position" v-for="(item,i) in fiscal.items" :key="i">
          <span class="micro muted">{{i+1}}</span>
          <span class="field">
            <strong dir="auto">{{item.name}}</strong>
            <small v-if="item.quantity">{{numberText(item.quantity)}} {{item.unit}}</small>
          </span>
          <strong class="price">{{price(item.amount,fiscal.currency)}}</strong>
        </li>
      </ol>
      <div class="between wrap" v-for="(payment,i) in fiscal.payments" :key="i">
        <small>{{method(payment.method)}}</small><strong>{{price(payment.amount,fiscal.currency)}}</strong>
      </div>
    </template>
    <p v-else role="status">Открываю исходный чек…</p>
  </Modal>
  <Modal v-if="file" title="Оригинал чека" wide @close="file=undefined;picture=''">
    <img class="original" :src="picture" alt="Чек">
    <button class="soft" @click="saveDownload(file)"><Icon name="download"/>Скачать снимок</button>
  </Modal>
</template>

<style scoped>
.headline h3 {color:var(--ink);font-size:1.28rem;overflow-wrap:anywhere}
.headline>strong {font-size:1.18rem;overflow-wrap:anywhere;text-align:right;flex:none;max-width:45%}
.source {max-width:100%;overflow-wrap:anywhere}
.source p {margin-top:8px;white-space:pre-wrap}
summary {color:var(--mint-text);padding-block:7px;min-height:32px;font-weight:550}
.comparison,.purchase {padding:8px 13px;border:1px solid var(--edge);background:var(--well);border-radius:11px;overflow-wrap:anywhere}
.comparison {padding-block:14px}
.purchase-grid {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px;margin:12px 0;align-items:end}
.purchase-grid input:user-invalid {border-color:var(--red)}
.positions {margin:0;padding:0;list-style:none}
.positions li {border-top:1px solid var(--rule)}
.position {display:grid;grid-template-columns:22px minmax(0,1fr) minmax(50px,28%) auto;align-items:center;width:100%;gap:8px;padding:13px 10px;overflow-wrap:anywhere;border-inline-start:3px solid transparent;line-height:1.35}
.position:disabled {opacity:1}
.position .field {gap:3px}
.position strong {color:var(--ink);font-size:1rem}
.price {text-align:right}
.price .money {white-space:normal;color:var(--mint-text)}
.position.missing {border-color:var(--red);background:color-mix(in srgb,var(--red) 6%,transparent)}
.ai {color:var(--lilac)}
.position.suggested {border-color:var(--lilac);background:color-mix(in srgb,var(--lilac) 6%,transparent)}
.review-actions {border-top:1px solid var(--edge);padding:10px 0;gap:8px;background:var(--surface)}
.review-actions button {flex:1 1 0;line-height:1.25;text-align:center}
@media (min-height:640px){
  .review-actions.fixed {position:sticky;bottom:0}
  .receipt-review {scroll-padding-bottom:136px}
}
.original {width:100%;height:auto}
@media (hover:hover){.position:not(:disabled):hover {background:var(--tint)}}
@media (max-width:540px){
  .purchase-grid {grid-template-columns:minmax(0,1fr)}
  .position {grid-template-columns:18px minmax(0,1fr) minmax(62px,32%);gap:5px;padding:12px 5px}
  .position>.icon {display:none}
  .headline {align-items:start}
  .review-actions button {padding-inline:7px;min-height:44px}
}
@media (pointer:coarse){button,summary {min-height:44px}}
</style>
