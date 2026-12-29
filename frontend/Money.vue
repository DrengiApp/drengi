<script lang="ts">
import {computed,onBeforeUnmount,ref,useId,watch} from 'vue'
import {knownUnit,hidden} from './model'
import {decimal} from './money'

// Only one number may be exposed, including during the delay on pointer leave.
const revealed=ref('')
let openTimer=0,closeTimer=0,pending=''
function conceal(){
  clearTimeout(openTimer);clearTimeout(closeTimer)
  pending=revealed.value=''
}
window.addEventListener('blur',conceal)
window.addEventListener('keydown',e=>{if(e.key==='Escape')conceal()})
document.addEventListener('visibilitychange',conceal)
watch(hidden,conceal)
</script>
<script setup lang="ts">
const p=defineProps<{n:string|bigint;asset:string|{code:string;name:string;scale:number};signed?:boolean;absolute?:boolean;flow?:boolean;plain?:boolean}>()
const minor=computed(()=>BigInt(p.n))
const key=useId()
const c=computed(()=>typeof p.asset==='string'?knownUnit(p.asset):p.asset)
const digits=computed(()=>{
  const [main,tail]=decimal(p.n,c.value?.scale??2).split(',')
  return [main.replace(/\B(?=(\d{3})+(?!\d))/g,' '),tail]
})
function enter(e:PointerEvent){
  if(!hidden.value || e.pointerType==='touch')return
  clearTimeout(openTimer)
  if(revealed.value===key){clearTimeout(closeTimer);return}
  pending=key
  openTimer=window.setTimeout(()=>{pending='';revealed.value=key},200)
}
function leave(immediate=false){
  if(pending===key){clearTimeout(openTimer);pending=''}
  if(revealed.value!==key)return
  clearTimeout(closeTimer)
  if(immediate)revealed.value=''
  else closeTimer=window.setTimeout(()=>{if(revealed.value===key)revealed.value=''},500)
}
onBeforeUnmount(()=>leave(true))
watch(()=>[p.n,p.asset],()=>leave(true))
</script>
<template>
  <span class="money" :class="flow&&{negative:minor<0n,positive:minor>0n}" :title="hidden?undefined:c?.code" @pointerenter="enter" @pointerleave="leave()" @pointercancel="leave(true)">
    <template v-if="hidden&&revealed!==key">••••</template><template v-else>{{ !absolute && minor<0n?'−':(signed||flow) && minor>0n?'+':'' }}{{ digits[0] }}<span v-if="digits[1]" :class="{cents:!plain}">,{{digits[1]}}</span></template><span class="symbol"> {{ c?.name }}</span>
  </span>
</template>
