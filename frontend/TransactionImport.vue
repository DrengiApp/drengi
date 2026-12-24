<script setup lang="ts">
import {computed,nextTick,onMounted,ref,shallowRef,useId} from 'vue'
import {api,bootstrap,changes,Failure,hidden,label,requestKey,state,timezones,zone,zoneName,type ImportChoice,type ImportPreview,type ImportResult} from './model'
import Icon from './Icon.vue'
import Picker from './Picker.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import ImportMapping from './ImportMapping.vue'
import ImportMentions from './ImportMentions.vue'
import type {TagMode} from './model'
import TransactionReview from './TransactionReview.vue'

const props=defineProps<{initial?:File;initialZone:string;initialTagMode?:TagMode;toSettings:()=>void}>()
defineEmits<{close:[];back:[]}>()
const id=useId(),request=requestKey()
const viewer=computed(()=>state.value!.viewer)
const authors=computed(()=>(state.value?.objects||[]).filter(o=>o.kind==='author'&&!o.assigned_to)
  .map(o=>({id:o.id,icon:o.icon,name:o.name+(o.id===viewer.value.member?' · Я':'')})))
const fields:Record<string,string>={'':'Пропустить',date:'Дата и время',time:'Время',zone:'Часовой пояс',amount:'Сумма со знаком',
  debit:'Списание',credit:'Зачисление',asset:'Валюта',account:'Счёт',ref:'Категория или источник',source:'Отдельный источник дохода',note:'Комментарий',
  type:'Тип операции',to:'Счёт получателя',amountIn:'Полученная сумма',assetIn:'Полученная валюта',tags:'Теги',
  group:'Группа позиций',user:'Автор в файле (пропустить)',accountId:'ID счёта',toId:'ID получателя',assetId:'ID валюты',refId:'ID статьи'}
