import {watch,type Ref} from 'vue'
import {addDays,afterCut,items,monthStart,viewToday,viewZone,type Filters,type Preset} from './model'

export const presets={
  today:'Сегодня',yesterday:'Вчера','30d':'30 дней',month:'Месяц','last-month':'Прошлый месяц',
  year:'Год',all:'Всё время',after:'После сверки'
}

export function dates(preset:Preset,account?:string):Filters{
  const t=viewToday.value, start=monthStart(t), prev=addDays(start,-1)
  let from=start,to=t,after:string|undefined
  switch(preset){
    case 'today':from=t;break
    case 'yesterday':from=to=addDays(t,-1);break
    case '30d':from=addDays(t,-29);break
    case 'last-month':from=monthStart(prev);to=prev;break
    case 'year':from=t.slice(0,4)+'-01-01';break
    case 'all':from='1900-01-01';break
    case 'after':
      after=items.value[account!]?.through||undefined
      from=after?afterCut(after).slice(0,10):''
  }
  return {from,to,preset,after}
}
export const initialPeriod=(f:Partial<Filters>={}):Filters=>({
  ...f,...(f.from||f.interval?{from:f.from||f.interval!.start.slice(0,10),to:f.to||f.interval!.end.slice(0,10)}:dates(f.preset||'month',f.account))
})
export function followPeriod(model:Ref<Filters>){
  watch([viewToday,viewZone,()=>model.value.account,()=>items.value[model.value.account!]?.through],()=>{
    const f=model.value
    if(f.preset==='after'&&!f.account)f.preset='month'
    if(!f.account)delete f.since
    if(f.preset)Object.assign(f,dates(f.preset,f.account))
    if(f.since)f.from=afterCut(f.since).slice(0,10)
  })
}
