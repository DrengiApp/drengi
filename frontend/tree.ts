import {excludedFolder,items,state,type Choice,type Item} from './model'

type Guide={id:string;trunk:boolean}
export type TreeRow=Choice & {guides?:Guide[];branch?:boolean;folded?:boolean;group?:boolean;folder?:boolean}

const sections=[
  excludedFolder, {id:':debt',name:'Долги'},
  {id:':category',name:'Категории расходов'}, {id:':source',name:'Источники доходов'}
]

export function treeRows(options:Choice[],matches:Choice[],folds:string[]){
  const allowed=new Set(options.map(o=>o.id))
  const mixed=options.some(o=>items.value[o.id]?.kind==='source') && options.some(o=>items.value[o.id]?.kind==='category')
  const ids=new Set<string>()
  // Папки и уже выбранные теги могут отсутствовать в списке доступных вариантов.
  for(const row of matches){
    let node:Item|undefined=items.value[row.id]
    while(node&&!ids.has(node.id)){
      ids.add(node.id)
      node=node.parent?items.value[node.parent]:undefined
    }
  }
  // Порядок соседей задан справочником. У счетов и долгов нумерация независимая.
  const children=Map.groupBy(state.value!.objects.filter(o=>ids.has(o.id)),o=>
    o.parent || (o.excluded?':excluded':o.debt?':debt':mixed?':'+o.kind:null))
  const result:TreeRow[]=[]
  function visit(row:Choice,guides:Guide[]){
    const sub=children.get(row.id)||[]
    const branch=sub.length>0, folded=branch&&folds.includes(row.id)
    result.push({...row,guides,branch,folded,group:!allowed.has(row.id),folder:!items.value[row.id]||items.value[row.id].kind==='folder'})
    if(!folded)sub.forEach((child,i)=>visit(child,[...guides,{id:row.id,trunk:i<sub.length-1}]))
  }
  for(const root of children.get(null)||[])visit(root,[])
  for(const section of sections)if(children.has(section.id)||matches.some(o=>o.id===section.id))visit(section,[])
  return result
}
