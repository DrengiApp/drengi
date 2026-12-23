<script setup lang="ts">
import {computed,onBeforeUnmount,onDeactivated,ref,useId,watch} from 'vue'
import {api,hidden,locked,mainAsset,replaced,units,zone,type BalanceData,type Filters,type Journal,type Reply,type ReportData,type Statement} from './model'
import {filterScope} from './useFilters'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Icon from './Icon.vue'
import Notice from './Notice.vue'

type Query=Filters&{step?:string;byAccount?:boolean;accounts?:string[];zeros?:boolean;archive?:boolean}
const p=defineProps<{view:'journal'|'statement'|'report'|'balances';query?:Query|null;data?:(Journal|Statement|ReportData|BalanceData)&Reply;loading:boolean;error?:string}>()
const statement=p.view==='statement'
const balances=p.view==='balances'
const title={journal:'Экспорт журнала',statement:'Экспорт выписки',report:'Экспорт отчёта',balances:'Экспорт остатков'}[p.view]
const id=useId()
const choices=computed(()=>balances?[
  ['summary','Итоги',p.query?.target?'Общий остаток в выбранной валюте.':'Общий остаток по каждой валюте.'],
  ['visual','Наглядно',p.query?.target?'По строке на счёт. Только итог в '+units.value[p.query.target]?.code+'.'
    :'Счета по строкам, валюты по столбцам и итог в '+units.value[mainAsset.value]?.code+'.'],
  ['detail','Подробно',p.query?.target?'Исходные остатки и вклад каждой валюты в итог.':'Остатки по счетам и валютам, архив и дата сверки.'],
  ['analysis','Для анализа','Отдельные столбцы для папок, признаков счёта и идентификаторов.']
]:p.view==='report'?[
  ['summary','Итоги','Доходы, расходы и разница по периодам и за всё время выборки.'],
  ['visual','Наглядно',p.query?.byAccount?'Счета и папки по строкам, периоды по столбцам.':'Дерево статей по строкам, периоды по столбцам.'],
  ['detail','Подробно','Суммы и число движений по каждой статье, счёту и периоду.'],
  ['analysis','Для анализа','Уровни статей в отдельных столбцах. Без промежуточных итогов.']
]:statement?[
  ['summary','Итоги','По каждой валюте за период — сколько было, пришло, ушло и осталось.'],
  ['visual','Наглядно','По строке на движение. Видно, куда ушли деньги и сколько осталось на счёте.'],
  ['detail','Подробно','Те же движения и остатки. Вид операции, оба счёта и автор в отдельных столбцах.'],
  ['analysis','Для анализа','Как «Подробно», плюс день, месяц, год, зачисления, списания и идентификаторы для сводных таблиц.']
]:[
  ['summary','Итоги','Доходы, расходы, переводы и обмены по валютам.'],
  ['visual','Наглядно','Одна строка на операцию. Переводы и комиссии видны вместе.'],
  ['detail','Подробно','Каждое движение отдельно, с автором, счетами и тегами.'],
  ['analysis','Для анализа','Отдельные столбцы для группировки по датам, счетам и операциям.']
])
const formats={csv:'CSV',ods:'ODS',xlsx:'Excel'}
const open=ref(false),busy=ref(false),failure=ref('')
const layout=ref('visual'),format=ref<keyof typeof formats>('csv')
const onlyTotals=computed(()=>p.data&&'totals' in p.data&&!p.data.total&&!!p.data.totals.length)
const hasData=computed(()=>{
  if(!p.data)return false
  if('balances' in p.data)return p.query?.accounts?.length
  if('groups' in p.data)return p.data.groups.length||p.data.missing.length
  return p.data.totals.length
})
const snapshot=computed(()=>p.data&&('rows' in p.data?p.data.valuation?.snapshot:p.data.snapshot))
let controller:AbortController|undefined
function close(){
  controller?.abort()
  open.value=false
}
onDeactivated(close)
onBeforeUnmount(close)
watch([hidden,locked,replaced,zone,()=>p.data?.revision,snapshot,()=>JSON.stringify(p.query)],()=>{
  controller?.abort()
  failure.value=busy.value?'Данные изменились. Проверь условия и повтори экспорт.':''
})
async function download(){
  if(!p.data||!p.query||hidden.value||busy.value||p.loading)return
  const request={...p.query,view:p.view,layout:onlyTotals.value?'summary':layout.value,format:format.value,
    revision:p.data.revision,snapshot:snapshot.value}
  controller=new AbortController()
  busy.value=true
  failure.value=''
  try{
    const file=await api('exportTable',request,controller.signal)
    if(controller.signal.aborted||hidden.value||locked.value||replaced.value)return
    const a=document.createElement('a')
    a.href=URL.createObjectURL(file)
    const dates=balances?request.from:request.from+'-'+request.to
    a.download=`Drengi-${p.view}-${request.layout}-${dates}.${request.format}`
    a.click()
    window.setTimeout(()=>URL.revokeObjectURL(a.href),30000)
    open.value=false
  }catch(e){if(!controller.signal.aborted)failure.value=(e as Error).message}
  finally{busy.value=false;controller=undefined}
}
</script>

