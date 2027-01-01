<script setup lang="ts">
import {computed,nextTick,onBeforeUnmount,ref,shallowRef,watch} from 'vue'
import {protect,details,card,closeCard,cardUrl,follow} from './navigation'
import {api,changes,formatDay,kindOf,prefs,requestKey,singular,toast,historyTime,viewZone,zone,type ExternalLink,type JournalLocation,type Line,type Operation} from './model'
import {useData} from './useData'
import Entry from './Entry.vue'
import History from './History.vue'
import Icon from './Icon.vue'
import LineList from './LineList.vue'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Notice from './Notice.vue'
import ReceiptUpload from './ReceiptUpload.vue'
import TimeEdit from './TimeEdit.vue'
import WebLinks from './WebLinks.vue'

const p=defineProps<{op:string;stamp?:string;preview?:Line[]}>()
const emit=defineEmits<{located:[place:JournalLocation];close:[];saved:[d:string];reconcile:[account:string]}>()
const attach=shallowRef<Operation>()
const stamp=p.stamp||undefined
const {data,error,loading}=useData('operation',()=>({op:p.op,includeHistory:false,stamp,locate:!!stamp}))
watch(data,value=>{if(value?.journal)emit('located',value.journal)})
const copied=ref(false), manual=ref(false), linkField=ref<HTMLInputElement>()
let feedback=0
onBeforeUnmount(()=>clearTimeout(feedback))
async function copyLink(){
  const url=data.value?.links?.web
  if(!url)return
  try{
    await navigator.clipboard.writeText(url)
    manual.value=false
    copied.value=true
    clearTimeout(feedback)
    feedback=window.setTimeout(()=>copied.value=false,2000)
  }catch{
    manual.value=true
    await nextTick()
    linkField.value?.focus()
    linkField.value?.select()
  }
}
function receiptLink(receipt:string){
  if(card.value.receipt!==receipt)return details({receipt})
  const parent={...card.value,op:undefined}
  return {href:cardUrl(parent),onClick:(event:MouseEvent)=>follow(event,()=>closeCard(parent))}
}
const showHistory=ref(false)
const working=shallowRef<Operation>()
const action=ref<'edit'|'copy'|'void'>()
const busy=ref(false), problem=ref(''),reason=ref('')
protect(()=>busy.value,()=>!!action.value)
const request=requestKey()
const lines=computed(()=>{
  if(data.value)return data.value.lines
  if(!loading.value||!p.preview?.length)return
  // The shared selection can be in another zone. Details always use the member's clock.
  return viewZone.value===zone.value?p.preview:p.preview.map(r=>({...r,when:historyTime(r)}))
})
const kind=computed(()=>lines.value?kindOf(lines.value):null)
const relatedCount=computed(()=>lines.value?.find(r=>r.relatedCount)?.relatedCount)
const title=computed(()=>action.value==='edit'?'Редактирование':action.value==='copy'?'Повторить операцию':
  action.value==='void'?'Удалить операцию?':kind.value?singular[kind.value]:'Операция')