const sourceZone=ref(props.initialZone),author=ref(viewer.value.member)
const plan=shallowRef<ImportPreview>(),result=shallowRef<ImportResult>()
const file=shallowRef(props.initial)
const title=ref<HTMLElement>(),input=ref<HTMLInputElement>()
const pending=ref(''),error=ref(''),reviewed=ref(''),revision=ref(0),dragging=ref(false)
const choices=ref<Record<string,ImportChoice>>({})
type Columns={roles:string[];header:boolean}
const columns=ref<Columns>()
const sheet=ref(0),loadedSheet=ref(0)
const editedColumns=ref(false)
const tagMode=ref<TagMode>(props.initialTagMode||'link')
const options=computed(()=>JSON.stringify({choices:editedColumns.value?{}:choices.value,columns:columns.value,sheet:sheet.value,tagMode:tagMode.value}))
const signature=computed(()=>JSON.stringify([author.value,sourceZone.value,zone.value,options.value]))
const dirty=computed(()=>!!plan.value&&(editedColumns.value||reviewed.value!==signature.value))
const invalid=computed(()=>plan.value?.rows.every(row=>row.error&&!row.ignored))
const dismissed=ref(false)
const hint=computed(()=>!dirty.value&&!dismissed.value?plan.value?.zoneHint:null)
const accountNames=computed(()=>new Map(plan.value?.items.map(i=>[i.id,i.path])))
function offsets(values:number[]){
  const pad=(n:number)=>String(Math.floor(n)).padStart(2,'0')
  return values.map(value=>{
    const n=Math.abs(value)
    return 'UTC'+(value<0?'−':'+')+pad(n/3600)+':'+pad(n/60%60)
  }).join(' / ')
}
function checkZone(zone:string){
  sourceZone.value=zone
  review()
}
function checkTags(mode:TagMode){
  tagMode.value=mode
  for(const item of plan.value!.items)if(item.kind==='tag')delete choices.value[item.id]
  review()
}
function select(next?:File){
  error.value=''
  file.value=next
  dragging.value=false
}
function startOver(){
  plan.value=undefined
  sourceZone.value=props.initialZone
  tagMode.value='link'
  columns.value=undefined
  sheet.value=loadedSheet.value=0
  editedColumns.value=false
  choices.value={}
  select()
  nextTick(()=>input.value?.focus())
}
function selectSheet(index:number){
  sheet.value=index
  columns.value=undefined
  editedColumns.value=true
  error.value=''
}
function edit(key:number,value:string|boolean){
  const current=columns.value||plan.value!.columns!
  const roles=current.roles.slice()
  let header=current.header
  if(typeof value==='boolean')header=value
  else{
    const old=value?roles.indexOf(value):-1
    if(old>=0)roles[old]=roles[key]
    roles[key]=value
  }
  columns.value={roles,header}
  editedColumns.value=true
  error.value=''
}
function sample(){
  const data=['Дата;Сумма;Валюта;Счёт;Категория;Комментарий;Куда;Теги',
    '2026-01-12 10:15;-12,50;EUR;Кошелёк;Продукты;Рынок;;Дом',
    '2026-01-13 18:30;1200;EUR;Карта;Зарплата;Аванс;;',
    '2026-01-13 19:00;-50;EUR;Карта;;Банкомат;Кошелёк;']
  const a=document.createElement('a')
  a.href=URL.createObjectURL(new Blob(['\ufeff',data.join('\r\n')],{type:'text/csv;charset=UTF-8'}))
  a.download='Drengi-example.csv'
  a.click()
  window.setTimeout(()=>URL.revokeObjectURL(a.href),2000)
}
async function review(selected?:number[]){
  if(pending.value||hidden.value||selected&&(!plan.value||dirty.value))return
  if(!file.value?.size||file.value.size>64*1024*1024){
    error.value='Выбери непустой файл размером до 64 МиБ.'
    input.value?.focus()
    return
  }
  const body=new FormData()
  body.set('file',file.value)
  body.set('sourceZone',sourceZone.value)
  body.set('author',author.value)
  body.set('options',options.value)
  const key=signature.value
  if(selected){
    const confirm=plan.value!.confirm
    body.set('request',request({confirm,selected}).request)
    body.set('confirm',confirm)
    body.set('selected',JSON.stringify(selected))
  }
  pending.value=selected?'Добавляю операции…':'Анализирую файл…'
  error.value=''
  try{
    const answer=await api('append',body)
    if(answer.applied){
      result.value=answer
      plan.value=undefined
      file.value=undefined
      await bootstrap()
      changes.value++
    }else{
      if(editedColumns.value){
        choices.value={}
        editedColumns.value=false
        revision.value++
      }
      plan.value=answer
      dismissed.value=false
      loadedSheet.value=sheet.value
      reviewed.value=key
    }
    await nextTick()
    title.value?.focus({preventScroll:true})
    title.value?.closest('dialog')?.scrollTo(0,0)
  }catch(e){
    if(e instanceof Failure&&e.status===409)reviewed.value=''
    error.value=selected&&(!(e instanceof Failure)||!e.status||e.status>=500)
      ?'Ответ не получен. Повтори без изменений, чтобы проверить результат без повторной записи.'
      :(e as Error).message
  }finally{pending.value=''}
}
onMounted(()=>{if(file.value&&!hidden.value)review()})
</script>

