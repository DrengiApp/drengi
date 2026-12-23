<script setup lang="ts">
import {computed,ref,shallowRef} from 'vue'
import {api,changes,items,kindOf,requestKey,singular,toast,type Operation} from './model'
import {useData} from './useData'
import Entry from './Entry.vue'
import History from './History.vue'
import Icon from './Icon.vue'
import LineList from './LineList.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'
import Openings from './Openings.vue'

const p=defineProps<{op:string}>()
const emit=defineEmits<{close:[];saved:[d:string]}>()
const {data,error,loading}=useData('operation',()=>({op:p.op,includeHistory:false}))
const showHistory=ref(false)
const openings=ref(false)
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
      <Entry v-else :operation="working" :copy="action==='copy'" @busy="busy=$event" @saved="emit('saved',$event)"/>
      <button class="link" :disabled="busy" @click="start(undefined)"><Icon name="prev" :size="14"/>Назад к записи</button>
    </template>
    <template v-else-if="data && kind">
      <LineList :lines="data.lines" detail/>
      <div v-if="kind!=='opening'" class="flex wrap operation-actions">
        <button class="primary" @click="start('edit')"><Icon name="edit" :size="16"/>Изменить</button>
        <button class="soft" @click="start('copy')"><Icon name="copy" :size="16"/>Повторить</button>
        <button class="link negative" @click="start('void')">Удалить</button>
      </div>
      <small v-else-if="items[data.lines[0].account]?.through" class="inline"><Icon name="lock"/>Счёт сверён. Начальные остатки закрыты для правки.</small>
      <button v-else class="primary" aria-haspopup="dialog" @click="openings=true"><Icon name="edit"/>Изменить начальные остатки</button>
      <Openings v-if="openings" :account="data.lines[0].account" :op="op" @close="openings=false" @saved="emit('close')"/>
      <template v-if="data.version">
        <button class="link history-toggle" :aria-expanded="showHistory" @click="showHistory=!showHistory">
          <Icon name="history" :size="16"/>История правок<Icon :name="showHistory?'up':'down'" :size="14"/>
        </button>
        <History v-if="showHistory" :op="data.op"/>
      </template>
      <small v-else-if="data.lines[0].zone==='archive'">Из архива · без правок</small>
    </template>
    <Notice v-else :error="error" :loading="loading" empty/>
  </Modal>
</template>
