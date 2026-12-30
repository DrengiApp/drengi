<script setup lang="ts">
import {computed,ref,shallowRef} from 'vue'
import {api,archivedBy,bootstrap,changes,Failure,iso,items,label,list,path,requestKey,singular,state,toast,today,unitOptions,units,
  type Asset,type BulkPlan,type Filters,type Item,type Line,type ObjKind} from './model'
import {currency,filterScope} from './useFilters'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Notice from './Notice.vue'
import Pager from './Pager.vue'
import Picker from './Picker.vue'
import TagInput from './TagInput.vue'
import TimeEdit from './TimeEdit.vue'

const p=defineProps<{item?:Item|Asset;filter?:Filters;disabled?:boolean;precise?:boolean;range?:Filters['interval']}>()
const emit=defineEmits<{done:[]}>()
const actions={
  category:'Заменить категорию расходов',source:'Заменить источник доходов',tagAdd:'Добавить тег',tagRemove:'Убрать тег',
  asset:'Заменить валюту',assetOut:'Валюта списания в переводах и обменах',assetIn:'Валюта зачисления в переводах и обменах',
  account:'Заменить счёт',accountOut:'Счёт списания в переводах',accountIn:'Счёт зачисления в переводах',comment:'Дописать комментарий',
}
const captions={asset:'Валюта',account:'Счёт',source:'Источник',category:'Категория',tag:'Тег',folder:'Папка',author:'Автор'}
const links={children:'Вложенных элементов',fee:'Категория комиссии бюджета',prices:'Ручных курсов',rules:'Правил курсов',accounts:'Настроек счетов'}
const open=ref(false),busy=ref(false),error=ref(''),offset=ref(0)
const field=ref<keyof typeof actions>('category'),value=ref(''),combine=ref(false)
const filter=shallowRef<Filters>(),plan=shallowRef<BulkPlan>()
const request=requestKey()
const kind=computed<ObjKind|'asset'>(()=>p.item?('kind' in p.item?p.item.kind:'asset'):
  field.value.startsWith('asset')?'asset':field.value.startsWith('account')?'account':
  field.value==='source'?'source':field.value==='category'?'category':'tag')