<template>
  <Modal title="Добавить операции" class="tx-import" :back="!viewer.admin&&!plan&&!result?toSettings:undefined" :class="{reviewing:!!plan&&!hidden}" :busy="!!pending" @close="$emit('close')">
    <div v-if="result" class="stack done">
      <h3 ref="title" tabindex="-1" class="mint">Добавлено операций · {{result.added.toLocaleString('ru')}}</h3>
      <p>{{state?.book.name}} · Новых записей в справочниках {{result.created.toLocaleString('ru')}}</p>
      <small v-if="result.replayed">Этот импорт уже был выполнен. Повторной записи нет.</small>
      <button class="primary" @click="$emit('close')">Готово</button>
    </div>
    <div v-else-if="hidden" class="stack">
      <p>Для проверки выписки нужно видеть суммы.</p>
      <button class="primary" @click="hidden=false">Показать суммы</button>
    </div>
    <div v-else class="tx-body">
      <fieldset class="stack" :disabled="!!pending">
        <div class="between wrap heading">
          <strong class="inline mint"><Icon name="wallet"/>{{state?.book.name}}</strong>
          <h3 v-if="plan" ref="title" tabindex="-1">{{file?.name}} <small>· {{plan.format}} · Операций {{plan.rows.length.toLocaleString('ru')}}</small></h3>
          <button v-if="plan" class="link" @click="startOver">Другой файл</button>
          <button v-else-if="viewer.admin" class="link" @click="$emit('back')">К импорту и экспорту</button>
        </div>
        <div v-if="!plan" class="stack archive">
          <label class="drop field" :class="{dragging}" @dragover.prevent="dragging=true" @dragleave="dragging=false"
            @drop.prevent="select($event.dataTransfer?.files[0])">
            <Icon name="upload" :size="26"/>
            <strong>Файл с операциями</strong>
            <small :id="id">CSV, TSV, TXT, XLSX, ZIP или .drengi до 64 МиБ</small>
            <input ref="input" type="file" name="file" aria-label="Файл с операциями" :aria-describedby="id"
              accept=".csv,.tsv,.txt,.xlsx,.drengi,.zip" @change="select(input?.files?.[0])">
            <span v-if="file&&input?.files?.[0]!==file" class="mint">{{file.name}}</span>
          </label>
          <div class="field">
            <small>Подойдёт таблица из банка или выгрузка Дребеденег. Из полного архива возьмём только операции. Данные бюджета сохранятся.</small>
            <button class="link" @click="sample"><Icon name="download" :size="16"/>Скачать пример CSV</button>
          </div>
        </div>
        <div v-else-if="plan.openings||plan.warnings.length" class="field notes">
          <small v-if="plan.openings">Пропущено начальных остатков · {{plan.openings.toLocaleString('ru')}}</small>
          <small v-for="message in plan.warnings" :key="message">{{message}}</small>
        </div>
        <label v-if="plan&&plan.sheets.length>1" class="field">Лист Excel
          <select aria-label="Лист Excel" :value="sheet" @change="selectSheet(Number(($event.target as HTMLSelectElement).value))">
            <option v-for="(name,index) in plan.sheets" :value="index" :key="index">{{name}}</option>
          </select>
        </label>
        <div :class="{tools:plan}">
          <details :open="!plan" class="parameters">
            <summary v-show="plan"><strong>Автор и время</strong> <small>{{label(author)}} · {{zoneName(sourceZone)}}</small></summary>
            <div class="setup">
              <div class="field">Автор операций
                <Picker v-if="viewer.admin" v-model="author" :options="authors" label="Автор операций"/>
                <strong v-else>{{viewer.name}} · Я</strong>
              </div>
              <div class="field">Часовой пояс для дат без смещения
                <Picker v-model="sourceZone" :options="timezones" label="Часовой пояс файла" glyph="time"/>
              </div>
              <small>Указанный в файле часовой пояс имеет приоритет. Все выбранные операции получат одного автора.</small>
            </div>
          </details>
        <template v-if="plan">
          <details v-if="plan.columns&&loadedSheet===sheet" class="columns" :open="invalid">
            <summary><strong>Столбцы файла</strong> <small>{{plan.columns.sample.length}} · {{(columns||plan.columns).header?'с заголовками':'без заголовков'}}</small></summary>
            <div class="stack">
              <label class="inline">
                <input type="checkbox" :checked="(columns||plan.columns).header" @change="edit(-1,($event.target as HTMLInputElement).checked)">
                Первая строка — заголовки
              </label>
              <div class="column-grid">
                <label class="field" v-for="(text,i) in plan.columns.sample" :key="i">
                  {{i+1}} · {{text||'Пусто'}}
                  <select :value="(columns||plan.columns).roles[i]" :aria-label="'Столбец '+(i+1)" @change="edit(i,($event.target as HTMLSelectElement).value)">
                    <option v-for="(name,role) in fields" :key="role" :value="role">{{name}}</option>
                  </select>
                </label>
              </div>
              <small>Сумма со знаком минус означает расход, со знаком плюс или без знака — доход. Можно указать отдельные столбцы для списаний и зачислений.</small>
            </div>
          </details>
          <small v-if="editedColumns">После смены листа или столбцов заново подберём справочники и отметим все доступные операции.</small>
          <ImportMapping v-else-if="plan.items.length" :key="revision" v-model="choices" :items="plan.items" :dirty="dirty"/>
        </template>
        </div>
        <ImportMentions v-if="plan&&!editedColumns" :plan="plan" :pending="!!pending" :dirty="dirty"
          :model-value="tagMode" @update:model-value="checkTags"/>
        <div v-if="hint" class="zone-hint between wrap" role="status">
          <div class="field" v-if="hint.suggestion">
            <strong>Больше совпадений при {{offsets(hint.suggestion.offsets)}}</strong>
            <span>Сравнили с бюджетом строки без часового пояса.</span>
            <span>Сейчас ({{zoneName(sourceZone)}}) — <b>{{hint.suggestion.current.toLocaleString('ru')}}</b>.
              При {{offsets(hint.suggestion.offsets)}} (например, {{zoneName(hint.suggestion.zone)}}) — <b>{{hint.suggestion.matches.toLocaleString('ru')}}</b>.</span>
          </div>
          <div v-else class="field">
            <strong>Для разных счетов лучше подходят разные часовые пояса</strong>
            <span>Совпадения с бюджетом по счетам из файла. Города приведены для примера.</span>
            <ul>
              <li v-for="group in hint.groups" :key="group.zone">
                <b>{{offsets(group.offsets)}} ({{zoneName(group.zone)}})</b> ·
                {{group.accounts.map(a=>accountNames.get(a.id)+' ('+a.matches.toLocaleString('ru')+')').join(', ')||'Весь файл ('+group.matches+')'}}
              </li>
            </ul>
            <span>Для каждого пояса загрузи отдельный файл. Обе стороны перевода оставь вместе в одном файле.</span>
          </div>
          <div class="flex wrap">
            <button v-if="hint.suggestion" class="soft" @click="checkZone(hint.suggestion.zone)">Проверить в поясе «{{zoneName(hint.suggestion.zone)}}»</button>
            <button class="link" @click="dismissed=true">{{hint.suggestion?'Оставить как есть':'Скрыть подсказку'}}</button>
          </div>
        </div>
      </fieldset>
      <div class="stack send" v-if="!plan||dirty">
        <Notice :error="error"/>
        <button class="primary" :disabled="!!pending||!file" @click="review()">
          {{pending||(plan?'Обновить предпросмотр':'Проверить файл')}}
        </button>
      </div>
      <div v-if="plan" v-show="!dirty">
        <TransactionReview :key="revision" :plan="plan" :dirty="dirty" :pending="pending" :error="error" @save="review" @dismiss="error=''"/>
      </div>
    </div>
  </Modal>
