export const localDate=(d:Date,timeZone:string)=>new Intl.DateTimeFormat('sv-SE',{timeZone,dateStyle:'short',timeStyle:'medium',hourCycle:'h23'}).format(d)

export const utc=(wall:string)=>Date.parse(wall.replace(' ','T')+'Z')
const pad=(s:string)=>s.padStart(2,'0')

export function offsetText(seconds:number){
  const n=Math.abs(seconds)
  return (seconds<0?'-':'+')+[Math.floor(n/3600),Math.floor(n%3600/60),...(n%60?[n%60]:[])].map(v=>pad(String(v))).join(':')
}

export type TimeRange={basis:'wall'|'instant';start:string;end:string;zone:string;offset?:string;startChoice?:number;endChoice?:number}
export const seconds=(text:string)=>text.length===16?text+':00':text
export function precisePeriod(range:TimeRange){
  function edge(key:'start'|'end'){
    const text=seconds(range[key])
    if(!text)throw Error('Укажи обе границы периода.')
    if(range.basis==='wall')return text
    if(!range.zone){
      const offset=range.offset?.trim()||''
      if(!/^[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00)$/.test(offset))throw Error('Укажи смещение границ, например +03:00.')
      return new Date(text+offset).toISOString().slice(0,19)+'Z'
    }
    const options=instants(text,range.zone)
    if(!options.length)throw Error('При переводе часов такого времени нет. Выбери другое время.')
    const ms=options.length===1?options[0]:options.find(t=>t===range[key==='start'?'startChoice':'endChoice'])
    if(ms===undefined)throw Error('Это время было дважды. Выбери смещение.')
    return new Date(ms).toISOString().slice(0,19)+'Z'
  }
  const fromAt=edge('start'),beforeAt=edge('end')
  if(fromAt>=beforeAt)throw Error('Конец периода должен быть позже начала.')
  return {timeBasis:range.basis,fromAt,beforeAt}
}

export function zoneHint(now:Date,zone:string){
  const wall=localDate(now,zone)
  const minutes=Math.round((utc(wall)-now.getTime())/60000)
  const offset=(minutes<0?'-':'+')+Math.floor(Math.abs(minutes)/60)+':'+pad(String(Math.abs(minutes)%60))
  return zone+', '+offset+', сейчас '+wall.slice(11,16)
}

// Check both sides of a possible clock change, in the same order as Clock::at.
export function instants(when:string,zone:string){
  const wall=utc(when)
  if(!Number.isFinite(wall))return []
  const local=(ms:number)=>localDate(new Date(ms),zone)
  const offsets=new Set([wall-86400000,wall+86400000].map(t=>utc(local(t))-t))
  return [...offsets].map(delta=>wall-delta).filter(t=>local(t)===when.replace('T',' '))
}

export function parseDateTime(text:string,zone:string){
  let [date,time,extra]=text.trim().split(/\s+|T/i)
  if(date.includes(':'))[time,date]=[date,time]
  const ru=date?.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/)
  if(ru)date=ru[3]+'-'+pad(ru[2])+'-'+pad(ru[1])
  const clock=time?.match(/^(\d{1,2}):(\d{2})(?::(\d{2})(?:[.,]\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/i)
  if(extra!==undefined||!/^\d{4}-\d{2}-\d{2}$/.test(date)||!clock)
    throw Error('Введи время и дату, например 14:05:30 21.12.2026.')
  const [,h,m,s='00',offset]=clock
  const stamp=date+'T'+pad(h)+':'+m+':'+s
  const check=new Date(stamp+'Z')
  if(!Number.isFinite(check.valueOf())||check.toISOString().slice(0,19)!==stamp)throw Error('Проверь дату и время.')
  const instant=offset?Date.parse(stamp+offset.toUpperCase()):undefined
  if(instant!==undefined&&!Number.isFinite(instant))throw Error('Проверь смещение часового пояса.')
  const local=(ms:number)=>localDate(new Date(ms),zone)
  const when=instant===undefined?stamp.replace('T',' '):local(instant)
  if(when.slice(0,10)<'1900-01-01'||when.slice(0,10)>'2100-12-31')throw Error('Нужна дата между 1900 и 2100 годами.')

  const candidates=instants(when,zone)
  if(!candidates.length)throw Error('При переводе часов такого времени нет. Выбери другое время.')
  const fold=instant!==undefined&&candidates.length>1?candidates.indexOf(instant):undefined
  return {when,fold}
}