const duplicate=computed(()=>{
  const f=filter.value
  if(!f||field.value!=='asset'||!f.asset||f.from!=='1900-01-01'||f.to<today.value||
    f.min||f.max||f.ref||f.account||f.tag||f.exceptions||f.kind||f.type||f.author||f.text?.trim()||
    f.timeBasis||f.recordedZone||f.recordedOffset)return
  const a=units.value[f.asset]
  return a&&!a.main?a:undefined
})
const source=computed(()=>p.item||(combine.value?duplicate.value:undefined))
function title(o?:Item|Asset){
  if(!o)return 'Элемент недоступен'
  return 'code' in o?currency(o):path(o.id)+(archivedBy.value.has(o.id)?' · архив':'')
}
const options=computed(()=>{
  const from=source.value
  if(kind.value==='asset')return unitOptions.value.filter(c=>!from||('code' in from&&c.id!==from.id&&
    c.crypto===from.crypto&&(!c.instrument||!from.instrument||c.instrument===from.instrument)))
  return list(kind.value).filter(row=>{
    if(!from||!('kind' in from))return true
    const o=items.value[row.id]
    if(o.is_default&&state.value!.objects.some(child=>child.parent===from.id))return false
    if(o.debt!==from.debt||(from.kind==='folder'&&o.excluded!==from.excluded))return false
    for(let n:Item|undefined=o;n;n=n.parent?items.value[n.parent]:undefined)if(n.id===from.id)return false
    return true
  })
})
const target=computed(()=>kind.value==='asset'?units.value[value.value]:items.value[value.value])
const ready=computed(()=>field.value==='comment'?!p.item&&!!value.value.trim():options.value.some(o=>o.id===value.value))
function reset(){
  value.value=field.value==='tagRemove'?filter.value?.tag||'':''
  combine.value=false;error.value=''
}
function start(){
  filter.value=p.filter&&{...p.filter}
  const f=filter.value
  field.value=f?.asset?'asset':f?.tag?'tagRemove':(f?.kind||f?.type)==='income'||items.value[f?.ref||'']?.kind==='source'?'source':
    f?.account&&!f.ref?'account':'category'
  plan.value=undefined;reset();open.value=true
}
function payload(){
  if(source.value)return {merge:source.value.id,field:kind.value,value:value.value}
  const {asc,mode,tab,target,...selection}=filter.value!
  return {filter:selection,field:field.value,value:value.value}
}
async function run(apply=false,page=0){
  if(busy.value||!ready.value||(apply&&!plan.value))return
  busy.value=true;error.value=''
  try{
    const body={...payload(),token:plan.value?.token}
    if(apply){
      await api('bulk',request(body))
      const n=plan.value!.operations
      open.value=false
      await bootstrap();changes.value++
      toast(('merge' in body?'Объединено. ':'')+'Изменено операций — '+n.toLocaleString('ru'))
      emit('done')
    }else{
      plan.value=await api('bulkPreview',{...body,offset:page})
      offset.value=page
    }
  }catch(e){
    error.value=(e as Error).message
    if(e instanceof Failure&&e.status===409)plan.value=undefined
  }finally{busy.value=false}
}
function describe(row:Line){
  switch(kind.value){
    case 'category':case 'source':return path(row.ref)||'Без статьи'
    case 'account':return path(row.account)
    case 'tag':return field.value==='comment'?row.note||'Без комментария':row.tags.map(t=>path(t)).join(' · ')||'Без тегов'
    case 'asset':return units.value[row.asset]?.code+(units.value[row.asset]?.hidden?' · архив':'')
  }
}
</script>

