<script setup lang="ts">
import {useCatalogRevision} from './catalog'
import {protect} from './navigation'
import {computed,ref,watch} from 'vue'
import {zone,api,bootstrap,changes,iso,methods,quoteSource,requestKey,ruleText,state,toast,today,unitOptions,units,type RatePreview,type Rule} from './model'
import {useData} from './useData'
import {ratio} from './money'
import Modal from './Modal.vue'
import CatalogActions from './CatalogActions.vue'
import Notice from './Notice.vue'
import Picker from './Picker.vue'
import RateHistory from './RateHistory.vue'
const p=defineProps<{asset:string;day:string}>()
const emit=defineEmits<{close:[];date:[value:string]}>()
const original=units.value[p.asset]
const item=state.value?.instruments.find(i=>i.id===original.instrument)
const euro=item?.id==='iso:EUR'
const others=computed(()=>unitOptions.value.filter(a=>a.id!==p.asset))
const name=ref(original.name),code=ref(original.code),scale=ref(original.scale)
const crypto=ref(original.crypto),main=ref(original.main),hidden=ref(!!original.hidden)
const day=ref(p.day||today.value),price=ref(''),remove=ref(false)
const busy=ref(false),error=ref(''),revision=useCatalogRevision(),request=requestKey()
const {data,loading,error:loadError}=useData('quotes',()=>day.value?{day:day.value,asset:p.asset}:null)
const quote=computed(()=>data.value?.quotes[p.asset])
const onDate=computed(()=>quote.value?.source==='manual'&&quote.value.asof===day.value)
const stale=computed(()=>!!data.value && data.value.revision!==revision.value)
const effective=computed(()=>data.value?.rules.find(r=>r.day<=day.value))
const initial=computed(()=>effective.value?.method||(original.auto_rate?'market':'manual'))
const method=ref<Rule['method']>('manual'),factor=ref('1'),anchor=ref(''),undo=ref(false)
const history=ref(false),csv=ref(''),replace=ref(false),preview=ref<RatePreview>()
const file=ref<HTMLInputElement>()
watch(data,(value,old)=>{
  if(!value || old)return
  revision.value??=value.revision
  method.value=initial.value
  factor.value=effective.value?.factor?.replace('.',',')||'1'
  anchor.value=effective.value?.anchor||others.value.find(a=>a.instrument==='iso:EUR')?.id||others.value[0]?.id||''
})
watch(day,d=>{if(d)emit('date',d);price.value=error.value='';remove.value=undo.value=false})
watch([method,undo],()=>{if(method.value==='none'||undo.value){price.value='';remove.value=false}})
watch(main,value=>{if(value)hidden.value=false})
const fields=computed(()=>({name:name.value,code:code.value,crypto:crypto.value,scale:scale.value,
  main:main.value,hidden:hidden.value,auto_rate:original.auto_rate}))
const rule=computed(()=>{
  if(undo.value)return {day:day.value,method:'remove'}
  const peg=method.value==='peg'?{anchor:anchor.value,factor:factor.value.replace(',','.')}:null
  if(method.value===initial.value && (!peg || (peg.anchor===effective.value?.anchor && peg.factor===effective.value?.factor)))return
  return {day:day.value,method:method.value,...peg}
})
const changed=computed(()=>price.value!==''||remove.value||rule.value||csv.value||
  Object.entries(fields.value).some(([k,v])=>original[k as keyof typeof original]!==v))
protect(()=>busy.value,()=>!!changed.value)
const canSave=computed(()=>!busy.value&&!stale.value&&!loading.value&&data.value&&changed.value&&
  (!csv.value||preview.value&&(!preview.value.changed||replace.value)&&preview.value.added+preview.value.changed))
