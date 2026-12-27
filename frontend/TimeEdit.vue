<script setup lang="ts">
import {computed,nextTick,ref,shallowRef,watch} from 'vue'
import {addDays,afterCut,api,changes,Failure,iso,label,path,requestKey,singular,timezones,toast,zone,viewZone,zoneName,
  type Filters,type Operation,type RecordedClock,type TimePreview,type TimeStatus} from './model'
import {offsetText,precisePeriod,seconds,type TimeRange} from './dateTime'
import {filterScope} from './useFilters'
import {previewTime,sameClock,type TimeResult} from './timeChange'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'
import Picker from './Picker.vue'
import TimeComparison from './TimeComparison.vue'
import TimeRangeInput from './TimeRange.vue'

const p=defineProps<{filter?:Filters;range?:TimeRange;operation?:Operation;undoVersion?:number;disabled?:boolean}>()
const emit=defineEmits<{done:[]}>()
const title=p.undoVersion?'Отменить правку времени':'Изменить время'
const modes={keepWall:'Сохранить показания часов',keepInstant:'Сохранить момент',shift:'Сдвинуть момент на…',set:'Задать дату и время'}
const help={
  keepWall:'Оставить местную дату и время. Пересчитать момент UTC для выбранного пояса.',
  keepInstant:'Оставить момент UTC. Записать, сколько было на часах в выбранном поясе.',
  shift:'Прибавить или вычесть интервал один раз, затем записать время в выбранном поясе.',
  set:'Заменить дату и время всех позиций этой операции.'
}
const statuses={change:'Изменятся',same:'Без изменений',locked:'Закрытый период',conflict:'Нужно уточнить'}
const crossing={day:'Другой день',month:'Другой месяц',year:'Другой год'}
type Rule={mode:keyof typeof modes;targetZone:string;targetOffset:string;shift:string;wall:string;range?:TimeRange}
const request=requestKey()
const open=ref(false),busy=ref(false),error=ref(''),reason=ref(''),rules=ref<Rule[]>([])
const original=shallowRef<Operation>(),preview=shallowRef<TimePreview>()
const more=ref(false),checked=shallowRef<TimePreview>(),warning=ref<HTMLElement>()
const offset=ref(0),status=ref<TimeStatus>(),list=ref<HTMLElement>()
const excluded=ref(new Map<string,TimeStatus>()),skip=ref(false)
const blocked=computed(()=>preview.value?preview.value.counts.conflict+preview.value.counts.locked:0)
const removed=computed(()=>[...excluded.value.values()].filter(v=>v==='change').length)
const selected=computed(()=>(preview.value?.counts.change||0)-removed.value)
const ready=computed(()=>selected.value>0&&(skip.value||blocked.value===excluded.value.size-removed.value))
function start(){
  original.value=p.operation
  more.value=false
  const source=p.operation?.lines[0].zone||''
  const target=source==='archive'?zone.value:source
  const fixed=/^[+-]/.test(target)
  rules.value=[{mode:'keepWall',targetZone:fixed?'':target,targetOffset:fixed?target:'',shift:'',wall:p.operation?.lines[0].wall.replace(' ','T')||'',
    range:p.range&&{...p.range}}]
  reason.value=''
  reset()
  open.value=true
  if(p.undoVersion)void review()
}
function reset(){
  preview.value=undefined
  offset.value=0;status.value=undefined;excluded.value.clear();skip.value=false;error.value=''
}
function addRange(){
  const last=rules.value.at(-1)!,f=p.filter!
  last.range??={basis:'instant',zone:viewZone.value,start:f.after||f.since?afterCut((f.after||f.since)!).replace(' ','T'):f.from+'T00:00:00',end:addDays(f.to,1)+'T00:00:00'}
  const {basis,zone:tz,offset,end,endChoice}=last.range
  rules.value.push({...last,targetZone:'',targetOffset:'',range:{basis,zone:tz,offset,start:end,startChoice:endChoice,end:''}})
}
function change(r:Rule){
  const action={mode:r.mode,targetZone:r.targetZone||undefined,targetOffset:r.targetOffset.trim()||undefined,
    wall:r.mode==='set'?seconds(r.wall):undefined,shiftSeconds:undefined as number|undefined}
  if(!action.targetZone&&!action.targetOffset)throw Error('Выбери целевой пояс или укажи смещение от UTC.')
  if(r.mode==='shift'){
    const parts=r.shift.trim().match(/^([+-]?)(\d{1,7}):([0-5]\d)(?::([0-5]\d))?$/)
    if(!parts)throw Error('Укажи поправку, например +02:00:00 или -00:30:15.')
    action.shiftSeconds=(parts[1]==='-'?-1:1)*(Number(parts[2])*3600+Number(parts[3])*60+Number(parts[4]||0))
    if(!action.shiftSeconds||Math.abs(action.shiftSeconds)>6400000000)throw Error('Укажи ненулевую поправку в пределах 6 400 000 000 секунд.')
  }
  if(original.value)return {...action,id:original.value.op,expectedVersion:String(original.value.version)}
  const {asc,mode,target,tab,from,to,after,since,timeBasis,fromAt,beforeAt,...selection}=p.filter!
  const period=r.range?precisePeriod(r.range):{from,to,after,since}
  return {...action,filter:{...selection,...period}}
}
const context=()=>({zone:p.filter?viewZone.value:zone.value})
function plan(){
  return {previewToken:preview.value?.previewToken,...(p.undoVersion?{undoVersion:String(p.undoVersion)}:{rules:rules.value.map(change)})}
}
// Keep the version from the card, even if another tab updates the operation.
const single=computed<TimeResult|undefined>(()=>{
  if(!open.value||!original.value)return
  const r=rules.value[0]
  const rows=original.value.lines
  if(!r.targetZone&&!r.targetOffset.trim()||r.mode==='shift'&&!r.shift.trim()||r.mode==='set'&&!r.wall)return previewTime(rows)
  try{return previewTime(rows,change(r))}
  catch(e){return {...previewTime(rows),issue:(e as Error).message}}
})
const item=computed(()=>checked.value?.items[0]??single.value)
const mismatch=computed(()=>{
  const server=checked.value?.items[0]
  return server&&server.status!=='conflict'&&single.value?.lines.some((line,i)=>
    !sameClock(line.before,server.lines[i].before)||!sameClock(line.after,server.lines[i].after))
})
watch([rules,zone,viewZone,single],()=>{error.value='';checked.value=undefined},{deep:true})
async function review(page=0,show?:TimeStatus){
  if(busy.value)return
  busy.value=true;error.value=''
  try{
    preview.value=await api('timePreview',{...context(),plan:{...plan(),offset:page,status:show}})
    offset.value=page;status.value=show
    await nextTick()
    list.value?.scrollTo(0,0)
  }catch(e){
    if(e instanceof Failure&&e.status===409)reset()
    error.value=(e as Error).message
  }finally{busy.value=false}
}
async function apply(){
  if(busy.value)return
  if(original.value?item.value?.status!=='change':!preview.value||!ready.value)return
  busy.value=true;error.value=''
  try{
    const confirmed=plan()
    if(original.value){
      if(!checked.value){
        const shown=single.value!
        const result=await api('timePreview',{...context(),plan:confirmed})
        if(shown!==single.value)throw Error('Расчёт изменился. Проверь время ещё раз.')
        const tx=result.items[0]
        if(!tx||tx.id!==original.value.op||tx.version!==String(original.value.version)||result.timezone!==zone.value
          ||tx.lines.length!==shown.lines.length||tx.lines.some((l,i)=>l.id!==shown.lines[i].id))
          throw Error('Операция изменилась. Открой её заново.')
        checked.value=result
        if(mismatch.value){
          await nextTick()
          warning.value?.focus()
          return
        }
        if(tx.status!=='change')return
      }
      confirmed.previewToken=checked.value.previewToken
    }
    const body={plan:original.value?confirmed:{...confirmed,excludeIds:[...excluded.value.keys()],excludeBlocked:skip.value},reason:reason.value}
    await api('timeChange',request({...context(),...body}))
    toast(original.value?'Время операции сохранено.':'Изменено операций — '+selected.value.toLocaleString('ru')+'. Отмена доступна в истории правок.')
    open.value=false;changes.value++;emit('done')
  }catch(e){
    if(e instanceof Failure&&e.status===409){
      if(original.value)checked.value=undefined
      else reset()
    }
    error.value=(e as Error).message
  }finally{busy.value=false}
}
const stamp=(s:string)=>iso(s)+' '+seconds(s).slice(11,19)
function ruleText(r:Rule){
  const range=r.range
  const instants=range?.basis==='instant'&&range.zone?precisePeriod(range):undefined
  const boundary=(s:string,utc?:string)=>stamp(s)+(utc?' UTC'+offsetText((Date.parse(s+'Z')-Date.parse(utc))/1000):'')
  const period=range?[(range.basis==='wall'?'По часам записи':'По моменту · '+(range.zone||'UTC'+range.offset)),
    'с '+boundary(range.start,instants?.fromAt)+' до '+boundary(range.end,instants?.beforeAt)+' (не включая)']:[]
  return [...period,modes[r.mode],r.mode==='shift'?r.shift:r.mode==='set'?stamp(r.wall):'',
    r.targetZone,r.targetOffset.trim()&&'UTC'+r.targetOffset.trim()].filter(Boolean).join(' · ')
}
function clock(t:RecordedClock){
  return [stamp(t.wall),t.calculatedOffset?'Время из архива':t.recordedZone,
    t.recordedOffset?(t.calculatedOffset?'расчётное ':'')+'UTC'+t.recordedOffset:'смещение неизвестно'].filter(Boolean).join(' · ')
}
function toggle(id:string,s:TimeStatus){
  if(excluded.value.has(id))excluded.value.delete(id)
  else excluded.value.set(id,s)
}
</script>

