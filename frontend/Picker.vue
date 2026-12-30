<script setup lang="ts">
import {computed,nextTick,ref,useId,watch} from 'vue'
import {archivedBy,canFavorite,listSearch,excludedFolder,favoriteIds,icon,items,mainAsset,prefs,toggleFold,type Choice,type FavoriteKind} from './model'
import {treeLevels,treeRows,type TreeRow} from './tree'
import {forAsset,type CatalogKind,type Creation} from './catalog'
import CatalogForm from './CatalogForm.vue'
import AccountTreeIcon from './AccountTreeIcon.vue'
import FavoriteButton from './FavoriteButton.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

const p=withDefaults(defineProps<{
  options:Choice[];label:string;empty?:string;placeholder?:string;preferred?:string[];glyph?:string
  action?:'link'|'icon';small?:boolean;disabled?:boolean;quickSubmit?:boolean;showAll?:boolean
  create?:CatalogKind;debt?:boolean;allowFolder?:boolean;assetRules?:string[]
}>(),{debt:undefined})
const model=defineModel<string>()
const selection=defineModel<string[]>('selection')
const chosen=computed(()=>selection.value??[model.value])
const emit=defineEmits<{pick:[value:string];confirm:[]}>()
const input=ref<HTMLInputElement>(), trigger=ref<HTMLButtonElement>()
const selected=computed(()=>p.options.find(o=>o.id===model.value))
const caption=computed(()=>selected.value?.name||p.empty||p.placeholder||'Выбрать')
const open=defineModel<boolean>('open',{default:false})
const id=useId(), text=ref(''), current=ref(0), all=ref(false)
const query=computed(()=>listSearch(text.value))
const matches=computed(()=>query.value?.ranked(p.options,o=>o.keywords||o.hint)??p.options)
const hidden=(o:Choice)=>o.hidden&&!p.showAll&&!selection.value?.includes(o.id)
const hiddenCount=computed(()=>matches.value.filter(hidden).length)
const newLabel={asset:'Создать валюту',account:'Создать счёт',folder:'Создать папку',
  category:'Создать категорию',source:'Создать источник',tag:'Создать тег'}
const create=computed(()=>{
  const rules=p.assetRules
  if(rules?.length&&!rules.includes('crypto')&&!rules.includes('fiat'))return
  return p.create
})
const cryptoOnly=computed(()=>{
  const rules=p.assetRules||[]
  if(rules.includes('crypto')!==rules.includes('fiat'))return rules.includes('crypto')
})
// Сначала ищем в своём бюджете, включая архив. Подсказки из общего каталога только открывают форму.
const suggestions=computed(()=>create.value==='asset'&&query.value&&!matches.value.length?
  query.value.ranked(forAsset(cryptoOnly.value),o=>o.hint):[])
const offerCreation=computed(()=>create.value && query.value && !suggestions.value.length && !hiddenCount.value &&
  !matches.value.some(o=>o.name.toLowerCase()===text.value.trim().toLowerCase()))
