<script setup lang="ts">
import {computed,nextTick,ref,useId,watch} from 'vue'
import {archivedBy,clean,excludedFolder,favoriteAccounts,icon,items,prefs,toggleFold,type Choice} from './model'
import {treeRows,type TreeRow} from './tree'
import AccountFavorite from './AccountFavorite.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

const p=defineProps<{options:Choice[];label:string;empty?:string;placeholder?:string;preferred?:string[];glyph?:string;small?:boolean;disabled?:boolean;quickSubmit?:boolean;showAll?:boolean}>()
const model=defineModel<string>()
const selection=defineModel<string[]>('selection')
const chosen=computed(()=>selection.value??[model.value])
const emit=defineEmits<{pick:[value:string];confirm:[]}>()
const input=ref<HTMLInputElement>(), trigger=ref<HTMLButtonElement>()
const selected=computed(()=>p.options.find(o=>o.id===model.value))
const caption=computed(()=>selected.value?.name||p.empty||p.placeholder||'Выбрать')
const open=defineModel<boolean>('open',{default:false})
const id=useId(), text=ref(''), current=ref(0), all=ref(false)
const query=computed(()=>clean(text.value))
const terms=(o:Choice)=>o.keywords||o.hint||''
const matches=computed(()=>query.value?p.options.filter(o=>clean(o.name+' '+terms(o)).includes(query.value)):p.options)
const hidden=(o:Choice)=>o.hidden&&!p.showAll&&!selection.value?.includes(o.id)
const hiddenCount=computed(()=>matches.value.filter(hidden).length)
const keyboard=ref(false)
const tree=computed(()=>p.options.some(o=>'parent' in o && items.value[o.id]?.kind!=='author'))
const accountTree=computed(()=>tree.value && !p.showAll && p.options.some(o=>items.value[o.id]?.kind==='account'))
// Фиксируем порядок до закрытия, чтобы можно было отметить подряд несколько строк.
const favorites=ref<string[]>([])
const searchFolds=ref<string[]>([])
const folds=computed(()=>query.value?searchFolds.value:prefs.pickerFolded)
const visible=computed(()=>{
  const rest=matches.value.filter(o=>all.value||!hidden(o))
  const search=query.value
  if(search) {
    const score=(o:Choice)=>{
      const names=clean(o.name).split(' · ')
      if(names.includes(search))return 3
      if(clean(terms(o)).split(' · ').includes(search))return 2
      return names.some(t=>t.startsWith(search))?1:0
    }
    rest.sort((a,b)=>score(b)-score(a))
  }
  return rest
})
const rows=computed<TreeRow[]>(()=>{
  const top:Choice[]=[]
  if(p.empty && !query.value)top.push({id:'',name:p.empty})
  if(tree.value)return [...top,...treeRows(p.options,visible.value,folds.value,favorites.value)]
  if(!query.value && p.preferred) {
    for(const id of new Set(p.preferred)){
      const o=p.options.find(x=>x.id===id && !x.hidden && !x.disabled)
      if(o)top.push(o)
    }
  }
  return [...top,...visible.value.filter(o=>!top.some(t=>t.id===o.id))]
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
  favorites.value=accountTree.value?favoriteAccounts.value.filter(id=>!archivedBy.value.has(id)):[]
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
defineExpose({start})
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
function pick(row?:TreeRow, keyboard=false){
  if(!row||row.disabled)return
  if(row.group)return fold(row)
  const ids=selection.value
  if(ids)selection.value=ids.includes(row.id)?ids.filter(id=>id!==row.id):[...ids,row.id]
  else model.value=row.id
  emit('pick',row.id);open.value=false
  nextTick(()=>{trigger.value?.focus({preventScroll:true});accepted=keyboard})
}
</script>
<template>
  <button type="button" ref="trigger" class="picker" :class="{small,placeholder:!selected}" :disabled="disabled"
    :aria-label="label+' · '+caption" :aria-description="selected?.keywords||undefined" aria-haspopup="dialog" :title="selected?.hint?label+' · '+selected.hint:label"
    @click="start()" @keydown="type" @blur="accepted=false">
    <img v-if="icon(selected?.icon)" :src="icon(selected?.icon)" alt=""><Icon v-else-if="glyph" :name="model===excludedFolder.id?'mask':glyph" :size="17"/>
    <span>{{caption}}</span><Icon name="down" :size="15"/>
  </button>
  <Modal v-if="open" class="choice-modal" :title="label" @close="open=false">
    <div class="searchbox"><Icon name="search"/><input type="search" ref="input" autofocus autocomplete="off" :aria-label="'Найти · '+label"
       role="combobox" aria-expanded="true" :aria-haspopup="tree?'tree':'listbox'" :aria-controls="id" :aria-activedescendant="rows[current]&&(keyboard||chosen.includes(rows[current].id))?id+'-'+current:undefined" placeholder="Начни вводить название" v-model="text"
       @input="all=false;position()" @keydown.left="horizontal" @keydown.right="horizontal" @keydown.down.prevent="step(1)" @keydown.up.prevent="step(-1)"
       @keydown.enter.stop.prevent="!$event.isComposing && pick(rows[current],true)"/></div>
    <div class="pick-list" :role="tree?'tree':'listbox'" :id="id" :aria-label="label" :aria-multiselectable="selection?true:undefined">
      <component v-for="(r,i) of rows" :is="accountTree?'div':'button'" :type="accountTree?undefined:'button'" class="pick-value"
        :key="r.id" :id="id+'-'+i" :class="{cursor:keyboard&&i===current}" :disabled="r.disabled"
        :aria-labelledby="accountTree?id+'-name-'+i+(r.hidden?' '+id+'-archive-'+i:''):undefined"
        :aria-selected="r.group?undefined:chosen.includes(r.id)" :aria-description="r.keywords||undefined" :role="tree?'treeitem':'option'" tabindex="-1" @mousedown.prevent @click="pick(r)"
        :aria-level="tree?(r.guides?.length||0)+1:undefined" :aria-expanded="r.branch?!r.folded:undefined">
        <template v-if="tree">
          <span v-if="r.guides?.length" class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
          <span v-if="r.branch" class="tree-handle" aria-hidden="true" @click.stop="fold(r)">
            <Icon :name="r.folded?'next':'down'" :size="17"/>
          </span>
          <span v-else class="tree-handle" aria-hidden="true"></span>
        </template>
        <img v-if="icon(r.icon)" :src="icon(r.icon)" alt="">
        <Icon v-else-if="r.folder||r.id===excludedFolder.id" :name="r.id===excludedFolder.id?'mask':'folder'" :size="17"/>
        <span class="choice-name" :id="accountTree?id+'-name-'+i:undefined">{{r.name}}<small v-if="r.hint">{{r.hint}}</small></span>
        <small v-if="r.hidden" class="pill" :id="id+'-archive-'+i">Архив</small>
        <Icon v-if="chosen.includes(r.id)" name="check" class="accent"/>
        <AccountFavorite v-if="accountTree&&items[r.id]" :id="r.id" :tabindex="i===Math.max(0,current)?0:-1"/>
      </component>
      <p class="empty" v-if="!rows.length">Совпадений нет</p>
    </div>
    <label v-if="hiddenCount" class="inline muted micro"><input type="checkbox" v-model="all" @change="position">Показать скрытые{{query?' ('+hiddenCount+')':''}}</label>
  </Modal>
</template>
