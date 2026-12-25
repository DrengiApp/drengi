import {instants,localDate,offsetText,utc} from './dateTime'
import {cutLabel,historyTime,instant,items,label,recordedOffset,type Line,type RecordedClock,type TimePreview} from './model'

type Rule={mode:'keepWall'|'keepInstant'|'shift'|'set';targetZone?:string;targetOffset?:string;wall?:string;shiftSeconds?:number}
type Check=TimePreview['items'][number]
export type TimeResult=Pick<Check,'status'|'crossing'|'issue'|'offsets'>&{
  lines:Pick<Check['lines'][number],'id'|'before'|'after'>[]
}

function clock(row:Line):RecordedClock{
  return {wall:row.wall.replace(' ','T'),occurredAt:instant(row).toISOString().slice(0,19)+'Z',
    localTime:historyTime(row).replace(' ','T'),recordedZone:row.zone==='archive'||/^[+-]/.test(row.zone)?null:row.zone,
    recordedOffset:recordedOffset(row),calculatedOffset:row.zone==='archive'}
}

function fixedOffset(text:string){
  const parts=text.match(/^([+-])(\d\d):([0-5]\d)(?::([0-5]\d))?$/)
  if(!parts)throw Error('Смещение от UTC укажи со знаком, например +02:00.')
  const n=Number(parts[2])*3600+Number(parts[3])*60+Number(parts[4]||0)
  if(n>14*3600)throw Error('Смещение от UTC за пределами 14 часов.')
  return parts[1]==='-'?-n:n
}

// Compare exactly the fields displayed, including the calendar date in the journal.
export function sameClock(a:RecordedClock|null,b:RecordedClock|null){
  return a===b||!!a&&!!b&&a.wall===b.wall&&a.occurredAt===b.occurredAt&&a.localTime.slice(0,19)===b.localTime.slice(0,19)
    &&a.recordedZone===b.recordedZone&&a.recordedOffset===b.recordedOffset&&a.calculatedOffset===b.calculatedOffset
}

export function previewTime(rows:Line[],rule?:Rule):TimeResult{
  const result:TimeResult={status:'conflict',crossing:null,lines:rows.map(row=>({id:row.id,before:clock(row),after:null}))}
  if(!rule)return result
  const {mode,targetZone}=rule
  const offset=rule.targetOffset?fixedOffset(rule.targetOffset):0
  const name=targetZone||offsetText(offset)
  let locked=''
  const after:RecordedClock[]=[]
  for(const row of rows){
    const previous=instant(row).getTime()
    let ms=previous+(rule.shiftSeconds||0)*1000
    if(mode==='keepWall'||mode==='set'){
      const wall=rule.wall||row.wall
      if(rule.targetOffset)ms=utc(wall)-offset*1000
      else{
        const times=instants(wall,name)
        if(!times.length)throw Error('При переводе часов такого времени нет. Выбери другое время.')
        if(times.length>1)return {...result,issue:'Часы перевели назад. Уточни смещение.',
          offsets:times.map(t=>offsetText((utc(wall)-t)/1000))}
        ms=times[0]
      }
    }
    const at=new Date(ms)
    const wall=targetZone?localDate(at,targetZone):new Date(ms+offset*1000).toISOString().slice(0,19)
    if(rule.targetOffset&&utc(wall)-ms!==offset*1000)throw Error('Смещение не подходит к поясу на эту дату. Проверь перевод часов.')
    if(wall<'1900-01-01'||wall>='2101-01-01')throw Error('Нужна дата между 1900 и 2100 годами.')
    after.push(clock({...row,wall,zone:name,moment:at.toISOString()}))
    const cut=items.value[row.account]?.through
    if(cut&&Math.min(previous,ms)<=Date.parse(cut))locked='«'+label(row.account)+'» сверено по '+cutLabel(cut)+' включительно. Период закрыт.'
  }
  result.lines.forEach((l,i)=>l.after=after[i])
  result.status=locked?'locked':result.lines.every(l=>sameClock(l.before,l.after))?'same':'change'
  if(locked)result.issue=locked
  for(const [part,n] of [['year',4],['month',7],['day',10]] as const){
    if(result.lines.some(({before,after})=>before.localTime.slice(0,n)!==after!.localTime.slice(0,n))){
      result.crossing=part
      break
    }
  }
  return result
}
