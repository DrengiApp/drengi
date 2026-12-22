import {computed,watch,type Ref} from 'vue'
import {afterCut,type Filters,items,state,units,zone} from './model'
import {amount} from './money'

export function hasFilters(f:Filters){
  return !!(f.text?.trim()||f.kind||f.asset||f.account||f.ref||f.tag||f.author)
}

export function useFilters(filters:Ref<Filters>){
  watch([()=>filters.value.account,()=>items.value[filters.value.account!]?.through,zone],([account,cut],[previous])=>{
    const f=filters.value
    if(!f.after)return
    if(account!==previous||f.after!==cut)delete f.after
    else f.from=afterCut(f.after).slice(0,10)
  })
  watch(()=>state.value?.merged,rows=>{
    const f=filters.value
    for(const o of rows||[]){
      if(o.kind==='asset'){
        if(f.asset===o.id)f.asset=o.into
        if(f.target===o.id)f.target=o.into
      }else{
        const key=o.kind==='folder'||o.kind==='account'?'account':o.kind==='tag'?'tag':'ref'
        if(f[key]===o.id)f[key]=o.into
      }
    }
  },{immediate:true,flush:'sync'})
  return computed(()=>{
    const f={...filters.value}
    if(!f.from || !f.to || f.to<f.from)return {error:'Уточни начало и конец периода.'}
    if(f.asset && (f.min||f.max)) {
      try {
        if(f.min) f.min=String(amount(f.min,units.value[f.asset].scale,true))
        if(f.max) f.max=String(amount(f.max,units.value[f.asset].scale,true))
        if(f.min && f.max && BigInt(f.min)>BigInt(f.max))throw Error('Минимум больше максимума.')
      }catch(e){return {error:(e as Error).message}}
    }
    return {value:f}
  })
}
