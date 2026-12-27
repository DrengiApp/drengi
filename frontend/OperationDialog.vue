<script setup lang="ts">
import {computed,ref,shallowRef} from 'vue'
import {api,changes,kindOf,prefs,requestKey,singular,toast,type Operation} from './model'
import {useData} from './useData'
import Entry from './Entry.vue'
import History from './History.vue'
import Icon from './Icon.vue'
import LineList from './LineList.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import ReceiptUpload from './ReceiptUpload.vue'
import TimeEdit from './TimeEdit.vue'

const p=defineProps<{op:string}>()
const emit=defineEmits<{close:[];saved:[d:string];receipt:[id:string];reconcile:[account:string]}>()
const attach=shallowRef<Operation>()
const {data,error,loading}=useData('operation',()=>({op:p.op,includeHistory:false}))
const showHistory=ref(false)
const working=shallowRef<Operation>()
const action=ref<'edit'|'copy'|'void'>()
const busy=ref(false), problem=ref(''),reason=ref('')
const request=requestKey()
const kind=computed(()=>data.value?kindOf(data.value.lines):null)
const title=computed(()=>action.value==='edit'?'Редактирование':action.value==='copy'?'Повторить операцию':
  action.value==='void'?'Удалить операцию?':kind.value?singular[kind.value]:'Операция')
function start(a:typeof action.value){working.value=data.value;action.value=a;problem.value=''}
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
    <template v-else-if="data && kind">
      <LineList :lines="data.lines" detail/>
      <div v-if="kind!=='opening'" class="flex wrap operation-actions">
        <button class="primary" @click="start('edit')"><Icon name="edit" :size="16"/>Изменить</button>
        <TimeEdit v-if="prefs.fineTime" :operation="data" @done="emit('close')"/>
        <button class="soft" @click="start('copy')"><Icon name="copy" :size="16"/>Повторить</button>
        <button v-if="data.receipt" class="soft" @click="emit('receipt',data.receipt)"><Icon name="sheet" :size="16"/>Открыть чек</button>
        <button v-else-if="kind==='expense'&&data.lines.length===1" class="soft" @click="attach=data"><Icon name="sheet" :size="16"/>Приложить чек</button>
        <button class="link negative" @click="start('void')">Удалить</button>
      </div>
      <template v-if="data.version">
        <button class="link history-toggle" :aria-expanded="showHistory" @click="showHistory=!showHistory">
          <Icon name="history" :size="16"/>История правок<Icon :name="showHistory?'up':'down'" :size="14"/>
        </button>
        <History v-if="showHistory" :op="data.op"/>
      </template>
      <small v-else-if="data.lines[0].zone==='archive'">Из архива · без правок</small>
    </template>
    <Notice v-else :error="error" :loading="loading" empty/>
    <ReceiptUpload v-if="attach" :operation="{op:attach.op,version:attach.version}" @close="attach=undefined" @added="emit('close')"/>
  </Modal>
</template>
