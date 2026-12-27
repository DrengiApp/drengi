<script setup lang="ts">
import {initial,useView,details} from './navigation'
import {onMounted,onBeforeUnmount,ref,watch} from 'vue'
import {changes,iso,label,receiptCount,type ReceiptRow} from './model'
import {price,receiptIssue} from './receipt'
import {useData} from './useData'
import Icon from './Icon.vue'
import ReceiptUpload from './ReceiptUpload.vue'
import Notice from './Notice.vue'

const mine=ref(!!initial.value.mine), completed=ref(!!initial.value.completed), offset=ref(initial.value.offset||0), upload=ref(false)
useView(()=>({mine:mine.value,completed:completed.value,offset:offset.value}))
watch([mine,completed],()=>offset.value=0)
const {data,error,loading,refresh}=useData('receipts',()=>({mine:mine.value,completed:completed.value,offset:offset.value}))
function next(id:string){
  const rows=data.value?.rows||[]
  const i=rows.findIndex(r=>r.id===id)
  return i>=0&&!completed.value?rows.slice(i+1).find(r=>!r.pending)?.id||'':''
}
defineExpose({next,refresh})
watch(data,(current,previous)=>{
  if(!current)return
  receiptCount.value=current.count
  if(!current.rows.length && offset.value)offset.value-=50
  if(previous?.rows.some(o=>o.pending && current.rows.some(r=>r.id===o.id && !r.pending && r.op!==o.op)))changes.value++
})
let poll=0
onMounted(()=>{
  poll=window.setInterval(()=>{
    if(!document.hidden&&!loading.value&&data.value?.rows.some(r=>r.pending))refresh()
  },3000)
})
onBeforeUnmount(()=>clearInterval(poll))
function title(row:ReceiptRow){
  return row.seller|| (row.pending?'Распознаём чек':'Без названия')
}
function status(row:ReceiptRow){
  if(row.op)return row.posted?'В журнале':'Расход удалён'
  if(row.completed)return 'Без списания'
  return 'Не списано'
}
</script>

<template>
  <section class="panel stack receipt-list">
    <div class="between wrap">
      <h1>Чеки</h1>
      <button class="primary" @click="upload=true"><Icon name="add" :size="18"/>Добавить чек</button>
    </div>
    <div class="between wrap">
      <div class="segment flex wrap">
        <button :aria-pressed="!completed" @click="completed=false">На разбор · {{receiptCount}}</button>
        <button :aria-pressed="completed" @click="completed=true">Разобранные</button>
      </div>
      <div class="inline">
        <label class="inline micro"><input name="mine" type="checkbox" v-model="mine">Мои</label>
        <button class="iconbtn" aria-label="Обновить чеки" :disabled="loading" @click="refresh"><Icon name="undo" :size="17"/></button>
      </div>
    </div>
    <Notice :error="error"/>
    <template v-if="data">
      <ul v-if="data.rows.length" role="list">
        <li v-for="row in data.rows" :key="row.id">
          <a class="card" v-bind="details({receipt:row.id})">
            <Icon :name="row.pending?'time':'sheet'" class="muted" :size="21"/>
            <span class="field">
              <strong>{{title(row)}}</strong>
              <small>{{iso(row.when||row.created)}} · {{(row.when||row.created).slice(11,16)}} · {{label(row.buyer)}}<template v-if="row.items"> · Товаров {{row.items}}</template></small>
              <small v-if="row.issue" class="negative">{{receiptIssue(row.issue)}}</small>
              <small v-else-if="row.pending">В обработке</small>
              <small v-else-if="row.ai&&!completed" class="inline ai"><Icon name="sparkle" :size="14"/>Распознал ИИ</small>
            </span>
            <span class="field value">
              <strong v-if="row.total">{{price(row.total,row.currency)}}</strong>
              <small v-else>Итог неизвестен</small>
              <small :class="{mint:row.posted}">{{status(row)}}</small>
              <small v-if="row.account">{{label(row.account)}}</small>
            </span>
            <Icon name="next" class="muted" :size="17"/>
          </a>
        </li>
      </ul>
      <div v-else class="empty stack" role="status">
        <Icon name="sheet" class="mint" :size="36"/>
        <h2>{{completed?'Разобранных чеков пока нет':mine?'Твоих чеков на разбор нет':'В очереди пока нет чеков'}}</h2>
        <p v-if="!mine&&!completed">Сними чек, загрузи PDF или вставь ссылку из QR-кода.<br>Подтвердить товары можно позже.</p>
      </div>
      <div v-if="offset||data.more" class="between">
        <button class="soft" :disabled="!offset" @click="offset-=50">Назад</button>
        <small>{{offset+1}}–{{offset+data.rows.length}}</small>
        <button class="soft" :disabled="!data.more" @click="offset+=50">Далее</button>
      </div>
    </template>
    <p v-else-if="loading" class="empty">Загрузка…</p>
    <ReceiptUpload v-if="upload" @close="upload=false" @added="upload=false;completed=mine=false;offset=0"/>
  </section>
</template>

<style scoped>
ul {list-style:none;padding:0;margin:0}
li {border-block-start:1px solid var(--rule)}
.card {display:grid;grid-template-columns:auto minmax(0,1fr) minmax(92px,auto) auto;align-items:center;gap:14px;width:100%;padding:16px 8px;line-height:1.35}
.card .field {gap:4px;overflow-wrap:anywhere}
.card strong {color:var(--ink);font-size:1.06rem}
.card .value {text-align:right;max-width:210px}
.ai {color:var(--lilac)}
.empty {align-items:center;padding-block:54px}
.empty h2 {color:var(--ink)}
@media (hover:hover){.card:hover {background:var(--layer)}}
@media (max-width:600px){
  .card {padding:14px 0;gap:9px;grid-template-columns:minmax(0,1fr) minmax(85px,34%)}
  .card>.icon {display:none}
  .card strong {font-size:1rem}
  .segment button,.inline label {min-height:44px}
}
</style>
