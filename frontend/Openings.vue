<script setup lang="ts">
import {computed,nextTick,ref,useId,watch} from 'vue'
import {allowed,api,bootstrap,changes,cutLabel,Failure,hidden,items,mainAsset,path,preferred,requestKey,
  toast,unitOptions,units,type Line} from './model'
import {amount,decimal} from './money'
import {useData} from './useData'
import {useCatalogRevision} from './catalog'
import {protect} from './navigation'
import History from './History.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'

const p=defineProps<{account:string}>()
const emit=defineEmits<{close:[];saved:[version:number,previous:number]}>()
type Row={key:number;old?:Line;asset:string;value:string;remove?:boolean;error?:string}
const {data,error,loading}=useData('openings',()=>({account:p.account}))
const rows=ref<Row[]>([]),revision=useCatalogRevision()
const busy=ref(false),problem=ref(''),exception=ref(false),reveal=ref(false)
const request=requestKey(),prefix=useId(),history=ref('')
const stale=computed(()=>revision.value!==data.value?.revision)
const missing=computed(()=>revision.value===undefined||rows.value.some(r=>!units.value[r.asset]))
const masked=computed(()=>hidden.value&&!reveal.value)
const used=computed(()=>new Set(rows.value.map(r=>r.asset)))
const options=(row?:Row)=>unitOptions.value.filter(u=>u.id===row?.asset||(!used.value.has(u.id)&&allowed(p.account,u.id)))
const available=computed(()=>options())
let key=0
function focus(row:Row){
  nextTick(()=>document.getElementById(prefix+'-amount-'+row.key)?.focus())
}
function add(){
  const list=available.value
  const favorite=preferred(p.account)||mainAsset.value
  const asset=(list.find(u=>u.id===favorite)||list.find(u=>!u.hidden)||list[0]).id
  const row={key:++key,asset,value:''}
  rows.value.push(row)
  focus(row)
}
watch(data,v=>{
  if(!v||revision.value!==undefined||v.rows.some(r=>!units.value[r.asset]))return
  revision.value=v.revision
  for(const old of v.rows){
    const unit=units.value[old.asset]
    rows.value.push({key:++key,old,asset:old.asset,
      value:(old.minor.startsWith('-')?'-':'')+decimal(old.minor,unit.scale)})
  }
  if(!v.through&&!rows.value.length&&available.value.length)add()
})
function sign(row:Row){
  const text=row.value.trim()
  row.value=/^[-−]/.test(text)?text.slice(1):'-'+text.replace(/^\+/,'')
  row.error=''
  focus(row)
}
function change(row:Row){
  const {old,asset}=row
  if(row.remove)return {id:old!.id,remove:true}
  const scale=units.value[asset].scale
  const text=row.value.trim()
  if(!/^[+−-]?[\d  \u202f]+([.,]\d+)?$/.test(text))throw Error('Введи сумму цифрами. Для долга можно поставить минус.')
  const minor=String(amount(text.replace(/^[+−-]/,''),scale,true)*(/^[-−]/.test(text)?-1n:1n))
  if(old&&old.asset===asset&&old.minor===minor)return
  return {id:old?.id,asset,scale,minor}
}
protect(()=>busy.value,()=>rows.value.some(r=>{
  if(!r.old)return !!r.value
  try{return !!change(r)}catch{return true}
}))
async function save(once=false){
  if(busy.value||loading.value||!data.value||stale.value||missing.value||data.value.through||masked.value)return
  exception.value=false
  problem.value=''
  const edits=[]
  for(const row of rows.value){
    try{
      const edit=change(row)
      if(edit)edits.push(edit)
    }catch(e){
      row.error=(e as Error).message
      focus(row)
      return
    }
  }
  if(!edits.length){problem.value='Начальные остатки не изменились.';return}
  const previous=data.value.revision
  busy.value=true
  try{
    const saved=await api('saveOpenings',request({account:p.account,revision:previous,rows:edits,once}))
    await bootstrap()
    changes.value++
    toast('Начальные остатки сохранены')
    emit('saved',saved.version,previous)
  }catch(e){
    problem.value=(e as Error).message
    exception.value=e instanceof Failure&&!!e.extras.allowOnce
  }finally{busy.value=false}
}
</script>
<template>
  <Modal title="Начальные остатки" :busy="busy" @close="emit('close')">
    <h3 class="inline"><Icon name="wallet"/>{{path(account)}}</h3>
    <Notice v-if="error" :error="error"/>
    <small v-else-if="!data">Загрузка…</small>
    <template v-else-if="data.through||masked">
      <div class="between wrap opening-summary" v-for="line in data.rows" :key="line.id">
        <span class="inline wrap"><small>{{units[line.asset]?.code}}</small><Money :n="line.minor" :asset="line.asset"/></span>
        <button class="link muted" aria-haspopup="dialog" :aria-label="'История остатка · '+units[line.asset]?.code"
          @click="history=line.op"><Icon name="history" :size="16"/>История</button>
      </div>
      <small v-if="!data.rows.length">Начальные остатки не заданы.</small>
      <p v-if="data.through" class="inline muted"><Icon name="lock"/>Счёт сверён по {{cutLabel(data.through)}}. Для правки сначала сними отсечку и сохрани настройки.</p>
      <button v-else class="soft" @click="reveal=true">Показать суммы для правки</button>
    </template>
    <Notice v-else-if="missing" error="Список валют изменился. Обнови страницу."/>
    <form v-else class="stack openings" method="post" autocomplete="off" aria-label="Начальные остатки"
      @submit.prevent="save()" @input="problem='';exception=false">
      <small>Суммы учитываются на любую дату. Кнопка ± меняет знак.</small>
      <fieldset class="opening" v-for="(row,i) of rows" :key="row.key" :disabled="busy">
        <legend>Остаток {{i+1}}</legend>
        <div v-if="row.remove" class="between wrap opening-summary">
          <span>Будет удалён <Money :n="row.old!.minor" :asset="row.old!.asset"/></span>
          <button type="button" class="link" @click="row.remove=false"><Icon name="undo"/>Вернуть</button>
        </div>
        <template v-else>
          <div class="opening-row">
            <div class="field">
              <label :for="prefix+'-amount-'+row.key">Сумма · {{units[row.asset].code}}</label>
              <div class="flex opening-amount">
                <button type="button" class="soft" :aria-label="'Сменить знак суммы '+(i+1)" @click="sign(row)">±</button>
                <input v-model="row.value" :id="prefix+'-amount-'+row.key" name="amount" inputmode="decimal" required maxlength="100"
                  placeholder="0" :aria-invalid="!!row.error" :aria-describedby="row.error?prefix+'-error-'+row.key:undefined" @input="row.error=''">
              </div>
            </div>
            <div class="field">
              <span>Валюта</span>
              <Picker create="asset" :asset-rules="items[p.account].allowed" v-model="row.asset" :options="options(row)" :label="'Валюта остатка '+(i+1)" @pick="row.error='';exception=false"/>
            </div>
            <button v-if="row.old" type="button" class="link muted" aria-haspopup="dialog" :aria-label="'История остатка · '+units[row.old.asset]?.code"
              @click="history=row.old.op"><Icon name="history" :size="16"/>История</button>
            <button type="button" class="link muted" :aria-label="'Убрать остаток '+(i+1)"
              @click="row.old?row.remove=true:rows.splice(i,1)"><Icon name="close"/>Убрать</button>
          </div>
          <small v-if="row.old&&row.old.asset!==row.asset">Сумма будет записана в {{units[row.asset].code}} без пересчёта.</small>
          <small v-if="row.old?.note" class="note">{{row.old.note}}</small>
          <p class="warn" v-if="row.error" :id="prefix+'-error-'+row.key">{{row.error}}</p>
        </template>
      </fieldset>
      <button v-if="available.length" type="button" class="link" :disabled="busy" @click="add"><Icon name="add"/>Добавить валюту</button>
      <small v-else-if="!rows.length">У счёта нет разрешённых валют. Проверь ограничения в настройках.</small>
      <Notice :error="stale?'Данные изменились. Открой начальные остатки заново.':problem"/>
      <button v-if="exception&&!stale" class="soft" type="button" :disabled="busy" @click="save(true)">Разрешить валюту один раз</button>
      <button type="submit" class="primary" :disabled="busy||loading||stale||!rows.length">Сохранить остатки</button>
    </form>
    <Modal v-if="history" title="История правок" wide @close="history=''">
      <History :op="history"/>
    </Modal>
  </Modal>
</template>
