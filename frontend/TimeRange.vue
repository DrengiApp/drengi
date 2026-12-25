<script setup lang="ts">
import {computed} from 'vue'
import {timezones} from './model'
import {instants,offsetText,seconds,type TimeRange} from './dateTime'
import Picker from './Picker.vue'

const range=defineModel<TimeRange>({required:true})
const fields=[['start','С','startChoice'],['end','До, не включая','endChoice']] as const
const choices=computed(()=>fields.map(([key])=>{
  const text=seconds(range.value[key])
  const times=range.value.basis==='instant'&&range.value.zone&&text?instants(text,range.value.zone):[]
  return times.length>1?times.map(ms=>({ms,name:'UTC'+offsetText((Date.parse(text+'Z')-ms)/1000)})):[]
}))
</script>
<template>
  <div class="time-range">
    <label class="field">Отбор времени
      <select v-model="range.basis">
        <option value="wall">По часам записи</option>
        <option value="instant">По моменту</option>
      </select>
    </label>
    <div v-if="range.basis==='instant'" class="field">
      Пояс границ
      <Picker v-model="range.zone" :options="timezones" label="Пояс границ" empty="Только смещение" glyph="time"/>
      <input v-if="!range.zone" v-model="range.offset" aria-label="Смещение границ от UTC" placeholder="+03:00">
    </div>
    <div v-for="([key,label,choice],i) of fields" :key="key" class="field">
      <label class="field">{{label}}<input type="datetime-local" step="1" v-model="range[key]" required :aria-label="label"></label>
      <div v-if="choices[i].length" class="segment">
        <button v-for="o of choices[i]" :key="o.ms" type="button" :aria-pressed="range[choice]===o.ms"
          @click="range[choice]=o.ms">{{o.name}}</button>
      </div>
    </div>
  </div>
</template>
