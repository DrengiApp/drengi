<script setup lang="ts">
import {computed,ref,shallowRef} from 'vue'
import {api,changes,kindOf,requestKey,singular,toast,type Operation} from './model'
import {useData} from './useData'
import Entry from './Entry.vue'
import Changes from './Changes.vue'
import Icon from './Icon.vue'
import LineList from './LineList.vue'
import Modal from './Modal.vue'
import Notice from './Notice.vue'

const p=defineProps<{op:string}>()
const emit=defineEmits<{close:[];saved:[d:string]}>()
const {data,error,loading}=useData('operation',()=>({op:p.op}))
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
      <small v-if="!data.changeCount && data.lines[0].zone==='archive'">Из архива · без правок</small>
      <template v-if="data.changeCount">
        <h3>История правок</h3>
        <Changes :rows="data.changes"/>
      </template>
    </template>
    <Notice v-else :error="error" :loading="loading" empty/>
  </Modal>
</template>
