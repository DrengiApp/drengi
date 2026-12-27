<script setup lang="ts">
import {computed,nextTick,reactive,ref,shallowRef,watch} from 'vue'
import {api,archivedBy,assetKind,bootstrap,changes,clean,cutLabel,excludedFolder,icon,instruments,items,list,parentsFor,path,placement,prefs,requestKey,state,toast,today,toggleFold,unitOptions,units,type Choice,type Filters,type Go,type Item} from './model'
import {initial,card,closeCard,details,destination,protect,showCard,useView} from './navigation'
import Account from './Account.vue'
import FavoriteButton from './FavoriteButton.vue'
import MyChoices from './MyChoices.vue'
import CatalogActions from './CatalogActions.vue'
import IconGallery from './IconGallery.vue'
import {useOrder} from './order'
import Currency from './Currency.vue'
import Picker from './Picker.vue'
import {treeRows,type TreeRow} from './tree'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
const props=defineProps<{go:Go;initial?:Partial<Filters>}>()
const emit=defineEmits<{receipt:[id:string]}>()
const labels={account:'Счета',category:'Категории',source:'Источники',tag:'Теги',asset:'Валюты'}
const names={account:'Новый счёт',folder:'Новая папка',category:'Новая категория',source:'Новый источник',tag:'Новый тег',asset:'Новая валюта'}
const tab=ref<keyof typeof labels>(props.initial?.tab||'account'),search=ref(initial.value.search||''),settings=ref(''),archive=ref(!!initial.value.archive)
const editing=shallowRef<Item>()
const add=ref(false),folder=ref(false),debt=ref(false),busy=ref(false)
const name=ref(''),code=ref(''),precision=ref(2),crypto=ref(false),parent=ref(''),error=ref('')
const instrument=ref(''), picture=ref(''), hidden=ref(false), description=ref('')
const order=reactive(useOrder(reveal,()=>tab.value==='asset',archive))
const movable=(r:TreeRow)=>tab.value==='asset'?!units.value[r.id].main:!r.group&&!items.value[r.id].is_default
const rowName=(r:TreeRow)=>tab.value==='asset'?r.name+' · '+units.value[r.id].code:path(r.id)
const available=computed(()=>instruments.value.filter(i=>!state.value?.assets.some(a=>a.instrument===i.id)))
function choose(id:string){
  const item=available.value.find(i=>i.id===id)
  code.value=item?.code||''
  name.value=item?.kind==='token'&&!id.startsWith('token:')&&!id.startsWith('stellar:')?item.name:code.value
  precision.value=item?.scale??2
  crypto.value=item?.kind==='native'||item?.kind==='token'
}
const kind=computed(()=>folder.value?'folder':tab.value)
const parents=computed(()=>kind.value==='asset'?[]:parentsFor(kind.value,debt.value,editing.value))
const unchanged=computed(()=>editing.value && name.value===editing.value.name && parent.value===(editing.value.parent||'')
  && description.value===(editing.value.description||'')
  && picture.value===(editing.value.icon||'') && hidden.value===!!editing.value.hidden)
const q=computed(()=>clean(search.value))
const candidates=computed<Choice[]>(()=>tab.value==='asset'
  ?unitOptions.value.map(a=>({...a,hint:[a.keywords,assetKind(a),'знаков — '+a.scale].filter(Boolean).join(' · ')}))
  :list(tab.value,tab.value==='account'))
