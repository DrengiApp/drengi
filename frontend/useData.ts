import {ref, shallowRef, watch} from 'vue'
import {api, changes, ratesVersion, state, viewToday, viewZone, zone} from './model'

// A late response must never repaint a different day or filter.
export function useData<T extends Parameters<typeof api>[0]>(action:T, query:()=>object|null, delay=0, onError?:(e:unknown)=>void) {
  type Value = Awaited<ReturnType<typeof api<T>>>
  const data=shallowRef<Value>()
  const error=ref('')
  const loading=ref(false)
  const reload=ref(0)
  const priced=['balances','quotes','rateHistory','statement','report'].includes(action)
  watch(()=>{
    const params=query()
    const prices=priced||action==='journal'&&params&&'target' in params&&!!params.target
    return [JSON.stringify(params),zone.value,state.value?.merged.length,changes.value,reload.value,
      prices&&ratesVersion.value,prices&&viewToday.value,viewZone.value] as const
  },([raw,z,merges],old,cancel)=>{
    // Cached rows can reference an account or currency that has just disappeared.
    if(old&&old[2]!==merges)data.value=undefined
    if (old && (old[0]!==raw || old[1]!==z || old[7]!==viewZone.value)) data.value=undefined
    error.value=''
    if (raw==='null') {data.value=undefined;loading.value=false;return}
    const ctrl=new AbortController()
    loading.value=true
    // Debounce edits to the filters, not opening a screen or refreshing after a save.
    const wait=old && old[0]!==raw ? delay : 0
    const load=async ()=>{
      try {
        const result=await api(action,JSON.parse(raw),ctrl.signal)
        if (!ctrl.signal.aborted) data.value=result as Value
      } catch(e) {
        if(!ctrl.signal.aborted){error.value=(e as Error).message;data.value=undefined;onError?.(e)}
      } finally {if(!ctrl.signal.aborted)loading.value=false}
    }
    // Overlap the initial request with rendering. Later updates can coalesce within one turn.
    const timer=old ? setTimeout(load,wait) : undefined
    if(!old)void load()
    cancel(()=>{clearTimeout(timer);ctrl.abort()})
  },{immediate:true})
  return {data,error,loading,refresh:()=>reload.value++}
}
