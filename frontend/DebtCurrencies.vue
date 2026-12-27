<script setup lang="ts">
import {computed,ref} from 'vue'
import {api} from './model'
import {refreshLinks,type Comparison,type DebtLink,type Unit} from './debts'
import Modal from './Modal.vue'
import Picker from './Picker.vue'
import Notice from './Notice.vue'

const p=defineProps<{link:DebtLink;view:Comparison}>()
const emit=defineEmits<{close:[];saved:[]}>()
const busy=ref(false),error=ref('')
const original=p.view.mapping
const units=(side:'own'|'peer')=>p.view.balances.flatMap(b=>b[side]?[b[side]]:[])
const mine=units('own'),peer=units('peer')
const allowed=(a:Unit,b:Unit)=>!a.instrument?.startsWith('iso:')||!b.instrument?.startsWith('iso:')||a.instrument===b.instrument
const draft=ref<Record<string,string>>(Object.fromEntries(original.pairs.filter(p=>
  peer.some(v=>v.key===p.peer&&mine.some(u=>u.key===p.own&&allowed(u,v)))).map(p=>[p.own,p.peer])))
const pairs=computed(()=>mine.flatMap(u=>draft.value[u.key]?[{own:u.key,peer:draft.value[u.key]}]:[]))
const used=computed(()=>new Set(pairs.value.map(pair=>pair.peer)))
const offers=new Map(original.proposals.map(p=>[p.peer,p.own]))
const offer=(u:Unit)=>peer.find(v=>v.key===offers.get(u.key)&&v.key!==draft.value[u.key]&&allowed(u,v))
const title=(u:Unit)=>u.code+(u.name===u.code?'':' · '+u.name)
const details=(u:Unit)=>(u.instrument||'Своя валюта')+' · знаков после запятой '+u.scale
const options=(u:Unit)=>peer.map(v=>({id:v.key,name:title(v),hint:details(v),disabled:!allowed(u,v)||v.key!==draft.value[u.key]&&used.value.has(v.key)}))
function automatic(u:Unit){
  if(!u.instrument||mine.filter(m=>!draft.value[m.key]&&m.instrument===u.instrument).length!==1)return
  const matches=peer.filter(x=>!used.value.has(x.key)&&x.instrument===u.instrument)
  return matches.length===1?matches[0]:undefined
}
const remaining=computed(()=>peer.filter(v=>!used.value.has(v.key)&&!mine.some(u=>!draft.value[u.key]&&automatic(u)===v)))
async function save(){
  if(busy.value)return
  busy.value=true
  try{
    await api('debtChange',{account:p.link.account,link:p.link.id,action:'currencies',revision:original.revision,pairs:pairs.value})
    await refreshLinks()
    emit('saved')
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <Modal title="Согласование валют" :busy="busy" @close="emit('close')">
    <form class="stack" @submit.prevent="save">
      <small>Ручная пара действует, когда её выбрали оба бюджета. Одна единица равна одной единице.</small>
      <div class="currency-pair" v-for="u in mine" :key="u.key">
        <div><bdi>{{title(u)}}</bdi><small>{{details(u)}}</small></div>
        <div>
          <Picker v-if="peer.length" v-model="draft[u.key]" :label="'Встречная валюта для '+title(u)" :options="options(u)"
            :empty="automatic(u)?title(automatic(u)!):'Нет пары'" :disabled="busy"/>
          <span v-else class="muted">Нет пары</span>
          <small v-if="draft[u.key]">
            {{offers.get(u.key)===draft[u.key]?'Выбрали оба':'Наше предложение'}} ·
            <button type="button" class="link" :disabled="busy" @click="delete draft[u.key]">Сбросить</button>
          </small>
          <small v-else-if="automatic(u)">По справочнику</small>
          <small v-if="offer(u)">Предлагают <bdi>{{title(offer(u)!)}}</bdi> ·
            <button type="button" class="link" :disabled="busy||used.has(offer(u)!.key)" @click="draft[u.key]=offer(u)!.key">Принять</button>
          </small>
        </div>
      </div>
      <p v-if="remaining.length" class="muted">Без пары у другой стороны · {{remaining.map(title).join(', ')}}</p>
      <p v-if="!mine.length||!peer.length" class="muted">Для выбора нужны валюты у обеих сторон.</p>
      <Notice :error="error"/>
      <button v-if="mine.length&&peer.length" class="primary" :disabled="busy">Сохранить</button>
    </form>
  </Modal>
</template>
