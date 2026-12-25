<script setup lang="ts">
import {computed,ref,watch} from 'vue'
import {api,defaultZoneLabel,deviceZone,myZone,state,zoneOptions} from './model'
import {zoneHint} from './dateTime'
import Notice from './Notice.vue'
import Picker from './Picker.vue'

const busy=defineModel<boolean>('busy',{required:true})
const error=ref(''),open=ref(false),now=ref(new Date())
watch(open,(shown,_,cleanup)=>{
  if(!shown)return
  let timer:number
  function tick(){
    now.value=new Date()
    timer=window.setTimeout(tick,60000-now.value.getTime()%60000)
  }
  tick()
  cleanup(()=>clearTimeout(timer))
})
const options=computed(()=>open.value?zoneOptions.value.map(o=>{
  const zone=o.id==='device'?deviceZone.value:o.id
  if(!zone)return o
  const name=o.id==='device'?o.name:o.name.split('/').at(-1)!
  return {...o,name,hint:zoneHint(now.value,zone)}
}):zoneOptions.value)
async function choose(id:string|undefined){
  const timezone=id||null
  if(timezone===state.value!.viewer.timezone||busy.value)return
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
    <span>Часовой пояс</span>
    <Picker v-model:open="open" :model-value="state!.viewer.timezone??''" :options="options" :empty="defaultZoneLabel('по устройству')"
      label="Часовой пояс" glyph="time" :disabled="busy" @update:model-value="choose"/>
    <small v-if="myZone==='device'&&!deviceZone" class="warn">Пояс устройства недоступен. Используется UTC.</small>
  </div>
  <Notice :error="error"/>
</template>
