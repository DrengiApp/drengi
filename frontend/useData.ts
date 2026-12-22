import {ref, shallowRef, watch, onActivated, onDeactivated} from 'vue'
import {api, changes, ratesVersion, state, today, zone} from './model'

// A late response must never repaint a different day or filter.
export function useData<T extends Parameters<typeof api>[0]>(action:T, query:()=>object|null, delay=0) {
  type Value = Awaited<ReturnType<typeof api<T>>>
  const data=shallowRef<Value>()
  const error=ref('')
  const loading=ref(false)
  const reload=ref(0), active=ref(true)
  onDeactivated(()=>active.value=false)
  onActivated(()=>active.value=true)
  const priced=['balances','quotes','rateHistory','statement','report'].includes(action)
  watch(()=>{
    const params=active.value?query():null
    const prices=priced||action==='journal'&&params&&'target' in params&&!!params.target
    return [active.value?JSON.stringify(params):null,zone.value,state.value?.merged.length,changes.value,reload.value,
      prices&&ratesVersion.value,prices&&today.value] as const
  },([raw,z,merges],old,cancel)=>{
    // Cached rows can reference an account or currency that has just disappeared.
    if(old&&old[2]!==merges)data.value=undefined
    if(raw===null)return
    if (old && old[0]!==null && (old[0]!==raw || old[1]!==z)) data.value=undefined
    error.value=''
    if (raw==='null') {data.value=undefined;loading.value=false;return}
    const ctrl=new AbortController()
    loading.value=true
    const timer=setTimeout(async ()=>{
      try {
        const result=await api(action,JSON.parse(raw),ctrl.signal)
        if (!ctrl.signal.aborted) data.value=result as Value
      } catch(e) {
        if(!ctrl.signal.aborted){error.value=(e as Error).message;data.value=undefined}
      } finally {if(!ctrl.signal.aborted)loading.value=false}
    },delay)
    cancel(()=>{clearTimeout(timer);ctrl.abort()})
  },{immediate:true})
  return {data,error,loading,refresh:()=>reload.value++}
}