<template>
  <button v-if="item" type="button" class="link" :disabled="disabled||!options.length||('main' in item&&item.main)"
    :title="'main' in item&&item.main?'Основную валюту можно только оставить':!options.length?'Нет подходящей пары':undefined"
    @click="start">Объединить</button>
  <button v-else class="iconbtn bulk-trigger" type="button" title="Действия со списком" aria-label="Действия со списком"
    :disabled="disabled||!p.filter" @click="start"><Icon name="edit" :size="17"/><span>Действия</span></button>
  <Teleport to="body">
    <Modal v-if="open" :title="plan?'Проверка изменений':item?'Объединение':'Действия со списком'" :wide="!!plan" :busy="busy" @close="open=false">
      <div v-if="!source&&filter" class="bulk-scope">
        <strong>Все страницы выборки</strong>
        <small>{{filterScope(filter)}}
          <template v-if="filter.asset">
            <template v-if="filter.min"> · от <Money :n="filter.min" :asset="filter.asset"/></template>
            <template v-if="filter.max"> · до <Money :n="filter.max" :asset="filter.asset"/></template>
          </template>
        </small>
      </div>
      <template v-if="!plan">
        <TimeEdit v-if="precise&&filter&&!source" :filter="filter" :range="range" :disabled="busy" @done="open=false;emit('done')"/>
        <label v-if="!item" class="field">Действие
          <select v-model="field" :disabled="busy" @change="reset"><option v-for="(name,key) in actions" :value="key" :key="key">{{name}}</option></select>
        </label>
        <label v-if="duplicate" class="inline"><input v-model="combine" type="checkbox" :disabled="busy" @change="error=''">Объединить валюты и удалить дубль</label>
        <div v-if="source" class="bulk-scope"><small>Удалить после объединения</small><strong>{{title(source)}}</strong></div>
        <div v-if="!item&&field==='comment'" class="field">Текст для новой строки
          <TagInput v-model="value" :disabled="busy" label="Текст для новой строки" @update:model-value="error=''"/>
        </div>
        <div v-else class="field">
          {{source?'Оставить':captions[kind]}}
          <Picker :create="source||field==='tagRemove'||kind==='author'?undefined:kind" v-model="value" :label="source?'Оставить':captions[kind]" :options="options" :disabled="busy" @pick="error=''"/>
        </div>
        <small v-if="source">Во всём бюджете, включая начальные остатки и будущие операции. Сохранятся свойства выбранного элемента.</small>
        <small v-if="kind==='asset'">Суммы останутся прежними. Курс не применяется.</small>
        <Notice :error="error"/>
        <button type="button" class="primary" :disabled="busy||!ready" @click="run()">{{busy?'Проверяю…':'Предпросмотр'}}</button>
      </template>
      <template v-else>
        <div class="bulk-scope" role="status">
          <strong v-if="source">«{{title(source)}}» → «{{title(target)}}»</strong>
          <strong v-else>{{actions[field]}}<template v-if="field!=='comment'"> · {{title(target)}}</template></strong>
          <small v-if="source">Во всём бюджете. Из справочника удалится «{{title(source)}}».</small>
          <small v-if="source&&kind==='account'&&items[source.id]?.debt" class="warn">Связи обоих счетов разорвутся. Останутся подтверждения только у сохраняемого счёта.</small>
          <small v-if="kind==='asset'">Без пересчёта по курсу</small>
          <div>Операций <b>{{plan.operations.toLocaleString('ru')}}</b><template v-if="!source"> из {{plan.matched.toLocaleString('ru')}}</template> · позиций <b>{{plan.lines.toLocaleString('ru')}}</b></div>
          <small v-if="plan.openings">В том числе начальных остатков — {{plan.openings}}</small>
          <template v-for="(name,key) in links" :key="key"><small v-if="plan.links[key]">{{name}} — {{plan.links[key]}}</small></template>
        </div>
        <div v-if="plan.lines" class="bulk-preview" :key="offset" tabindex="0" role="region" aria-label="Было и станет">
          <div v-for="([a,b],i) in plan.rows" :key="a.id" class="bulk-row">
            <small>{{offset+i+1}}. <template v-if="a.kind!=='opening'">{{iso(a.when)}} · {{a.when.slice(11,precise?19:16)}} · </template>{{singular[a.kind]}}
              <template v-if="kind!=='account'"> · {{label(a.account)}}</template>
              <template v-if="a.ref&&kind!=='category'&&kind!=='source'"> · {{path(a.ref)}}</template>
              <template v-if="kind!=='asset'"> · <Money :n="a.minor" :asset="a.asset" signed/></template>
            </small>
            <small v-if="a.note&&field!=='comment'">{{a.note}}<template v-if="a.note!==b.note"> → <b>{{b.note||'Без комментария'}}</b></template></small>
            <div class="bulk-diff">
              <span class="muted"><template v-if="kind==='asset'"><Money :n="a.minor" :asset="a.asset" signed/> · </template>{{describe(a)}}</span>
              <span aria-hidden="true">→</span>
              <strong class="accent"><template v-if="kind==='asset'"><Money :n="b.minor" :asset="b.asset" signed/> · </template>{{describe(b)}}</strong>
            </div>
          </div>
        </div>
        <p v-else-if="!source" role="status">Нет подходящих позиций для изменения.</p>
        <Pager :model-value="offset" :total="plan.lines" @update:model-value="run(false,$event)"/>
        <Notice :error="error"/>
        <div class="between wrap">
          <button type="button" class="link muted" :disabled="busy" @click="plan=undefined;error=''">Изменить</button>
          <button v-if="source||plan.lines" type="button" :class="source?'danger':'primary'" :disabled="busy" @click="run(true)">
            {{busy?'Подожди…':source?'Объединить и удалить':'Применить'}}
          </button>
        </div>
      </template>
    </Modal>
  </Teleport>
</template>
