import {archivedBy,hidden,items,unitOptions,type ReceiptItem} from './model'

export const numberPattern=String.raw`\d{1,19}([.,]\d{1,18})?`
export function numberText(value?:string){
  return (value||'').trim().replace('.',',').replace(/^0+(?=\d)/,'').replace(/(,\d*?)0+$/,'$1').replace(/,$/,'')
}
// A printed line can have more digits than the debit currency supports. Keep them all.
export function price(value:string,currency:string){
  const asset=unitOptions.value.find(u=>u.code===currency)
  const suffix=currency?' '+(asset?.name||currency):''
  if(hidden.value)return '••••'+suffix
  const text=numberText(value)
  if(!/^\d+(,\d+)?$/.test(text))return (text||'—')+suffix
  const [whole,fraction='']=text.split(',')
  const tail=fraction.padEnd(Math.min(asset?.scale??0,2),'0')
  return whole.replace(/\B(?=(\d{3})+(?!\d))/g,' ')+(tail?','+tail:'')+suffix
}
export function description(item:ReceiptItem){
  return (item.template?.trim()||item.name||'').replaceAll('___',numberText(item.quantity)||'___')
}
export function missing(item:ReceiptItem){
  if(!item.amount)return 'Укажи сумму'
  if(item.template?.includes('___')&&!item.quantity)return 'Укажи количество'
  if(!item.ref||items.value[item.ref]?.kind!=='category'||archivedBy.value.has(item.ref))return 'Выбери категорию'
  return ''
}
