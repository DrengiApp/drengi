import {archivedBy,items,type ReceiptItem} from './model'

export const numberPattern=String.raw`\d{1,19}([.,]\d{1,18})?`
export function numberText(value?:string){
  return (value||'').trim().replace('.',',').replace(/^0+(?=\d)/,'').replace(/(,\d*?)0+$/,'$1').replace(/,$/,'')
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
