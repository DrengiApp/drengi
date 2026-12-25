import {computed,watch,type Ref} from 'vue'
import {afterCut,cutLabel,exceptionTags,iso,items,kinds,label,path,state,today,units,zone,type Asset,type Filters,type Kind} from './model'
import {amount} from './money'
import {precisePeriod} from './dateTime'

export function hasFilters(f:Filters){
  return !!(f.text?.trim()||f.kind||f.asset||f.account||f.ref||f.tag||f.author||f.exceptions||f.interval||f.recordedZone||f.recordedOffset)
}

export const exceptionLabels={exclude:'Без исключительных операций',only:'Только исключительные операции'}
export const currency=(a:Asset)=>[a.name,a.code===a.name?'':a.code,a.hidden?'архив':''].filter(Boolean).join(' · ')
export function filterScope(f:Filters,includePeriod=true) {
  const at=(s:string)=>iso(s)+' '+s.slice(11,19)+(s.endsWith('Z')?' UTC':'')
  const period=f.timeBasis?(f.timeBasis==='wall'?'По часам записи':'По моменту')+' · с '+at(f.fromAt!)+' до '+at(f.beforeAt!)+' (не включая)':
    f.from==='1900-01-01'&&f.to===today.value?'Всё время':iso(f.from)+' — '+iso(f.to)
  return [includePeriod&&period,kinds[f.kind as Kind]||'Все виды',f.asset&&units.value[f.asset]&&currency(units.value[f.asset]),
    path(f.account),path(f.ref)+(f.exactRef?' (без вложенных)':''),f.tag&&'#'+path(f.tag),label(f.author),
    f.recordedZone?.replace('unnamed','Без названия пояса').replace('archive','Время из архива'),f.recordedOffset?.split(',').map(o=>'UTC'+o).join(', '),
    f.exceptions&&exceptionLabels[f.exceptions],f.text?.trim()&&'«'+f.text.trim()+'»',includePeriod&&f.after?'после '+cutLabel(f.after):''].filter(Boolean).join(' · ')
}

export function useFilters(filters:Ref<Filters>){
  watch([exceptionTags,()=>filters.value.tag],([tags,tag])=>{
    if(!tags.length||tag&&tags.includes(tag))delete filters.value.exceptions
  },{immediate:true})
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
    if(f.interval){
      try{
        Object.assign(f,precisePeriod(f.interval))
        f.from=f.interval.start.slice(0,10)
        f.to=f.interval.end.slice(0,10)
        if(f.to>'2100-12-31')f.to='2100-12-31'
        delete f.interval
      }catch(e){return {error:(e as Error).message}}
    }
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