function start(a:typeof action.value){working.value=data.value;action.value=a;problem.value=''}
async function rename(link:ExternalLink){
  const current=data.value!
  if(current.externalLinks?.some(r=>r.url===link.url&&r.title===link.title))return
  busy.value=true
  try{
    const saved=await api('save',request({op:p.op,version:current.version,lines:[],externalLinks:[link]}))
    data.value={...current,version:saved.version,externalLinks:current.externalLinks?.map(r=>r.url===link.url?link:r)}
    changes.value++
    toast('Изменения сохранены')
  }finally{busy.value=false}
}
async function remove(){
  if(busy.value||!working.value)return
  busy.value=true
  try{
    await api('void',request({op:p.op,version:working.value.version,reason:reason.value}))
    changes.value++;toast('Операция удалена');emit('close')
  }catch(e){problem.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal :title="title" :busy="busy" wide @close="emit('close')">
    <template #actions>
      <button v-if="!action && data?.links?.web" class="iconbtn" :class="{chosen:copied}" type="button"
        :aria-label="copied?'Ссылка скопирована':'Скопировать ссылку на операцию'" :title="copied?'Ссылка скопирована':'Скопировать ссылку на операцию'" @click="copyLink">
        <Icon :name="copied?'check':'link'" :size="18"/>
      </button>
    </template>
    <template v-if="action && working">
      <form v-if="action==='void'" class="stack" @submit.prevent="remove">
        <LineList :lines="working.lines" detail/>
        <label class="field">Причина удаления
          <input v-model="reason" autocomplete="off" required maxlength="500" :disabled="busy">
        </label>
        <Notice :error="problem"/>
        <button class="danger" type="submit" :disabled="busy">Удалить</button>
      </form>
      <Entry v-else :operation="working" :copy="action==='copy'" @busy="busy=$event" @saved="emit('saved',$event)" @reconcile="emit('reconcile',$event)"/>
      <button class="link" :disabled="busy" @click="start(undefined)"><Icon name="prev" :size="14"/>Назад к записи</button>
    </template>
    <Notice v-else-if="error" :error="error"/>
    <template v-else>
      <div v-if="!data" class="sr-only" role="status">Загрузка операции…</div>
      <label v-if="manual" class="field">Скопируй ссылку вручную
        <input ref="linkField" readonly :value="data?.links?.web" @focus="linkField?.select()">
      </label>
      <LineList v-if="lines" :lines="lines" detail/>
      <div v-else class="pending-lines" aria-hidden="true"><i/><i/><i/></div>
      <WebLinks v-if="data?.externalLinks?.length" :links="data.externalLinks" :version="data.version" :rename="rename"/>
      <section v-if="data?.related?.length" class="related">
        <h3>Связанные операции</h3>
        <a v-for="r in data.related" :key="r.links.web" :href="r.links.web" rel="noopener noreferrer">
          <Icon name="link" :size="16"/>
          <span>{{r.article||singular[r.kind]}} · {{r.account||'Несколько счетов'}}
            <small v-if="r.note" class="related-note">{{r.note}}</small>
            <small>{{r.budgetName}} · {{formatDay(r.when,true,true)}} в {{r.when.slice(11,16)}}{{r.incoming?' · ссылается сюда':''}}</small>
          </span>
          <Money v-if="r.minor!==null" :n="r.minor" :asset="r.asset" signed/>
        </a>
      </section>
      <section v-else-if="!data && relatedCount" class="related" aria-hidden="true">
        <h3>Ссылки</h3>
        <i v-for="n in relatedCount" :key="n" class="pending-related"/>
      </section>
      <fieldset v-if="kind!=='opening'" class="flex wrap operation-actions" :disabled="!data" :inert="!data">
        <button class="primary" @click="start('edit')"><Icon name="edit" :size="16"/>Изменить</button>
        <TimeEdit v-if="prefs.fineTime" :operation="data" @done="emit('close')"/>
        <button class="soft" @click="start('copy')"><Icon name="copy" :size="16"/>Повторить</button>
        <a v-if="data?.receipt" class="soft" v-bind="receiptLink(data.receipt)"><Icon name="sheet" :size="16"/>Открыть чек</a>
        <button v-else-if="!lines||kind==='expense'&&lines.length===1" class="soft" @click="attach=data"><Icon name="sheet" :size="16"/>Приложить чек</button>
      </fieldset>
      <fieldset class="flex operation-footer" :disabled="!data" :inert="!data">
        <button v-if="!data||data.version" class="link" :aria-expanded="showHistory" @click="showHistory=!showHistory">
          <Icon name="history" :size="16"/>История правок<Icon :name="showHistory?'up':'down'" :size="14"/>
        </button>
        <small v-else-if="data.lines[0].zone==='archive'">Из архива · без правок</small>
        <button v-if="kind!=='opening'" class="link negative" @click="start('void')">Удалить</button>
      </fieldset>
      <History v-if="data?.version && showHistory" :op="data.op"/>
    </template>
    <ReceiptUpload v-if="attach" :operation="{op:attach.op,version:attach.version}" @close="attach=undefined" @added="emit('close')"/>
  </Modal>
</template>
