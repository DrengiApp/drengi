<script setup lang="ts">
import {computed,ref,useId} from 'vue'
import {list,type ReceiptItem} from './model'
import {byPiece,description,itemSource,numberPattern,numberText} from './receipt'
import {useData} from './useData'
import Icon from './Icon.vue'
import Modal from './Modal.vue'
import Picker from './Picker.vue'

const p=defineProps<{item?:ReceiptItem;position:number;currency:string;fixed:boolean;seller?:string;issuer?:string;discount?:string}>()
const emit=defineEmits<{close:[];save:[item:ReceiptItem];remove:[]}>()
const id=useId(), template=ref<HTMLInputElement>()
const row=ref<ReceiptItem>({name:'',amount:'',...p.item})
const categories=computed(()=>list('category').filter(c=>!c.hidden))
const {data:rule}=useData('receiptRule',()=>{
  const {seller,issuer}=p
  const {name,unit}=row.value
  if(p.fixed||!name.trim()||!(issuer||seller?.trim())||p.item?.ref)return null
  return {seller,issuer,name,unit}
},200)
// A late match must never overwrite a field that the user has edited or cleared.
const chosen=computed(()=>row.value.ref??rule.value?.ref??undefined)
const note=computed(()=>row.value.template??rule.value?.template??'')
const filled=computed(()=>({...row.value,ref:chosen.value,template:note.value}))
const qty=computed(()=>note.value.includes('___'))
const source=computed(()=>itemSource(row.value))
function insert(){
  const input=template.value!
  const unit=row.value.unit?.trim()
  let start=input.selectionStart!, text='___'
  const end=input.selectionEnd!
  if(unit&&end===input.value.length){
    const prefix=input.value.slice(0,start).replace(/,?\s*$/,'')
    start=prefix.length
    const name=input.value?'':row.value.name.trim()
    text+=' '+unit
    if(prefix||name)text=name+(byPiece(unit)?'(, '+text+')':', '+text)
  }
  input.focus()
  input.setRangeText(text,start,end,'end')
  row.value.template=input.value
}
function save(){
  emit('save',{...filled.value,checked:true})
}
</script>

<template>
  <Modal :title="'Позиция '+position" @close="emit('close')">
    <form class="stack" autocomplete="off" method="post" aria-label="Данные товара" @submit.prevent="save">
      <small v-if="row.ai||row.origin!==undefined" class="inline ai"><Icon name="sparkle" :size="16"/>
        {{row.ai?'ИИ предложил категорию или примечание':'Товар распознал ИИ'}}</small>
      <details v-if="source.list" class="micro">
        <summary>{{source.label}}</summary>{{source.list}}
      </details>
      <small v-else-if="source.label">{{source.label}}</small>
      <div class="field">
        <label :for="id+'-name'">Как в чеке</label>
        <input :id="id+'-name'" v-model="row.name" :readonly="fixed" name="name" maxlength="500" dir="auto">
      </div>
      <div class="numbers">
        <div class="field">
          <label :for="id+'-quantity'">Количество</label>
          <input :id="id+'-quantity'" name="quantity" maxlength="40" v-model="row.quantity" :required="qty"
            :pattern="numberPattern" inputmode="decimal" title="Количество, например 1,7">
        </div>
        <div class="field">
          <label :for="id+'-unit'">Ед. изм.</label>
          <input :id="id+'-unit'" name="unit" maxlength="50" v-model="row.unit">
        </div>
        <div class="field">
          <label :for="id+'-amount'">Сумма, {{currency||'в чеке'}}</label>
          <input :id="id+'-amount'" name="amount" maxlength="40" v-model="row.amount" :pattern="numberPattern"
            inputmode="decimal" required title="Сумма за всю позицию, например 2,35">
        </div>
      </div>
      <small>Сумма за всё количество с учётом скидки на товар. Для подарка укажи 0.</small>
      <label v-if="numberText(discount)&&numberText(discount)!=='0'" class="inline" :for="id+'-exclude'">
        <input type="checkbox" name="exclude" :id="id+'-exclude'" v-model="row.exclude">Общая скидка не действует
      </label>
      <div class="field">
        <span>Категория</span>
        <Picker create="category" :options="categories" :model-value="chosen" @update:model-value="row.ref=$event"
          label="Категория товара" placeholder="Выбрать категорию"/>
      </div>
      <div class="field">
        <div class="between">
          <label :for="id+'-template'">Примечание</label>
          <button type="button" class="link" @click="insert"><Icon name="add" :size="15"/>Количество</button>
        </div>
        <small :id="id+'-help'">Вместо ___ подставим количество. В «Чай(, ___ шт)» одна штука даст «Чай», две — «Чай, 2 шт».</small>
        <input ref="template" :id="id+'-template'" name="template" :aria-describedby="id+'-help'" :value="note"
          @input="row.template=($event.target as HTMLInputElement).value"
          :placeholder="row.name" maxlength="1500">
        <small v-if="description(filled)">В журнале · <strong class="mint">{{description(filled)}}</strong></small>
      </div>
      <label class="inline micro" :for="id+'-skip'">
        <input name="skip" :id="id+'-skip'" type="checkbox" v-model="row.skip">Не запоминать в этот раз
      </label>
      <div class="between wrap">
        <button v-if="item&&!fixed" type="button" class="link negative" @click="emit('remove')">Убрать строку</button>
        <button type="submit" class="primary">{{item?'Готово':'Добавить позицию'}}</button>
      </div>
    </form>
  </Modal>
</template>

<style scoped>
.numbers {display:grid;grid-template-columns:1fr .8fr 1.35fr;gap:8px;align-items:end}
.numbers input {padding-inline:8px}
.ai {color:var(--lilac)}
summary {color:var(--mint-text);padding-block:7px}
button.primary {margin-left:auto}
input:user-invalid {border-color:var(--red)}
@media (pointer:coarse){button,.inline,summary {min-height:44px}}
</style>
