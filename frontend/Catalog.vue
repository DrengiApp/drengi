<script setup lang="ts">
import {computed,nextTick,reactive,ref,shallowRef,watch} from 'vue'
import {assetKind,listSearch,cutLabel,items,list,path,prefs,state,toast,today,toggleFold,unitOptions,units,type Choice,type Filters,type Go,type Item} from './model'
import {initial,card,closeCard,details,destination,showCard,useView} from './navigation'
import Account from './Account.vue'
import FavoriteButton from './FavoriteButton.vue'
import MyChoices from './MyChoices.vue'
import CatalogForm from './CatalogForm.vue'
import IconGallery from './IconGallery.vue'
import {useOrder} from './order'
import Currency from './Currency.vue'
import Picker from './Picker.vue'
import {treeLevels,treeRows,type TreeRow} from './tree'
import AccountTreeIcon from './AccountTreeIcon.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
const props=defineProps<{go:Go;initial?:Partial<Filters>}>()
const emit=defineEmits<{receipt:[id:string]}>()
const labels={account:'Счета',category:'Категории',source:'Источники',tag:'Теги',asset:'Валюты'}
const tab=ref<keyof typeof labels>(props.initial?.tab||'account'),search=ref(initial.value.search||''),settings=ref(''),archive=ref(!!initial.value.archive)
const editing=shallowRef<Item>()
const add=ref(false)
const order=reactive(useOrder(reveal,()=>tab.value==='asset',archive))
const movable=(r:TreeRow)=>tab.value==='asset'?!units.value[r.id].main:!r.group&&!items.value[r.id].is_default
const rowName=(r:TreeRow)=>tab.value==='asset'?r.name+' · '+units.value[r.id].code:path(r.id)
const q=computed(()=>listSearch(search.value))
const candidates=computed<Choice[]>(()=>tab.value==='asset'
  ?unitOptions.value.map(a=>({...a,hint:[a.keywords,assetKind(a),'знаков — '+a.scale].filter(Boolean).join(' · ')}))
  :list(tab.value,tab.value==='account'))
