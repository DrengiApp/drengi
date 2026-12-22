<script setup lang="ts">
import {ref} from 'vue'
import {api,deviceZone,myZone,state,zoneOptions} from './model'
import Notice from './Notice.vue'
import Picker from './Picker.vue'

const busy=defineModel<boolean>('busy',{required:true})
const error=ref('')
async function choose(timezone:string){
  if(timezone===myZone.value||busy.value)return
  busy.value=true;error.value=''
  try{
    await api('myTimezone',{timezone,previous:state.value!.viewer.timezone})
    if(state.value)state.value={...state.value,viewer:{...state.value.viewer,timezone}}
  }catch(e){error.value=(e as Error).message}
  finally{busy.value=false}
}
</script>
<template>
  <div class="field">
    <span>Мой пояс в этом бюджете</span>
    <Picker :model-value="myZone" :options="zoneOptions" label="Мой пояс в этом бюджете" glyph="time" :disabled="busy" @pick="choose"/>
    <small v-if="myZone==='device'&&!deviceZone" class="warn">Пояс устройства недоступен. Используется UTC.</small>
  </div>
  <Notice :error="error"/>
</template>
