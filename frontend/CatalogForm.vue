<script setup lang="ts">
import {computed,inject,nextTick,onMounted,ref} from 'vue'
import {api,archivedBy,bootstrap,changes,excludedFolder,items,parentsFor,placement,requestKey,state,unitOptions,units,type Item} from './model'
import {catalogRevision,forAsset,isCrypto,useCatalogRevision,type CatalogKind,type Creation} from './catalog'
import {protect} from './navigation'
import CatalogActions from './CatalogActions.vue'
import IconGallery from './IconGallery.vue'
import Picker from './Picker.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const p=defineProps<{kind:CatalogKind;editing?:Item;seed?:Creation}>()
const emit=defineEmits<{close:[];saved:[id:string]}>()
const names={account:'Новый счёт',folder:'Новая папка',category:'Новая категория',source:'Новый источник',tag:'Новый тег',asset:'Новая валюта'}
const editing=p.editing,seed=p.seed
const revision=editing?useCatalogRevision(state.value!.revision):inject(catalogRevision,ref<number>())
const request=requestKey(),busy=ref(false),error=ref('')
const folder=ref(p.kind==='folder'||editing?.kind==='folder')
const kind=computed(()=>folder.value?'folder':p.kind)
const account=p.kind==='account'||p.kind==='folder'
const debt=ref(editing?.debt??seed?.debt??false),preferred=ref('')
const name=ref(editing?.name||seed?.name||''),description=ref(editing?.description||'')
const parent=ref(editing?.parent||seed?.parent||''),picture=ref(editing?.icon||''),hidden=ref(!!editing?.hidden)
const instrument=ref(seed?.instrument||''),code=ref(''),precision=ref(2),crypto=ref(seed?.crypto??false)
const available=computed(()=>forAsset(seed?.crypto))
const parents=computed(()=>kind.value==='asset'?[]:parentsFor(kind.value,debt.value,editing))
const parentKind=computed(()=>account?'folder':p.kind)
const unchanged=computed(()=>editing && name.value===editing.name && parent.value===(editing.parent||'')
  && description.value===(editing.description||'')
  && picture.value===(editing.icon||'') && hidden.value===!!editing.hidden)
const input=ref<HTMLInputElement>()
function focusName(){
  const el=input.value
  if(!el)return
  el.focus()
  el.setSelectionRange(el.value.length,el.value.length)
}
function choose(id:string){
  const item=available.value.find(i=>i.id===id)
  code.value=item?.code||''
  name.value=item?.kind==='token'&&!id.startsWith('token:')&&!id.startsWith('stellar:')?item.name:code.value
  precision.value=item?.scale??2
  crypto.value=item?isCrypto(item):seed?.crypto??false
}
if(instrument.value)choose(instrument.value)
onMounted(focusName)
function pickInstrument(id:string){
  choose(id)
  nextTick(focusName)
}
const close=()=>emit('close')
protect(()=>busy.value,()=>editing?!unchanged.value:!!name.value)
async function save(){
  if(busy.value||unchanged.value||!name.value)return
  busy.value=true
  try{
    const previous=revision.value
    const fields={name:name.value,revision:previous,...(kind.value==='account'?placement(parent.value):{parent:parent.value||null}),
      ...(account?{icon:picture.value||null,description:description.value}:{})}
    const res=editing?await api('settings',request({object:editing.id,hidden:hidden.value,...fields}))
      :await api('add',request({kind:kind.value,...fields,debt:debt.value,code:code.value,scale:precision.value,
        crypto:crypto.value,instrument:instrument.value||null,preferred:preferred.value||null}))
    await bootstrap()
    const id=editing?.id||res.op
    if(!items.value[id]&&!units.value[id])throw Error('Запись сохранена. Не удалось обновить справочник. Повтори попытку.')
    if(previous!==undefined&&revision.value===previous)revision.value=res.version
    changes.value++
    emit('saved',id)
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Teleport to="body">
    <Modal :back="seed?close:undefined" back-label="Назад к выбору" :title="editing?.name||names[kind]" :busy="busy" @close="close">
      <template #leading v-if="account"><IconGallery v-model="picture" :folder="folder" :disabled="busy" :revision="revision" @updated="revision!==undefined&&(revision=$event)"/></template>
      <form autocomplete="off" class="stack" @submit.stop.prevent="save">
        <div v-if="kind==='asset'" class="field">Валюта из каталога
          <Picker v-model="instrument" :options="available" empty="Своя валюта" label="Валюта из каталога" @pick="pickInstrument"/>
          <small v-if="!instrument">Выбери валюту из списка для общей истории курсов или задай свою с ручным курсом или привязкой.</small>
        </div>
        <label class="field">Название<input ref="input" v-model.trim="name" required maxlength="64" autofocus placeholder="Название"></label>
        <label v-if="account" class="field description">Описание<textarea v-model="description" rows="2" maxlength="10000" spellcheck="false"></textarea></label>
        <template v-if="kind==='asset'">
          <label class="field">Код<input v-model.trim="code" :disabled="!!instrument" required maxlength="18" placeholder="Например, ABC" @change="code=code.toUpperCase()"></label>
          <label class="field">Знаков после запятой<input type="number" min="0" max="18" required v-model.number="precision"></label>
          <label class="inline"><input type="checkbox" :disabled="!!instrument||seed?.crypto!==undefined" v-model="crypto">Криптовалюта или токен</label>
          <small v-if="precision===18" class="warn">При такой точности одна запись вмещает до 9,22 {{code}}. Для больших сумм выбери меньше знаков.</small>
          <small>Суммы хранятся целыми в минимальных единицах. Проверь точность до добавления.</small>
        </template>
        <small v-else-if="editing?.is_default">Подставляется при вводе {{kind==='category'?'расхода':'дохода'}}. Можно изменить только название.</small>
        <template v-else>
          <div class="flex wrap" v-if="account&&!editing&&seed?.debt===undefined">
            <label v-if="!seed||seed.allowFolder" class="inline"><input type="checkbox" v-model="folder" @change="parent===excludedFolder.id&&(parent='')">Папка</label>
            <label class="inline"><input type="checkbox" v-model="debt" @change="parent=''">Для долгов</label>
          </div>
          <div class="field"><span>{{folder?'Родительская папка':account?'Папка':'Родитель'}}</span>
            <Picker v-model="parent" :options="parents" empty="В корне" label="Родительская группа"
              :create="parentKind" :debt="account?debt:undefined" :glyph="account?'folder':undefined"/>
          </div>
          <div v-if="kind==='account'" class="field"><span>Валюта по умолчанию</span>
            <Picker label="Валюта по умолчанию" v-model="preferred" :options="unitOptions" empty="Автоматически" create="asset"/>
          </div>
          <div v-if="editing" class="inline wrap">
            <label class="inline"><input type="checkbox" v-model="hidden">Скрыть в списках</label>
            <small v-if="state?.objects.some(o=>o.parent===editing?.id)">вместе с вложенными</small>
          </div>
          <small v-if="editing && archivedBy.has(parent)">Скрыто вместе с «{{archivedBy.get(parent)?.name}}»</small>
          <small v-if="editing?.debt&&!editing.hidden&&hidden" class="warn">Связи долговых счетов в этой папке разорвутся.</small>
        </template>
        <Notice :error="error"/>
        <CatalogActions :item="editing?.is_default?undefined:editing" v-model:busy="busy" @removed="close">
          <button class="primary" :disabled="busy||unchanged||!name">{{editing?'Сохранить':seed?'Создать и выбрать':'Добавить'}}</button>
        </CatalogActions>
      </form>
    </Modal>
  </Teleport>
</template>