<template>
  <button class="soft" type="button" :disabled="disabled" @click="start"><Icon name="time" :size="16"/>{{title}}</button>
  <Teleport to="body">
    <Modal v-if="open" :title="preview?'Проверка времени':title" wide :busy="busy" @close="open=false">
      <div v-if="filter" class="bulk-scope">
        <strong>Все страницы выборки</strong>
        <small>{{filterScope(filter,!rules[0]?.range)}}
          <template v-if="filter.asset&&filter.min"> · от <Money :n="filter.min" :asset="filter.asset"/></template>
          <template v-if="filter.asset&&filter.max"> · до <Money :n="filter.max" :asset="filter.asset"/></template>
        </small>
        <small v-if="!preview&&rules[0]?.range">Период задаётся в каждом правиле. Остальные фильтры общие.</small>
      </div>
      <template v-if="!preview">
        <template v-if="!undoVersion">
          <fieldset class="stack time-rule" v-for="(r,i) in rules" :key="i" :disabled="busy">
            <div v-if="rules.length>1" class="between"><strong>Интервал {{i+1}}</strong>
              <button type="button" class="link negative" :disabled="busy" @click="rules.splice(i,1)">Убрать интервал</button>
            </div>
            <TimeRangeInput v-if="r.range" v-model="r.range"/>
            <div v-if="original" class="field">Часовой пояс операции
              <Picker label="Часовой пояс операции" :model-value="r.targetZone" :options="timezones" empty="Только смещение"
                glyph="time" :disabled="busy" @pick="r.targetZone=$event;r.targetOffset=''"/>
              <small v-if="!more"><template v-if="original.lines[0].zone==='archive'&&r.targetZone===zone">Предложен пояс журнала. </template>Показания часов сохранятся, момент UTC пересчитается.</small>
            </div>
            <label v-if="!original||more" class="field">Как изменить время
              <select v-model="r.mode" :disabled="busy">
                <template v-for="(name,key) of modes" :key="key"><option v-if="original||key!=='set'" :value="key">{{name}}</option></template>
              </select>
              <small>{{help[r.mode]}}</small>
            </label>
            <label v-if="r.mode==='set'" class="field">Местные дата и время
              <input v-model="r.wall" type="datetime-local" step="1" :disabled="busy">
            </label>
            <label v-if="r.mode==='shift'" class="field">Поправка ±чч:мм:сс
              <input v-model="r.shift" placeholder="+02:00:00" :disabled="busy">
            </label>
            <div v-if="!original||more||!r.targetZone||r.targetOffset" class="time-range">
              <div v-if="!original" class="field">Целевой пояс
                <Picker label="Целевой пояс" v-model="r.targetZone" :options="timezones" empty="Только смещение" glyph="time" :disabled="busy"/>
              </div>
              <label class="field">Смещение от UTC{{r.targetZone?' (необязательно)':''}}
                <input v-model="r.targetOffset" placeholder="+01:00" :disabled="busy">
              </label>
            </div>
            <small v-if="r.targetZone&&r.targetOffset">Смещение должно подходить к поясу на дату каждой операции.</small>
          </fieldset>
          <button v-if="filter&&rules.length<100" class="link" :disabled="busy" @click="addRange">Добавить интервал</button>
        </template>
        <template v-if="original">
          <p v-if="mismatch" ref="warning" tabindex="-1" class="warn" role="alert">
            Расчёты различаются. Ничего не сохранено.
            <template v-if="item?.status==='same'">По расчёту сервера время и пояс уже совпадают.</template>
            <template v-if="item?.status==='change'">Перед подтверждением сверь время в колонке «На сервере».</template>
          </p>
          <TimeComparison v-if="single" :lines="original.lines" :local="single" :server="mismatch?item:undefined"/>
          <small v-if="!mismatch&&item?.status==='same'" role="status">Время и пояс уже совпадают.</small>
          <small v-if="item?.crossing" class="negative">{{crossing[item.crossing]}} в журнале</small>
          <Notice :error="item?.issue||error"/>
          <div class="flex wrap segment" v-if="item?.offsets">
            <button type="button" v-for="o of item.offsets" :key="o" :disabled="busy" @click="rules[0].targetOffset=o">UTC{{o}}</button>
          </div>
          <label v-if="more" class="field">Причина правки (необязательно)
            <input v-model="reason" :disabled="busy" maxlength="500">
          </label>
          <div class="between wrap">
            <button v-if="!more" type="button" class="link" :disabled="busy" @click="more=true">Дополнительно<Icon name="down" :size="15"/></button>
            <button v-else type="button" class="link" :disabled="busy" @click="open=false">Отмена</button>
            <button type="button" class="primary" :disabled="busy||item?.status!=='change'" @click="apply">{{busy?'Сохраняю…':mismatch&&item?.status==='change'?'Сохранить расчёт сервера':'Сохранить'}}</button>
          </div>
        </template>
        <template v-else>
          <Notice :error="error"/>
          <button type="button" class="primary" :disabled="busy" @click="review()">{{busy?'Проверяю…':'Предпросмотр'}}</button>
        </template>
      </template>
      <template v-else>
        <div class="bulk-scope" role="status">
          <strong>{{undoVersion?'Вернуть прежнее время':'Правка времени'}} · операций — {{preview.total.toLocaleString('ru')}}</strong>
          <template v-if="!undoVersion">
            <small v-for="(r,i) in rules" :key="i">{{rules.length>1?'Интервал '+(i+1)+' · ':''}}{{ruleText(r)}}</small>
          </template>
          <small v-if="preview.crossings.day">В поясе {{zoneName(preview.timezone)}} сменят день — {{preview.crossings.day}}, из них месяц — {{preview.crossings.month}}, год — {{preview.crossings.year}}.</small>
          <small>Показаны часы записи, момент UTC и время просмотра в поясе {{zoneName(preview.timezone)}}.</small>
        </div>
        <div class="flex wrap segment" v-if="preview.total>1">
          <button :disabled="busy" :aria-pressed="!status" @click="review()">Все</button>
          <button v-for="(name,key) in statuses" :key="key" :disabled="busy||!preview.counts[key]" :aria-pressed="status===key"
            @click="review(0,key)">{{name}} · {{preview.counts[key]}}</button>
        </div>
        <div ref="list" class="bulk-preview" :aria-busy="busy">
          <div v-for="(tx,i) of preview.items" :key="tx.id" class="bulk-row">
            <label class="inline">
              <input v-if="tx.status!=='same'" type="checkbox" :checked="!excluded.has(tx.id)&&(!skip||tx.status==='change')"
                :disabled="busy||skip&&tx.status!=='change'" @change="toggle(tx.id,tx.status)">
              <strong>{{offset+i+1}}. {{tx.status==='change'?'Изменится':statuses[tx.status]}}</strong>
              <small v-if="tx.rule&&rules.length>1">Интервал {{tx.rule}}</small>
              <small v-if="tx.crossing" class="negative">{{crossing[tx.crossing]}}</small>
            </label>
            <p v-if="tx.issue" class="warn">{{tx.issue}} {{tx.offsets?.join(' / ')}}</p>
            <template v-for="l in tx.lines" :key="l.id">
              <span>{{singular[l.type]}} · {{path(l.accountId)}} · <Money :n="l.minor" :asset="l.assetId" signed/></span>
              <small>{{[label(l.authorId)||'Без автора',path(l.categoryId||l.sourceId),l.note].filter(Boolean).join(' · ')}}</small>
              <div class="time-range time-diff">
                <template v-for="(t,index) of [l.before,l.after]" :key="index">
                  <div v-if="t" class="field">
                    <strong>{{index?'Станет':'Было'}} · {{clock(t)}}</strong>
                    <span>{{stamp(t.occurredAt)}} UTC</span>
                    <span>В журнале · {{stamp(t.localTime)}}</span>
                  </div>
                </template>
              </div>
            </template>
          </div>
        </div>
        <Pager :total="status?preview.counts[status]:preview.total" :model-value="offset" @update:model-value="review($event,status)"/>
        <label class="inline" v-if="blocked&&preview.counts.change">
          <input type="checkbox" v-model="skip" :disabled="busy">Исключить закрытые и спорные операции ({{blocked}})
        </label>
        <small v-if="blocked&&!ready">Уточни правила или исключи спорные и закрытые операции. Фиксация истории действует и при отмене.</small>
        <label class="field" v-if="selected">Причина правки (необязательно)
          <input v-model="reason" :disabled="busy" maxlength="500">
        </label>
        <Notice :error="error"/>
        <div class="between wrap">
          <button type="button" class="link" :disabled="busy" @click="undoVersion?open=false:reset()">{{undoVersion?'Закрыть':'К правилам'}}</button>
          <button type="button" class="primary" :disabled="busy||!ready" @click="apply">{{busy?'Подожди…':'Применить · '+selected.toLocaleString('ru')}}</button>
        </div>
      </template>
    </Modal>
  </Teleport>
</template>
