<script setup lang="ts">
import {computed} from 'vue'
import Icon from './Icon.vue'
import {viewToday, today as ownToday,addDays,formatDay,iso} from './model'
const date=defineModel<string>({required:true})
const props=defineProps<{small?:boolean;offTime?:boolean}>()
const today=computed(()=>props.small?viewToday.value:ownToday.value)
const emit=defineEmits<{now:[]}>()
const resetLabel=computed(()=>date.value===today.value?'К сейчас':'К сегодня')
const title=computed(()=>date.value===today.value?'Сегодня':date.value===addDays(today.value,-1)?'Вчера':
  new Date(date.value+'T12:00:00Z').toLocaleDateString('ru',{weekday:'short',timeZone:'UTC'}))
const caption=computed(()=>props.small && [today.value,addDays(today.value,-1)].includes(date.value)
  ?title.value:formatDay(date.value,!props.small||date.value.slice(0,4)===today.value.slice(0,4)))
</script>
<template>
  <div class="date-nav" :class="{small}">
    <button type="button" class="iconbtn" aria-label="Предыдущий день" :disabled="date<='1900-01-01'" @click="date=addDays(date,-1)"><Icon name="prev" :size="16"/></button>
    <label class="date-button" :title="date"><Icon name="calendar" :size="17"/>
      <span class="date-caption"><span class="dayname" v-if="!small">{{title}}, </span>{{caption}}</span>
      <span v-if="!small" class="date-numeric">{{iso(date)}}</span>
      <input type="date" :aria-label="small?'Остатки на дату':'Дата операции'" min="1900-01-01" max="2100-12-31" :value="date" @change="($event.target as HTMLInputElement).validity.valid && ($event.target as HTMLInputElement).value && (date=($event.target as HTMLInputElement).value)" @click="($event.target as HTMLInputElement).showPicker?.()">
    </label>
    <button type="button" class="iconbtn" aria-label="Следующий день" :disabled="date>='2100-12-31'" @click="date=addDays(date,1)"><Icon name="next" :size="16"/></button>
    <button type="button" class="link go-today" v-if="!small" :disabled="date===today && !offTime" :aria-label="resetLabel" :title="resetLabel" @click="emit('now')">
      <Icon :name="date===today?'history':'undo'" :size="18"/><span>{{resetLabel}}</span>
    </button>
  </div>
</template>
