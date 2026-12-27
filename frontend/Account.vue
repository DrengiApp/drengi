<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {accounts,api,archivedBy,bootstrap,changes,clean,excludedFolder,iso,items,parentsFor,permits,placement,requestKey,state,timezones,toast,unitOptions,zone} from './model'
import {instants,localDate} from './dateTime'
import {useData} from './useData'
import Modal from './Modal.vue'
import CatalogActions from './CatalogActions.vue'
import IconGallery from './IconGallery.vue'
import Picker from './Picker.vue'
import Money from './Money.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'
import Openings from './Openings.vue'
import {linked} from './debts'
const p=defineProps<{account:string;date?:string}>()
const emit=defineEmits<{close:[];saved:[id:string];receipt:[id:string];settlements:[id:string]}>()
const a=items.value[p.account]
const name=ref(a.name)
const duplicate=computed(()=>{
  const key=clean(name.value)
  return !!key&&accounts.value.some(o=>o.id!==a.id&&clean(o.name)===key)
})
const initialParent=a.parent||(a.excluded?excludedFolder.id:'')
const parent=ref(initialParent), picture=ref(a.icon||''), hidden=ref(!!a.hidden)
const parents=computed(()=>parentsFor('account',a.debt,a))
const preferred=ref(a.preferred||''), description=ref(a.description||'')
const allowed=ref(a.allowed.slice()), reason=ref(''), busy=ref(false),error=ref('')
const showHidden=ref(false)
const openings=ref(false)
const eligible=computed(()=>unitOptions.value.filter(u=>permits(allowed.value,u.id)))
watch(eligible,options=>{
  if(preferred.value&&!options.some(u=>u.id===preferred.value))
    preferred.value=options.length===1?options[0].id:''
},{immediate:true})
const currencies=computed(()=>unitOptions.value.filter(u=>!u.hidden||showHidden.value||allowed.value.includes(u.id)))
const cutZone=ref(zone.value)
const at=(ms=Date.now())=>localDate(new Date(ms),cutZone.value)
const original=a.through?Date.parse(a.through):undefined
const cutDay=ref(a.through?at(original).slice(0,10):'')
const cutTime=ref(a.through?at(original).slice(11):'23:59:59')
const selected=ref<number>()
const choices=computed(()=>instants(cutDay.value+' '+(cutTime.value.length===5?cutTime.value+':00':cutTime.value),cutZone.value))
const moment=computed(()=>{
  const times=choices.value
  if(times.length===1)return times[0]
  return times.find(ms=>ms===(selected.value??original))
})
const through=computed(()=>moment.value===undefined?'':new Date(moment.value).toISOString().slice(0,19)+'Z')
const issue=computed(()=>{
  if(!cutDay.value)return ''
  if(!cutTime.value)return 'Укажи время сверки.'
  if(!choices.value.length)return 'При переводе часов такого времени нет. Выбери другое время.'
  if(moment.value===undefined)return 'Это время было дважды. Выбери смещение.'
  return moment.value>Date.now()&&moment.value!==original?'Нельзя закрыть будущие операции.':''
})
const offset=(ms:number)=>new Intl.DateTimeFormat('en',{timeZone:cutZone.value,timeZoneName:'longOffset'})
  .formatToParts(ms).find(p=>p.type==='timeZoneName')?.value
const suggested=computed(()=>p.date&&p.date<at().slice(0,10)?p.date:'')
function setCut(ms:number){
  const local=at(ms)
  cutDay.value=local.slice(0,10)
  cutTime.value=local.slice(11)
  selected.value=Math.floor(ms/1000)*1000
}
function setZone(id:string){
  const unchanged=!!a.through&&through.value===a.through
  cutZone.value=id
  if(unchanged)setCut(original!)
}
const reopening=computed(()=>!!a.through&&through.value<a.through)
const changed=computed(()=>name.value!==a.name || parent.value!==initialParent || picture.value!==(a.icon||'') || hidden.value!==!!a.hidden ||
  description.value!==(a.description||'') || through.value!==(a.through||'') ||
  preferred.value!==(a.preferred||'') || String(allowed.value)!==String(a.allowed))