<template>
  <button type="button" :class="statement?'soft':balances?'iconbtn':'iconbtn bulk-trigger'" aria-haspopup="dialog" :aria-label="title" :title="title"
    @click="failure='';open=true"><Icon name="download" :size="17"/><span v-if="!balances">Экспорт</span></button>
  <Teleport to="body">
    <Modal v-if="open" :title="title" @close="close">
      <template v-if="hidden">
        <p>Суммы скрыты. Чтобы скачать таблицу с суммами, сначала покажи их на экране.</p>
        <button type="button" class="soft" @click="hidden=false">Показать суммы</button>
      </template>
      <Notice v-else-if="error" :error="error"/>
      <p v-else-if="loading" role="status">Загружаю данные…</p>
      <p v-else-if="!query||!data||!hasData" role="status">{{statement&&!query?'Выбери счёт для выписки.':'По выбранным условиям нет данных для экспорта.'}}</p>
      <form v-else class="stack table-export" :aria-busy="busy" @submit.prevent="download">
        <div v-if="'balances' in data" class="micro muted"><slot/></div>
        <div v-else class="micro muted">
          <strong>{{filterScope(query)}}</strong>
          <template v-if="query.asset&&query.min"> · от <Money :n="query.min" :asset="query.asset"/></template>
          <template v-if="query.asset&&query.max"> · до <Money :n="query.max" :asset="query.asset"/></template>
          <template v-if="'groups' in data">
            <p>{{query.step==='year'?'По годам':query.step==='month'?'По месяцам':'По дням'}} · все группы, включая свёрнутые</p>
            <p v-if="data.missing.length" class="incomplete">Итог неполный. Строки без курса отмечены в таблице.</p>
          </template>
          <p v-else-if="onlyTotals">Движений по выбранным условиям нет. Можно скачать итоги по счёту.</p>
          <p v-else>{{statement?'Движений':'Операций'}} с учётом фильтров на всех страницах — {{data.total.toLocaleString('ru')}}</p>
          <p v-if="query.target">В {{units[query.target]?.code}} {{query.mode==='current'?'по текущему курсу':'на дату операции'}}</p>
          <p v-if="statement&&query.text?.trim()">Поиск скрывает строки. Остатки и итоги учитывают все движения за период.</p>
        </div>
        <fieldset :disabled="busy">
          <legend>Вид таблицы</legend>
          <div class="layouts">
            <label v-for="[value,name,hint] in onlyTotals?choices.slice(0,1):choices" :key="value">
              <input type="radio" :name="id+'-layout'" :checked="onlyTotals||layout===value" :value="value" @change="layout=value"
                :aria-labelledby="id+value" :aria-describedby="id+value+'-hint'"/>
              <span><strong :id="id+value">{{name}}</strong><small :id="id+value+'-hint'">{{hint}}</small></span>
            </label>
          </div>
        </fieldset>
        <fieldset :disabled="busy">
          <legend>Формат файла</legend>
          <div class="formats">
            <label v-for="(name,key) in formats" :key="key">
              <input type="radio" :name="id+'-format'" v-model="format" :value="key"/>{{name}}
            </label>
          </div>
        </fieldset>
        <Notice :error="failure"/>
        <button type="submit" class="primary" :disabled="busy"><Icon name="download" :size="17"/>{{busy?'Готовлю файл…':'Скачать '+formats[format]}}</button>
      </form>
    </Modal>
  </Teleport>
</template>

<style scoped>
.table-export {overflow-wrap:anywhere}
legend {padding:0;margin-bottom:6px;font-weight:600}
.layouts,.formats {display:grid;gap:5px}
.formats {grid-template-columns:repeat(3,1fr)}
label {cursor:pointer;display:flex;align-items:center;gap:10px;padding:8px 12px;min-height:48px;border:1px solid var(--edge);border-radius:10px}
label:has(input:checked) {border-color:var(--mint-text);background:var(--soft)}
label:has(input:focus-visible) {outline:2px solid var(--ring);outline-offset:1px}
input[type=radio] {cursor:inherit;margin:0;padding:0;min-height:0;width:16px;height:16px;flex:none}
small {display:block}
.formats label {justify-content:center;padding-inline:2px;gap:6px;font-size:.9rem;font-weight:600}
.primary {min-height:46px}
</style>
