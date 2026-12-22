<script setup lang="ts">
import {computed,ref,shallowRef} from 'vue'
import {api,changes,hidden,units,kindOf,originalTime,requestKey,singular,toast,type Operation} from './model'
import {useData} from './useData'
import {exchangeRate,sums} from './money'
import Entry from './Entry.vue'
import Changes from './Changes.vue'
import Icon from './Icon.vue'
import LineList from './LineList.vue'
import Modal from './Modal.vue'
import Money from './Money.vue'
import Notice from './Notice.vue'

const p=defineProps<{op:string}>()
const emit=defineEmits<{close:[];saved:[d:string]}>()
const {data,error,loading}=useData('operation',()=>({op:p.op}))
const working=shallowRef<Operation>()
const action=ref<'edit'|'copy'|'void'>()
const busy=ref(false), problem=ref(''),reason=ref('')
const request=requestKey()
const kind=computed(()=>data.value?kindOf(data.value.lines):null)
const rate=computed(()=>{
  const rows=data.value?.lines.filter(r=>r.kind===kind.value)
  if(!rows||rows.length!==2||!['transfer','exchange'].includes(rows[0].kind)||rows[0].asset===rows[1].asset)return ''
  const [a,b]=BigInt(rows[0].minor)<0n?rows:[rows[1],rows[0]]
  if(!units.value[a.asset]||!units.value[b.asset])return ''
  return exchangeRate(-BigInt(a.minor),units.value[a.asset],BigInt(b.minor),units.value[b.asset])
})
const title=computed(()=>action.value==='edit'?'Редактирование':action.value==='copy'?'Повторить операцию':
  action.value==='void'?'Отменить операцию?':kind.value?singular[kind.value]:'Операция')
function start(a:typeof action.value){working.value=data.value;action.value=a;problem.value=''}
async function remove(){
  if(busy.value||!working.value)return
  busy.value=true
  try{
    await api('void',request({op:p.op,version:working.value.version,reason:reason.value}))
    changes.value++;toast('Операция отменена');emit('close')
  }catch(e){problem.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal :title="title" :busy="busy" wide @close="emit('close')">
    <template v-if="action && working">
      <form v-if="action==='void'" class="stack" @submit.prevent="remove">
        <LineList :lines="working.lines"/>
        <p>Операция целиком исчезнет из журнала, остатки изменятся. Её состав сохранится в истории правок.</p>
        <input v-model="reason" autocomplete="off" placeholder="Причина отмены" aria-label="Причина отмены" required maxlength="500">
        <Notice :error="problem"/>
        <button class="danger" type="submit" :disabled="busy">Отменить операцию</button>
      </form>
      <Entry v-else :operation="working" :copy="action==='copy'" @busy="busy=$event" @saved="emit('saved',$event)"/>
      <button class="link" :disabled="busy" @click="start(undefined)"><Icon name="prev" :size="14"/>Назад к записи</button>
    </template>
    <template v-else-if="data && kind">
      <LineList :lines="data.lines" detail/>
      <div class="totalsRow" v-if="data.lines.length>1 && ['expense','income'].includes(kind)">
        Итого <Money v-for="(n,c) in sums(data.lines)" :key="c" :n="n" :asset="String(c)" signed/>
      </div>
      <p v-if="rate&&!hidden" class="mint">{{rate}}</p>
      <small class="inline"><Icon name="time" :size="14"/>{{originalTime(data.lines[0])}}</small>
      <div v-if="kind!=='opening'" class="flex wrap actions">
        <button class="primary" @click="start('edit')"><Icon name="edit" :size="16"/>Изменить</button>
        <button class="soft" @click="start('copy')"><Icon name="copy" :size="16"/>Повторить</button>
        <button class="link negative" @click="start('void')">Отменить операцию</button>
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
