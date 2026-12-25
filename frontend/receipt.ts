import {archivedBy,hidden,items,unitOptions,type ReceiptItem} from './model'

export const numberPattern=String.raw`\d{1,19}([.,]\d{1,18})?`
export function receiptIssue(issue:string){
  // Older workers stored a form validation error when they discarded the parsed document.
  return issue==='Проверь поля чека.'?'Не удалось сохранить результат распознавания.':issue
}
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
  const template=item.template?.trim()||item.name||''
  const value=numberText(item.quantity)
  if(!value||!template.includes('___'))return template
  return template.replace(/\(([^()]*___[^()]*)\)/g,value==='1'?'':'$1').replaceAll('___',value).trim()
}
export function byPiece(unit?:string){
  return /^(?:шт|уп|упак|kom|komad|pcs?)\.?$/iu.test(unit?.trim()||'')
}
export function showQuantity(item:ReceiptItem){
  if(!item.quantity||item.template?.includes('___'))return false
  return numberText(item.quantity)!=='1'||!!item.unit&&!byPiece(item.unit)
}
export function itemSource(item:ReceiptItem){
  const lines=item.sourceLines
  if(lines&&lines.length>6)return {label:'Строки чека (всего '+lines.length+')',list:lines.join(', ')}
  if(lines?.length)return {label:'Строки чека '+lines.join(', ')}
  if(item.pages&&item.pages.length>1)return {label:'Страницы '+item.pages.join(', ')}
  return {label:item.page?'Страница '+item.page:''}
}
export function missing(item:ReceiptItem){
  if(!item.amount)return 'Укажи сумму'
  if(item.template?.includes('___')&&!item.quantity)return 'Укажи количество'
  if(!item.ref||items.value[item.ref]?.kind!=='category'||archivedBy.value.has(item.ref))return 'Выбери категорию'
  return ''
}