</template>

<style scoped>
dialog.tx-import.reviewing {width:min(1100px,calc(100% - 26px));scroll-padding-bottom:92px}
.tx-body {container:review / inline-size;overflow-wrap:anywhere}
.tx-body fieldset {min-inline-size:0;margin-bottom:15px}
.heading h3 {flex:1;font-size:.94rem;letter-spacing:normal}
.heading h3 small {font-weight:400}
.notes {flex-direction:row;flex-wrap:wrap;gap:4px 15px}
.zone-hint {padding:12px 15px;border-radius:12px;background:var(--soft)}
.zone-hint .field {flex:1 1 22rem}
.zone-hint strong {color:var(--ink);font-size:1rem}
.zone-hint ul {margin:0;padding-left:1.2em;max-height:10rem;overflow:auto;color:var(--ink)}
.zone-hint button {min-height:42px}
.reviewing fieldset {gap:10px;margin-bottom:10px}
.tools {display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr))}
.tools details[open] {grid-column:1/-1}
.tools details {border:1px solid var(--edge);border-radius:12px}
.tools .setup {padding:0 14px 12px}
.drop {border:1px dashed var(--edge);border-radius:14px;background:var(--well);padding:20px 12px;align-items:center;text-align:center;cursor:pointer}
.drop strong,.setup strong {color:var(--ink);font-size:1rem}
.drop.dragging,.drop:focus-within {border-color:var(--mint-text);background:var(--soft)}
.drop :deep(svg) {color:var(--mint-text)}
.drop input[type=file] {background:transparent;border:none;padding:7px 0 0;margin-top:2px;font-size:.9rem}
.setup,.column-grid {display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr))}
.setup .field,.column-grid label {justify-content:space-between}
.setup strong {padding:9px 0}
.setup small {grid-column:1/-1}
summary {padding:13px 15px}
summary small {display:inline-block;margin-left:8px}
.columns .stack {padding:0 15px 15px}
.tx-body select {background:var(--well);padding:9px 8px;color:var(--ink);border:1px solid var(--edge);border-radius:9px;min-height:42px;width:100%;font-size:1rem}
.send {position:sticky;bottom:-1px;background:var(--surface);padding:8px 0}
.tx-body .primary,.done button {min-height:44px}
@container review (width < 38rem){
  .tools {grid-template-columns:1fr;gap:6px}
  .heading {gap:5px}
  .heading h3 {flex-basis:100%;order:1}
  .heading h3 small {font-size:.8rem}
  .setup {grid-template-columns:1fr}
  summary {padding:10px}
  .columns .stack {padding:0 10px 10px}
}
@media(max-width:540px){
  dialog.tx-import.reviewing {width:100%;max-height:100dvh;border-radius:0;border:none}
  .reviewing :deep(.modal-inner) {padding:12px}
}
</style>
