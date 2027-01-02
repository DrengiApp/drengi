<script setup lang="ts">
import {computed,toRef} from 'vue'
import {groupAccounts,items,kinds,list,prefs,searchLimit,unitOptions,type Filters} from './model'
import {hasFilters} from './useFilters'
import Period from './Period.vue'
import Icon from './Icon.vue'
import Picker from './Picker.vue'
const follow=defineModel<boolean>('follow')
const model=defineModel<Filters>({required:true})
const p=defineProps<{report?:boolean;daily?:boolean;precise?:boolean}>()
const open=toRef(prefs,p.daily?'dailyFilter':p.report?'reportFilters':'journalFilters')
const active=computed(()=>hasFilters(model.value))
const types=Object.entries(kinds).map(([id,name])=>({id,name}))
if(p.daily)types.unshift({id:'form',name:'Как в форме ввода'})
const kind=computed({
  get:()=>model.value.kind||model.value.type||(p.daily&&follow.value?'form':''),
  set:(id:string)=>{
    if(p.daily)follow.value=id==='form'
    delete model.value.type
    model.value.kind=id==='form'?'':id
  }
})
function currency(id:string){model.value.asset=id;model.value.min=model.value.max=''}
const allRefs=computed(()=>[...list('category'),...list('source')])
// Keep a source-only filter visible when inspecting a linked profile from the participant's card.
const authors=computed(()=>list('author').filter(o=>!items.value[o.id].assigned_to || o.id===model.value.author))
</script>

<template>
  <div class="between section-title filter-head">
    <div class="inline"><slot name="title"/></div>
    <div class="flex filter-tools">
      <slot name="actions"/>
      <button type="button" class="iconbtn filter-toggle" aria-label="Фильтры" :aria-expanded="open"
        :title="active?'Есть активные фильтры':'Фильтры'" :class="{chosen:open,active}" @click="open=!open">
        <Icon name="filter" :size="17"/><span>Фильтры</span>
      </button>
    </div>
  </div>
  <Period v-if="!daily" v-model="model" :precise="precise"/>
  <div v-if="open" class="filters">
    <div class="flex wrap mainFilters">
      <div class="searchbox"><Icon name="search" :size="17"/>
        <input v-model="model.text" type="search" aria-label="Поиск" placeholder="Счёт, статья, комментарий, ссылка" :maxlength="searchLimit">
      </div>
      <Picker v-if="!report" v-model="kind" :options="types" empty="Все виды" label="Вид операции" small/>
      <Picker :model-value="model.asset||''" @pick="currency" :options="unitOptions" empty="Все валюты" :label="report?'Валюта платежа':'Валюта'" small/>
    </div>
    <div class="advanced">
      <Picker :model-value="model.account||''" @update:model-value="model.account=$event" :options="groupAccounts" empty="Все счета" label="Счёт или папка" glyph="wallet" small/>
      <Picker :model-value="model.ref||''" @update:model-value="model.ref=$event;model.exactRef=false" :options="allRefs" empty="Все статьи" label="Категория или источник" small/>
      <Picker :model-value="model.tag||''" @update:model-value="model.tag=$event" :options="list('tag')" empty="Все теги" label="Тег" small/>
      <Picker :model-value="model.author||''" @update:model-value="model.author=$event" :options="authors" empty="Все авторы" label="Автор" small/>
      <template v-if="model.asset">
        <input inputmode="decimal" v-model="model.min" placeholder="Сумма от" aria-label="Сумма от">
        <input inputmode="decimal" v-model="model.max" placeholder="Сумма до" aria-label="Сумма до">
      </template>
    </div>
    <slot name="time"/>
    <div v-if="!daily" class="flex wrap filter-rates">
      <span class="micro muted">Итоги</span>
      <slot/>
    </div>
  </div>
</template>