const matches=(o:Choice)=>clean(o.name+' '+(o.hint||'')).includes(q.value)
const hiddenCount=computed(()=>candidates.value.filter(o=>o.hidden&&matches(o)).length)
const rows=computed<TreeRow[]>(()=>{
  const results=candidates.value.filter(o=>(archive.value||!o.hidden)&&matches(o))
  return tab.value==='asset'?results:treeRows(candidates.value,results,q.value?[]:prefs.catalogFolded)
})
const hasBranches=computed(()=>rows.value.some(r=>r.branch))
const asset=ref(''),priceDay=ref(props.initial?.from)
useView(()=>({filters:{tab:tab.value,from:asset.value?priceDay.value:undefined},search:search.value,archive:archive.value}))
protect(()=>busy.value,()=>add.value&&(editing.value?!unchanged.value:!!name.value))
let request=requestKey(), revision=0
watch(tab,()=>{search.value='';archive.value=false})
watch(search,()=>{archive.value=false})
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
  request=requestKey()
  revision=state.value!.revision
  editing.value=item
  name.value=item?.name||''
  description.value=item?.description||''
  parent.value=item?.parent||''
  picture.value=item?.icon||''
  hidden.value=!!item?.hidden
  debt.value=!!item?.debt
  folder.value=item?.kind==='folder'
  error.value=code.value=instrument.value=''
  crypto.value=false;precision.value=2
  add.value=true
}
async function save(){
  if(busy.value||unchanged.value)return
  busy.value=true
  try{
    const item=editing.value
    const fields={name:name.value,...(kind.value==='account'?placement(parent.value):{parent:parent.value||null}),
      ...(tab.value==='account'?{icon:picture.value||null,description:description.value}:{})}
    const res=item?await api('settings',request({object:item.id,revision,hidden:hidden.value,...fields}))
      :await api('add',request({kind:kind.value,...fields,debt:debt.value,code:code.value,scale:precision.value,crypto:crypto.value,instrument:instrument.value||null}))
    await bootstrap();changes.value++
    close()
    if(tab.value==='asset')search.value=name.value
    else reveal(item?.id||res.op)
    toast('Справочник обновлён')
    if(kind.value==='account'&&items.value[res.op])showCard({item:res.op})
    if(kind.value==='asset'&&units.value[res.op]&&!units.value[res.op].auto_rate)showCard({item:res.op})
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <section class="catalog panel">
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
    <div class="empty" v-if="!rows.length">Совпадений нет</div>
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
      <button v-if="r.branch&&!q" class="iconbtn fold" :aria-label="r.name" :aria-expanded="!r.folded" @click="toggleFold(prefs.catalogFolded,r.id)">
        <Icon :name="r.folded?'next':'down'" :size="16"/>
      </button>
      <span v-else-if="hasBranches" class="tree-mark" aria-hidden="true"></span>
      <template v-if="tab==='account'">
        <img v-if="icon(r.icon)" :src="icon(r.icon)" alt="" draggable="false">
        <Icon v-else :name="r.id===excludedFolder.id?'mask':r.folder?'folder':'wallet'"/>
      </template>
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
      <a v-if="!r.group" class="iconbtn" title="Настроить" draggable="false" v-bind="details({item:r.id})"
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
    <Modal v-if="add" :title="editing?.name||names[kind]" :busy="busy" @close="close">
      <template #leading v-if="tab==='account'"><IconGallery v-model="picture" :folder="folder" :disabled="busy"/></template>
      <form autocomplete="off" class="stack" @submit.prevent="save">
        <div v-if="kind==='asset'" class="field">Валюта из каталога
          <Picker v-model="instrument" :options="available" empty="Своя валюта" label="Валюта из каталога" @pick="choose"/>
          <small v-if="!instrument">Выбери валюту из списка для общей истории курсов или задай свою с ручным курсом или привязкой.</small>
        </div>
        <label class="field">Название<input v-model.trim="name" required maxlength="64" autofocus placeholder="Название"></label>
        <label v-if="tab==='account'" class="field description">Описание<textarea v-model="description" rows="2" maxlength="10000" spellcheck="false"></textarea></label>
        <template v-if="kind==='asset'">
          <label class="field">Код<input v-model.trim="code" :disabled="!!instrument" required maxlength="18" placeholder="Например, ABC" @change="code=code.toUpperCase()"></label>
          <label class="field">Знаков после запятой<input type="number" min="0" max="18" required v-model.number="precision"></label>
          <label class="inline"><input type="checkbox" :disabled="!!instrument" v-model="crypto">Криптовалюта или токен</label>
          <small v-if="precision===18" class="warn">При такой точности одна запись вмещает до 9,22 {{code}}. Для больших сумм выбери меньше знаков.</small>
          <small>Суммы хранятся целыми в минимальных единицах. Проверь точность до добавления.</small>
        </template>
        <small v-else-if="editing?.is_default">Подставляется при вводе {{tab==='category'?'расхода':'дохода'}}. Можно изменить только название.</small>
        <template v-else>
          <div class="flex wrap" v-if="tab==='account'&&!editing">
            <label class="inline"><input type="checkbox" v-model="folder" @change="parent===excludedFolder.id&&(parent='')">Папка</label>
            <label class="inline"><input type="checkbox" v-model="debt" @change="parent=''">Для долгов</label>
          </div>
          <div v-if="parents.length" class="field"><span>{{folder?'Родительская папка':tab==='account'?'Папка':'Родитель'}}</span><Picker v-model="parent" :options="parents" empty="В корне" label="Родительская группа" :glyph="tab==='account'?'folder':undefined"/></div>
          <div v-if="editing" class="inline wrap">
            <label class="inline"><input type="checkbox" v-model="hidden">Скрыть в списках</label>
            <small v-if="state?.objects.some(o=>o.parent===editing?.id)">вместе с вложенными</small>
          </div>
          <small v-if="editing && archivedBy.has(parent)">Скрыто вместе с «{{archivedBy.get(parent)?.name}}»</small>
          <small v-if="editing?.debt&&!editing.hidden&&hidden" class="warn">Связи долговых счетов в этой папке разорвутся.</small>
        </template>
        <Notice :error="error"/>
        <CatalogActions :item="editing?.is_default?undefined:editing" v-model:busy="busy" @removed="close">
          <button class="primary" :disabled="busy||unchanged||!name">{{editing?'Сохранить':'Добавить'}}</button>
        </CatalogActions>
      </form>
    </Modal>
  </section>
</template>