const creating=ref<Creation>()
let scrollTop=0
function startCreate(instrument?:string){
  scrollTop=document.getElementById(id)?.scrollTop||0
  creating.value={name:text.value.trim(),instrument,debt:p.debt,allowFolder:p.allowFolder,crypto:cryptoOnly.value}
}
function back(){
  creating.value=undefined
  nextTick(()=>{
    input.value?.focus({preventScroll:true})
    const list=document.getElementById(id)
    if(list)list.scrollTop=scrollTop
  })
}
const keyboard=ref(false)
const tree=computed(()=>p.options.some(o=>'parent' in o && items.value[o.id]?.kind!=='author'))
const accountTree=computed(()=>tree.value && p.options.some(o=>['account','folder'].includes(items.value[o.id]?.kind)))
const catalogs=computed<FavoriteKind[]>(()=>{
  if(p.showAll)return []
  if(!tree.value)return p.options[0]&&'main' in p.options[0]?['asset']:[]
  const kinds=new Set(p.options.map(o=>items.value[o.id]?.kind))
  return (['account','category','source','tag'] as const).filter(kind=>kinds.has(kind))
})
const stars=computed(()=>catalogs.value.length>0)
// В фильтрах категории и источники выбираются в одном дереве.
const catalog=(r:TreeRow)=>catalogs.value.length===1?catalogs.value[0]:items.value[r.id]?.kind==='source'?'source':'category'
// Фиксируем порядок до закрытия, чтобы можно было отметить подряд несколько строк.
const favorites=ref<string[]>([])
const searchFolds=ref<string[]>([])
const folds=computed(()=>query.value?searchFolds.value:prefs.pickerFolded)
const visible=computed(()=>matches.value.filter(o=>all.value||!hidden(o)))
const rows=computed<TreeRow[]>(()=>{
  if(suggestions.value.length)return suggestions.value
  const top:Choice[]=[]
  if(p.empty && !query.value)top.push({id:'',name:p.empty})
  if(tree.value)return [...top,...treeRows(p.options,visible.value,folds.value,favorites.value)]
  if(!query.value && (p.preferred||favorites.value.length)){
    const rest=new Map(visible.value.map(o=>[o.id,o]))
    for(const id of [mainAsset.value,...favorites.value,...(p.preferred||[])]){
      const o=rest.get(id)
      if(o&&!o.hidden&&!o.disabled){top.push(o);rest.delete(id)}
    }
    return [...top,...rest.values()]
  }
  return [...top,...visible.value]
})
const starIndex=computed(()=>{
  const row=rows.value[current.value]
  return row&&canFavorite(catalog(row),row.id)?current.value:rows.value.findIndex(r=>canFavorite(catalog(r),r.id))
})
function scroll(){
  nextTick(()=>document.getElementById(id+'-'+Math.max(0,current.value))?.scrollIntoView({block:'nearest'}))
}
// Autofocus opens the keyboard after the list has already positioned its selection.
watch(open,(shown,_,cleanup)=>{
  if(!shown)return
  window.visualViewport?.addEventListener('resize',scroll)
  cleanup(()=>window.visualViewport?.removeEventListener('resize',scroll))
})
function position(){
  searchFolds.value=[]
  const target=query.value?visible.value[0]?.id:chosen.value.at(-1)
  current.value=!query.value && favorites.value.length ? -1 : Math.max(0,rows.value.findIndex(o=>o.id===target))
  keyboard.value=!!query.value
  scroll()
}
async function start(seed=''){
  text.value=seed;all.value=false;open.value=true
  const ids=catalogs.value.flatMap(favoriteIds)
  if(tree.value)favorites.value=ids.filter(id=>!archivedBy.value.has(id))
  else {
    const available=new Set(p.options.filter(o=>!o.hidden&&!o.disabled).map(o=>o.id))
    favorites.value=ids.filter(id=>available.has(id))
  }
  if(tree.value && !favorites.value.length && chosen.value.some(Boolean) && !seed && prefs.pickerFolded.length){
    for(const row of treeRows(p.options,visible.value,[])){
      if(!chosen.value.includes(row.id))continue
      for(const g of row.guides||[])if(prefs.pickerFolded.includes(g.id))toggleFold(prefs.pickerFolded,g.id)
    }
  }
  position()
  await nextTick()
  input.value?.focus()
}
let accepted=false
function type(e:KeyboardEvent){
  if(e.key==='Enter' && p.quickSubmit && accepted && !e.isComposing){
    e.preventDefault()
    if(!e.repeat){ accepted=false;emit('confirm') }
    return
  }
  if(e.key==='ArrowDown'||e.key==='ArrowUp'||(e.key.length===1 && e.key!==' ' && !e.metaKey && !e.altKey && !e.ctrlKey && !e.isComposing)){
    e.preventDefault();start(e.key.length===1?e.key:'')
  }
}
function step(n:number){
  const count=rows.value.length
  if(!count)return
  keyboard.value=true
  current.value=current.value<0 && n<0?count-1:(count+current.value+n)%count
  scroll()
}
function fold(row:TreeRow){
  if(!row.branch)return
  current.value=rows.value.indexOf(row)
  toggleFold(folds.value,row.id)
  scroll()
}
function horizontal(e:KeyboardEvent){
  const row=rows.value[current.value]
  if(!tree.value||text.value||!row)return
  e.preventDefault()
  keyboard.value=true
  const right=e.key==='ArrowRight'
  if(row.branch && right===row.folded)fold(row)
  else if(right && row.branch)step(1)
  else if(!right && row.guides?.length){
    const parent=rows.value.findIndex(o=>o.id===row.guides?.at(-1)?.id)
    if(parent>=0)step(parent-current.value)
  }
}
function enter(e:KeyboardEvent){
  if(e.isComposing||e.repeat)return
  if(!rows.value.length&&offerCreation.value)startCreate()
  else pick(rows.value[current.value],true)
}
function pick(row?:TreeRow, keyboard=false){
  if(!row||row.disabled)return
  if(row.group)return fold(row)
  if(suggestions.value.length)return startCreate(row.id)
  select(row.id,keyboard)
}
function select(value:string,keyboard=false){
  const ids=selection.value
  if(!ids)model.value=value
  else if(!ids.includes(value))selection.value=[...ids,value]
  else if(!creating.value)selection.value=ids.filter(id=>id!==value)
  creating.value=undefined
  open.value=false
  nextTick(()=>{trigger.value?.focus({preventScroll:true});accepted=keyboard})
  emit('pick',value)
}
</script>
<template>
  <button type="button" ref="trigger" :class="action==='icon'?'iconbtn':action==='link'?'link muted':['picker',{small,placeholder:!selected}]" :disabled="disabled"
    :aria-label="action?label:label+' · '+caption" :aria-description="selected?.keywords||undefined" aria-haspopup="dialog" :title="selected?.hint?label+' · '+selected.hint:label"
    @click="start()" @keydown="type" @blur="accepted=false">
    <img v-if="icon(selected?.icon)" :src="icon(selected?.icon)" alt=""><Icon v-else-if="glyph" :name="model===excludedFolder.id?'mask':glyph" :size="17"/>
    <span v-if="action!=='icon'">{{caption}}</span><Icon v-if="!action" name="down" :size="15"/>
  </button>
  <CatalogForm v-if="open&&create&&creating" :kind="create" :seed="creating" @close="back" @saved="select"/>
  <Modal v-else-if="open" class="choice-modal" :title="label" @close="open=false">
    <template #actions v-if="create">
      <button class="iconbtn chosen" type="button" :title="newLabel[create]" :aria-label="newLabel[create]"
        @click="startCreate(suggestions.length===1?suggestions[0].id:undefined)"><Icon name="add"/></button>
    </template>
    <div class="searchbox"><Icon name="search"/><input type="search" ref="input" autofocus autocomplete="off" :aria-label="'Найти · '+label"
       role="combobox" aria-expanded="true" :aria-haspopup="tree?'tree':'listbox'" :aria-controls="id" :aria-activedescendant="rows[current]&&(keyboard||chosen.includes(rows[current].id))?id+'-'+current:undefined" placeholder="Начни вводить название" v-model="text"
       @input="position()" @keydown.left="horizontal" @keydown.right="horizontal" @keydown.down.prevent="step(1)" @keydown.up.prevent="step(-1)"
       @keydown.enter.stop.prevent="enter"/></div>
    <div class="pick-list" :style="{'--levels':treeLevels(rows)}" :role="tree?'tree':'listbox'" :id="id" :aria-label="label" :aria-multiselectable="selection?true:undefined">
      <component v-for="(r,i) of rows" :is="stars?'div':'button'" :type="stars?undefined:'button'" class="pick-value"
        :key="r.id" :id="id+'-'+i" :class="{cursor:keyboard&&i===current}" :disabled="r.disabled"
        :aria-labelledby="stars?id+'-name-'+i+(r.hidden?' '+id+'-archive-'+i:''):undefined"
        :aria-selected="r.group?undefined:chosen.includes(r.id)" :aria-description="r.keywords||undefined" :role="tree?'treeitem':'option'" tabindex="-1" @mousedown.prevent @click="pick(r)"
        :aria-level="tree?(r.guides?.length||0)+1:undefined" :aria-expanded="r.branch?!r.folded:undefined">
        <template v-if="tree">
          <span v-if="r.guides?.length" class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
          <span v-if="r.branch" class="tree-handle" aria-hidden="true" @click.stop="fold(r)">
            <Icon :name="r.folded?'next':'down'" :size="17"/>
          </span>
          <span v-else class="tree-handle" aria-hidden="true"></span>
        </template>
        <AccountTreeIcon v-if="accountTree||r.id===excludedFolder.id" :row="r"/>
        <img v-else-if="icon(r.icon)" :src="icon(r.icon)" alt="">
        <Icon v-if="suggestions.length" name="add" class="accent"/>
        <span class="choice-name" :id="stars?id+'-name-'+i:undefined"><template v-if="suggestions.length">Добавить </template>{{r.name}}<small v-if="r.hint">{{r.hint}}</small></span>
        <small v-if="r.hidden" class="pill" :id="id+'-archive-'+i">Архив</small>
        <Icon v-if="chosen.includes(r.id)" name="check" class="accent"/>
        <FavoriteButton v-if="stars&&!suggestions.length" :kind="catalog(r)" :id="r.id" :tabindex="i===starIndex?0:-1"/>
      </component>
      <p class="empty" v-if="!rows.length" role="status">{{hiddenCount?'Есть совпадения в скрытых':'Совпадений нет'}}</p>
      <button v-if="create&&offerCreation"
        type="button" class="link pick-create" @click="startCreate()"><Icon name="add" :size="17"/>{{newLabel[create]}}</button>
    </div>
    <label v-if="all||hiddenCount" class="inline muted micro"><input type="checkbox" v-model="all" @change="position">Показать скрытые{{query?' ('+hiddenCount+')':''}}</label>
  </Modal>
</template>
