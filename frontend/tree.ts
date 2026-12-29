import {computed} from 'vue'
import {accounts,excludedFolder,favoriteAccounts,items,prefs,state,type Choice,type Item} from './model'

type Guide={id:string;trunk:boolean}
export type TreeRow=Choice & {guides?:Guide[];branch?:boolean;folded?:boolean;group?:boolean;folder?:boolean}

export function treeLevels(rows:{guides?:unknown[]}[]){
  return rows.reduce((max,r)=>Math.max(max,r.guides?.length||0),1)
}

const sections=[
  excludedFolder, {id:':debt',name:'Долги'},
  {id:':category',name:'Категории расходов'}, {id:':source',name:'Источники доходов'}
]

// Выбор по умолчанию и быстрые кнопки следуют порядку раскрытого дерева.
export const activeAccountTree=computed(()=>{
  const rows=accounts.value.filter(a=>!a.hidden)
  return rows.length?treeRows(rows,rows,[],favoriteAccounts.value):[]
})
export const defaultAccount=computed(()=>{
  const rows=activeAccountTree.value.filter(r=>!r.folder)
  if(rows.some(r=>r.id===prefs.defaultAccount))return prefs.defaultAccount
  const favorites=new Set(favoriteAccounts.value)
  return rows.find(r=>favorites.has(r.id))?.id || rows.find(r=>!items.value[r.id].debt)?.id || rows[0]?.id || ''
})

// Первая видимая звезда в ветке задаёт место всей ветки среди соседей.
export function favoriteOrder(favorites:string[], visible:Set<string>){
  const rank=new Map<string,number>()
  for(const id of favorites){
    if(!visible.has(id))continue
    let key:string|null=id
    while(key&&!rank.has(key)){
      rank.set(key,rank.size)
      const row:Item|undefined=items.value[key]
      key=row?.parent || (row?.excluded?':excluded':row?.debt?':debt':null)
    }
  }
  const position=(o:Choice)=>items.value[o.id]?.is_default?-1:rank.get(o.id)??rank.size
  return (a:Choice,b:Choice)=>position(a)-position(b)
}

export function treeRows(options:Choice[],matches:Choice[],folds:string[],favorites:string[]=[]){
  const allowed=new Set(options.map(o=>o.id))
  const mixed=options.some(o=>items.value[o.id]?.kind==='source') && options.some(o=>items.value[o.id]?.kind==='category')
  const ids=new Set<string>()
  // Родительские папки могут отсутствовать в списке доступных вариантов.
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
  const roots:Choice[]=[...children.get(null)||[]]
  for(const section of sections)if(children.has(section.id)||matches.some(o=>o.id===section.id))roots.push(section)
  if(favorites.length){
    const compare=favoriteOrder(favorites,ids)
    roots.sort(compare)
    for(const group of children.values())group.sort(compare)
  }
  for(const root of roots)visit(root,[])
  return result
}