const matches=(o:Choice)=>!q.value||q.value.matches(o.name+' '+(o.hint||''))
const hiddenCount=computed(()=>candidates.value.filter(o=>o.hidden&&matches(o)).length)
const rows=computed<TreeRow[]>(()=>{
  const results=candidates.value.filter(o=>(archive.value||!o.hidden)&&matches(o))
  return tab.value==='asset'?results:treeRows(candidates.value,results,q.value?[]:prefs.catalogFolded)
})
const hasBranches=computed(()=>rows.value.some(r=>r.branch))
const asset=ref(''),priceDay=ref(props.initial?.from)
useView(()=>({filters:{tab:tab.value,from:asset.value?priceDay.value:undefined},search:search.value,archive:archive.value}))
watch(tab,()=>{search.value='';archive.value=false})
function reveal(id:string){
  const row=candidates.value.find(o=>o.id===id)
  if(!row)return
  if(!matches(row))search.value=''
  if(tab.value!=='asset'){
    const entry=treeRows(candidates.value,[row],[]).find(o=>o.id===id)
    for(const g of entry?.guides||[])if(prefs.catalogFolded.includes(g.id))toggleFold(prefs.catalogFolded,g.id)
  }
  nextTick(()=>document.getElementById('catalog-'+id)?.scrollIntoView({block:'nearest'}))
}
watch(()=>card.value.item,id=>{
  asset.value=settings.value=''
  if(editing.value)add.value=false
  if(!id)return
  if(tab.value==='asset')asset.value=id
  else if(items.value[id]?.kind==='account')settings.value=id
  else if(items.value[id])start(items.value[id])
},{immediate:true})
function close(){
  add.value=false
  if(card.value.item)closeCard()
}
function start(item?:Item){
  editing.value=item
  add.value=true
}
function saved(id:string){
  close()
  if(tab.value==='asset')search.value=units.value[id].name
  else reveal(id)
  toast('Справочник обновлён')
  if(items.value[id]?.kind==='account'||units.value[id]&&!units.value[id].auto_rate)showCard({item:id})
}
</script>
<template>
  <section class="catalog panel" :style="{'--levels':treeLevels(rows)}">
    <div class="between section-title">
      <h2>Справочники</h2>
      <div class="flex"><IconGallery v-if="tab==='account'" manage/>
        <button class="primary" @click="start()"><Icon name="add"/>Добавить</button>
      </div>
    </div>
    <div class="segment flex wrap">
      <button v-for="(label,k) of labels" :key="k" :aria-pressed="tab===k" @click="tab=k">{{label}}</button>
    </div>
    <div class="flex wrap">
      <div class="searchbox"><Icon name="search"/><input type="search" aria-label="Найти в справочнике" v-model="search" :placeholder="tab==='account'?'Найти счёт':'Поиск'"></div>
      <MyChoices :kind="tab" :options="candidates"/>
      <label class="inline muted micro" v-if="archive||hiddenCount"><input type="checkbox" v-model="archive">Показать скрытые{{q?' ('+hiddenCount+')':''}}</label>
    </div>
    <div class="empty" v-if="!rows.length" role="status">{{hiddenCount?'Есть совпадения в скрытых':'Совпадений нет'}}</div>
    <div v-if="order.dragging&&order.source?.parent" class="root-target">
      <div @dragover.prevent="order.drop=undefined" @drop.prevent="order.move(null)"><Icon name="up"/>В корень</div>
    </div>
    <div class="catalog-item" v-for="r of rows" :key="r.id" :id="'catalog-'+r.id" :style="{'--depth':r.guides?.length||0}"
      :draggable="movable(r)&&!q&&!order.busy"
      :data-drop="order.drop?.id===r.id?order.drop.edge:undefined"
      :class="{folder:r.branch||r.folder,child:r.guides?.length,dragging:order.dragging&&order.source?.id===r.id}"
      @dragstart="order.start(r.id,$event)" @dragover="order.over($event,r.id)"
      @drop.prevent="order.place(r.id)" @dragend="order.end()">
      <span v-if="r.guides?.length" class="twigs" aria-hidden="true"><i v-for="g of r.guides" :key="g.id" :class="{trunk:g.trunk}"></i></span>
      <button v-if="r.branch" :disabled="!!q" class="iconbtn fold" :aria-label="r.name" :aria-expanded="!r.folded" @click="toggleFold(prefs.catalogFolded,r.id)">
        <Icon :name="r.folded?'next':'down'" :size="16"/>
      </button>
      <span v-else-if="hasBranches" class="tree-mark" aria-hidden="true"></span>
      <AccountTreeIcon v-if="tab==='account'" :row="r"/>
      <div class="catalog-main">
        <div class="row-info">
          <strong>{{r.name}} <span class="pill" v-if="r.hidden">Архив</span><small v-if="tab==='asset'&&units[r.id]?.main"> · Основная</small></strong>
          <small v-if="r.hint">{{r.hint}}</small>
          <small v-if="tab==='account'&&items[r.id]?.through" class="mint">Сверено по {{cutLabel(items[r.id].through!)}}</small>
        </div>
        <a v-if="tab==='account'&&items[r.id]?.kind==='account'" class="link" title="Выписка"
          :aria-label="'Выписка · '+rowName(r)" v-bind="destination('statement',{account:r.id})">
          <Icon name="sheet" :size="16"/><span>Выписка</span>
        </a>
        <a v-else-if="!r.folder" class="link" title="В журнал" :aria-label="'В журнал · '+rowName(r)"
          v-bind="destination('journal',{[tab==='asset'?'asset':tab==='tag'?'tag':'ref']:r.id})">
          <Icon name="list" class="journal-icon"/><span class="inline">В журнал<Icon name="next" :size="14"/></span>
        </a>
      </div>
      <FavoriteButton v-if="!r.group" :kind="tab" :id="r.id"/>
      <span v-if="!r.group&&!movable(r)" class="iconbtn favorite" inert></span>
      <a v-if="!r.group" class="iconbtn" title="Настроить" v-bind="details({item:r.id})"
        :aria-label="'Настроить '+rowName(r)"><Icon name="settings"/></a>
      <button v-if="movable(r)" class="iconbtn grip" :disabled="order.busy"
        :aria-label="'Переместить '+rowName(r)" title="Переместить" @click="order.start(r.id)"><Icon name="grip"/></button>
      <span v-else-if="!r.group" class="iconbtn grip" inert></span>
    </div>
    <button v-if="tab==='account'&&state?.viewer.admin" class="link muted" @click="go('settlements',{account:''})">
      <Icon name="settlements" :size="17"/>Связать долговой счёт по ссылке
    </button>
    <Modal v-if="order.source&&!order.dragging" :title="'Переместить · '+order.source.name" :busy="order.busy" @close="order.end">
      <div class="field" v-if="order.parents.length"><span>{{tab==='account'?'Папка':'Родитель'}}</span>
        <Picker v-model="order.parent" :options="order.parents" show-all label="Куда переместить" empty="В корне" :glyph="tab==='account'?'folder':undefined" @pick="order.before=''"/>
      </div>
      <div class="field"><span>Поставить перед</span>
        <Picker v-model="order.before" :options="order.neighbors" show-all label="Поставить перед" empty="В конце"/>
      </div>
      <Notice :error="order.error"/>
      <button class="primary" :disabled="order.busy" @click="order.move(order.parent||null,order.before||null)">Переместить</button>
    </Modal>
    <Currency v-if="asset&&units[asset]" :asset="asset" :day="priceDay||today" @date="priceDay=$event" @close="close"/>
    <Account v-if="settings&&items[settings]" :account="settings" @saved="reveal" @close="close" @receipt="emit('receipt',$event)"
      @settlements="go('settlements',{account:$event})"/>
    <CatalogForm v-if="add" :key="editing?.id" :kind="tab" :editing="editing" @close="close" @saved="saved"/>
  </section>
</template>