function clearFile(){
  if(file.value)file.value.value=''
  csv.value=error.value='';preview.value=undefined;replace.value=false
}
async function upload(){
  const chosen=file.value?.files?.[0]
  if(!chosen)return
  busy.value=true;error.value='';replace.value=false;preview.value=undefined
  try{
    if(chosen.size>180000)throw Error('Размер CSV не должен превышать 180 000 байт.')
    const text=await chosen.text()
    const result=await api('previewRates',{asset:p.asset,csv:text})
    if(result.revision!==revision.value)throw Error('Данные изменились. Открой настройки заново.')
    preview.value=result;csv.value=text
  }catch(e){clearFile();error.value=(e as Error).message}
  finally{busy.value=false}
}
async function submit(){
  if(!canSave.value)return
  busy.value=true;error.value=''
  try{
    const manual=remove.value||price.value?{day:day.value,price:remove.value?null:price.value.replace(',','.') }:{}
    const batch=csv.value?{csv:csv.value,replace:replace.value}:{}
    await api('asset',request({asset:p.asset,revision:revision.value,previous:original,...fields.value,...manual,rule:rule.value,...batch}))
    await bootstrap();changes.value++;toast('Настройки валюты сохранены');emit('close')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal :title="'Валюта · '+original.code" :busy="busy" @close="emit('close')">
    <form class="stack" @submit.prevent="submit">
      <div class="reconcile">
        <div class="flex wrap between"><h3>Курс на дату</h3>
          <input type="date" aria-label="Дата курса" v-model="day" min="1900-01-01" max="2100-12-31" required>
        </div>
        <template v-if="quote?.n">
          <strong>1 {{original.code}} ≈ {{ratio(BigInt(quote.n),BigInt(quote.d),quote.source==='manual'?18:12)}} €</strong>
          <small>{{quoteSource[quote.source]}}<template v-if="!['fixed','base','peg'].includes(quote.source)"> · {{iso(quote.asof)}}</template>
            <template v-if="quote.observed"> · {{new Date(quote.observed).toLocaleTimeString('ru',{timeZone:zone,timeStyle:'short'})}} · предварительно</template>
          </small>
        </template>
        <small v-else>{{loading?'Загрузка…':'Нет курса на эту дату'}}</small>
      </div>
      <details v-if="others.length" class="rules" @toggle="history=($event.target as HTMLDetailsElement).open">
        <summary>История и кросс-курсы</summary>
        <RateHistory v-if="history" :asset="asset" :to="day" :others="others" @select="day=$event"/>
      </details>
      <template v-if="!euro&&original.code===code">
        <label class="field">Способ оценки с {{day?iso(day):'выбранной даты'}}
          <select v-model="method" aria-label="Способ оценки" :disabled="loading||undo">
            <template v-for="(text,key) of methods" :key="key">
              <option v-if="key!=='bank'||item?.bank" :value="key" :disabled="key==='peg'&&!others.length">
                {{key==='market'&&!item?.series?'По обменам этого дня':key==='bank'?quoteSource[item!.bank!]:text}}
              </option>
            </template>
          </select>
        </label>
        <div class="pick-row" v-if="method==='peg'&&!undo">
          <label class="field">1 {{code}} равен<input aria-label="Коэффициент привязки" v-model.trim="factor" required inputmode="decimal" maxlength="39"></label>
          <div class="field">К валюте<Picker create="asset" v-model="anchor" label="Валюта привязки" :options="others"/></div>
        </div>
        <label class="inline" v-if="effective?.day===day"><input type="checkbox" v-model="undo">Снять правило от {{iso(day)}}</label>
        <details class="rules" v-if="data?.rules.length">
          <summary>Правила оценки · {{data.rules.length}}</summary>
          <button type="button" class="link" v-for="r of data.rules" :key="r.day" @click="day=r.day">{{iso(r.day)}} · {{ruleText(r)}}</button>
        </details>
        <template v-if="method!=='none'&&!undo">
          <label class="field">Вручную, € за 1 {{code}} {{method==='manual'?'с этой даты':'на этот день'}}
            <input v-model.trim="price" aria-label="Ручной курс" :disabled="remove||!!csv" inputmode="decimal" placeholder="Оставить без изменений" maxlength="39">
          </label>
          <label v-if="onDate" class="inline"><input v-model="remove" type="checkbox" :disabled="!!csv">Убрать ручной курс за {{iso(day)}}</label>
        </template>
        <details class="rules">
          <summary>Загрузить курсы из CSV</summary>
          <div class="stack">
            <small>Две колонки в UTF-8, например 2020-01-31;0,85. Курс в евро за 1 {{code}}. Даты берутся из файла. В ручном режиме курс действует до следующего значения, при автоматической оценке и привязке — один день.</small>
            <input ref="file" type="file" accept=".csv,text/csv" aria-label="Файл курсов" :disabled="busy||!!price||remove" @change="upload">
            <div class="reconcile" v-if="preview" role="status">
              <strong>{{iso(preview.first)}} – {{iso(preview.last)}}</strong>
              <small>Новых {{preview.added}} · замен {{preview.changed}} · совпало {{preview.same}}</small>
              <small v-for="(value,d) of preview.sample" :key="d">{{iso(d)}} · {{preview.conflicts[d]?preview.conflicts[d].replace('.',',')+' → ':''}}{{value.replace('.',',')}} €</small>
              <label v-if="preview.changed" class="inline"><input type="checkbox" v-model="replace">Заменить существующие курсы ({{preview.changed}})</label>
              <button class="link" type="button" @click="clearFile">Убрать файл</button>
            </div>
          </div>
        </details>
      </template>
      <details class="rules" :open="euro">
        <summary>Название и настройки валюты</summary>
        <div class="stack">
          <small v-if="item">{{item.name}}<template v-if="item.kind==='token'&&item.id.includes(':')"> · {{item.id}}</template></small>
          <label class="field">Название или символ<input v-model.trim="name" required maxlength="64"></label>
          <div class="pick-row">
            <label class="field">Код<input :disabled="data?.used!==false||!!item" v-model.trim="code" required maxlength="18" @change="code=code.toUpperCase()"></label>
            <label class="field">Знаков после запятой<input :disabled="data?.used!==false" v-model.number="scale" required type="number" min="0" max="18"></label>
          </div>
          <small v-if="data?.used">Код и точность закреплены за историей валюты.</small>
          <label class="inline"><input type="checkbox" v-model="crypto" :disabled="!!item">Криптовалюта или токен</label>
          <label class="inline"><input type="checkbox" v-model="main" :disabled="original.main">Основная валюта бюджета</label>
          <label class="inline"><input type="checkbox" v-model="hidden" :disabled="main">Скрыть в списках</label>
        </div>
      </details>
      <Notice :error="error||loadError"/>
      <p class="warn" v-if="stale">Данные изменились. Открой настройки заново.</p>
      <CatalogActions :item="original" v-model:busy="busy" @removed="emit('close')">
        <button class="primary" :disabled="!canSave">Сохранить настройки</button>
      </CatalogActions>
    </form>
  </Modal>
</template>