const read=useData('balances',()=>issue.value?null:through.value?{through:through.value,account:p.account}:
  suggested.value?{day:suggested.value,zone:cutZone.value}:{through:new Date().toISOString().slice(0,19)+'Z'},100)
const totals=computed(()=>read.data.value?.balances.filter(r=>r.account===p.account && BigInt(r.minor)))
const receipts=computed(()=>read.data.value?.receipts||[])
const receiptTime=(moment:string)=>new Date(moment.replace(' ','T').replace(/([+-]\d\d)$/,'$1:00'))
  .toLocaleString('ru',{timeZone:cutZone.value,dateStyle:'short',timeStyle:'short'})
const request=requestKey()
const revision=ref<number>()
watch(read.data,value=>{if(value && revision.value===undefined)revision.value=value.revision})
const stale=computed(()=>!!read.data.value && revision.value!==read.data.value.revision)
function savedOpenings(version:number,previous:number){
  if(revision.value===previous)revision.value=version
  openings.value=false
}
async function submit(){
  if(!name.value||issue.value||!read.data.value||read.loading.value||busy.value||stale.value)return
  busy.value=true
  try {
    await api('settings',request({account:p.account,...placement(parent.value),icon:picture.value||null,hidden:hidden.value,
      name:name.value,description:description.value,allowed:allowed.value,preferred:preferred.value||null,
      through:through.value||null,revision:revision.value,reason:reopening.value?reason.value:'',
      previous:{name:a.name,parent:a.parent,excluded:a.excluded,hidden:a.hidden,icon:a.icon??null,description:a.description||'',
        preferred:a.preferred,allowed:a.allowed,through:a.through}}))
    await bootstrap();changes.value++;toast('Настройки счёта сохранены');emit('saved',p.account);emit('close')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal :title="a.name" :busy="busy" @close="emit('close')">
    <template #leading>
      <IconGallery v-model="picture" :revision="revision" @updated="revision=$event" :disabled="busy||stale||revision===undefined"/>
    </template>
    <form class="stack account-settings" @submit.prevent="submit">
      <div v-if="a.debt&&!archivedBy.has(a.id)&&(state?.viewer.admin||linked[a.id])" class="between wrap">
        <button type="button" class="link" :disabled="busy||changed" @click="emit('close');emit('settlements',a.id)">
          <Icon name="settlements" :size="18"/>Взаиморасчёты<Icon name="next" :size="14"/>
        </button>
        <small v-if="hidden&&linked[a.id]" class="warn">Если скрыть счёт, связь разорвётся.</small>
        <small v-else-if="changed" class="muted">Сначала сохрани настройки</small>
        <small v-else-if="linked[a.id]?.equal===false" class="incomplete">Есть расхождение</small>
      </div>
      <div class="field">
        <label for="account-name">Название</label>
        <input id="account-name" v-model.trim="name" required maxlength="64" autocomplete="off"
          :aria-describedby="duplicate?'account-duplicate':undefined">
        <small v-if="duplicate" id="account-duplicate" class="negative" role="status">Счёт с таким названием уже есть. После сохранения счета останутся раздельными.</small>
      </div>
      <label class="field description">Описание<textarea v-model="description" rows="2" maxlength="10000" autocomplete="off" spellcheck="false"></textarea></label>
      <div class="field" v-if="parents.length||parent">
        <span>Папка</span>
        <Picker v-model="parent" :options="parents" label="Папка счёта" glyph="folder" empty="В корне"/>
      </div>
      <label class="inline"><input type="checkbox" v-model="hidden">Скрыть в списках</label>
      <small v-if="archivedBy.has(parent)">Скрыто вместе с «{{archivedBy.get(parent)?.name}}»</small>
      <button type="button" class="soft" :disabled="busy" aria-haspopup="dialog" @click="openings=true">
        <Icon :name="a.through?'lock':'wallet'"/>Начальные остатки<Icon name="next" :size="15"/>
      </button>
      <h3 class="inline"><Icon name="lock" :size="16"/>Сверка счёта</h3>
      <div class="field">
        <div class="between wrap">
          <label for="through">Закрыть операции по</label>
          <button v-if="cutDay" type="button" class="link" @click="cutDay=''">Снять отсечку</button>
          <button v-else-if="suggested" type="button" class="link" @click="cutDay=suggested;cutTime='23:59:59'">По {{iso(suggested)}}</button>
          <button v-else type="button" class="link" @click="setCut(Date.now())">Сейчас</button>
        </div>
        <div class="cut-fields">
          <input type="date" id="through" v-model="cutDay" min="1900-01-01" :max="at().slice(0,10)"
            @change="!a.through&&cutDay===at().slice(0,10)&&cutTime==='23:59:59'&&setCut(Date.now())">
          <input type="time" step="1" v-model="cutTime" aria-label="Время сверки" :required="!!cutDay">
        </div>
        <Picker :model-value="cutZone" @pick="setZone" :options="timezones" label="Часовой пояс сверки" glyph="time"/>
        <div v-if="choices.length>1" class="segment">
          <button v-for="ms in choices" :key="ms" type="button" :aria-pressed="ms===moment" @click="selected=ms">{{offset(ms)}}</button>
        </div>
        <Notice :error="issue"/>
      </div>
      <div v-if="!issue" class="reconcile">
        <div class="flex wrap" v-if="totals?.length"><Money v-for="t in totals" :key="t.asset" :n="t.minor" :asset="t.asset"/></div>
        <span v-else-if="read.data.value">Нулевой остаток</span>
        <Notice :error="read.error.value"/>
      </div>
      <div v-if="receipts.length" class="warn stack" role="status">
        <strong>В остатке есть неразобранные чеки ({{receipts[0].total}})</strong>
        <span>После сверки для разбора придётся открыть период заново.</span>
        <button type="button" class="link" v-for="r in receipts" :key="r.id" @click="emit('receipt',r.id)">
          <Icon name="sheet" :size="16"/>{{receiptTime(r.moment)}} · {{r.seller||'Открыть чек'}}
        </button>
        <small v-if="receipts[0].total>receipts.length">Показаны последние {{receipts.length}}. Весь список доступен в «Чеках».</small>
      </div>
      <input v-if="reopening" v-model="reason" aria-label="Причина открытия" placeholder="Почему открываем период?" maxlength="500" required>
      <h3 class="inline"><Icon name="exchange" :size="17"/>Валюты</h3>
      <div class="field">
        <span>По умолчанию</span>
        <Picker label="Валюта по умолчанию" v-model="preferred" :options="eligible" empty="Автоматически"/>
      </div>
      <details class="rules">
        <summary>Разрешённые валюты <small>{{allowed.length?'выбрано '+allowed.length:'все'}}</small></summary>
        <p class="muted">Пустой список разрешает все валюты. При вводе операции можно сделать разовое исключение.</p>
        <div class="currency-rules">
          <label class="inline" v-for="(name,k) of {fiat:'Фиат',crypto:'Криптовалюты'}" :key="k">
            <input type="checkbox" v-model="allowed" :value="k">{{name}}
          </label>
          <label class="inline" v-for="u of currencies" :key="u.id">
            <input type="checkbox" v-model="allowed" :value="u.id" :aria-description="u.keywords||undefined">{{u.name}} <small v-if="u.hint">{{u.hint}}</small>
          </label>
        </div>
        <label class="inline muted micro" v-if="unitOptions.some(u=>u.hidden)"><input type="checkbox" v-model="showHidden">Показать скрытые</label>
      </details>
      <p class="warn" v-if="stale">Во время сверки данные изменились. Открой сверку заново.</p>
      <Notice :error="error"/>
      <CatalogActions :item="a" v-model:busy="busy" @removed="emit('close')">
        <button class="primary" :disabled="busy||stale||!!issue||!read.data.value||read.loading.value||!name||!changed">Сохранить настройки</button>
      </CatalogActions>
    </form>
    <Openings v-if="openings" :account="p.account" @close="openings=false" @saved="savedOpenings"/>
  </Modal>
</template>
