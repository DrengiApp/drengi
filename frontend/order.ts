import {computed,ref,type Ref} from 'vue'
import {api,bootstrap,canNest,changes,items,parentKind,parentsFor,requestKey,state,toast,unitOptions} from './model'

type Drop={id:string;edge:'inside'|'before'|'after';parent:string|null}

// A move describes a single gap in the tree. Hidden siblings keep their relative order.
export function useOrder(reveal:(id:string)=>void,assetTab:()=>boolean,archive:Ref<boolean>){
  const assets=computed(()=>unitOptions.value.filter(c=>!c.main).map(c=>({...c,kind:'asset' as const,parent:null})))
  const find=(id:string)=>assetTab()?assets.value.find(c=>c.id===id):items.value[id]
  const source=ref<ReturnType<typeof find>>(), dragging=ref(false), drop=ref<Drop>()
  const parent=ref(''), before=ref(''), busy=ref(false), error=ref('')
  let revision=0, request=requestKey()
  const parents=computed(()=>source.value&&source.value.kind!=='asset'?parentsFor(parentKind(source.value),source.value.debt,source.value,archive.value):[])
  function siblings(folder:string|null){
    const item=source.value!
    const rows=item.kind==='asset'?assets.value:state.value!.objects.filter(o=>!o.is_default && parentKind(o)===parentKind(item) && o.parent===folder &&
      o.debt===item.debt && o.excluded===item.excluded)
    return archive.value?rows:rows.filter(o=>!o.hidden||o.id===item.id)
  }
  const neighbors=computed(()=>source.value?siblings(parent.value||null).filter(o=>o.id!==source.value!.id)
    .map(({id,name,icon,hidden,hint,keywords})=>({id,name,icon,hidden,hint,keywords})):[])
  function start(id:string,event?:DragEvent){
    const item=find(id)
    if(busy.value||!item||(event&&!(event.currentTarget as HTMLElement).draggable))return
    source.value=item
    revision=state.value!.revision
    request=requestKey()
    error.value=''
    if(event?.dataTransfer){
      dragging.value=true
      event.dataTransfer.effectAllowed='move'
      event.dataTransfer.setData('text/plain','')
    }else{
      parent.value=item.parent||''
      const rows=siblings(item.parent)
      before.value=rows[rows.findIndex(o=>o.id===id)+1]?.id||''
    }
  }
  function over(event:DragEvent,id:string){
    const item=source.value, target=find(id)
    drop.value=undefined
    if(!dragging.value||!item||!target||id===item.id)return
    const rect=(event.currentTarget as HTMLElement).getBoundingClientRect()
    const y=(event.clientY-rect.top)/rect.height
    let edge:Drop['edge']=y<.5?'before':'after'
    let folder:string|null=null
    if(item.kind!=='asset'&&target.kind!=='asset'){
      if(target.is_default||parentKind(target)!==parentKind(item)||target.debt!==item.debt||target.excluded!==item.excluded)return
      if(target.kind!=='account'&&y>.24&&y<.76)edge='inside'
      folder=edge==='inside'?target.id:target.parent
      if(folder&&!canNest(folder,item))return
    }else if(item.kind!==target.kind)return
    event.preventDefault()
    if(event.dataTransfer)event.dataTransfer.dropEffect='move'
    drop.value={id,edge,parent:folder}
  }
  function end(){
    source.value=drop.value=undefined
    dragging.value=false
  }
  async function move(folder:string|null,anchor:string|null=null,after=false){
    const item=source.value
    if(!item||busy.value)return
    if(item.parent===folder){
      const ids=siblings(folder).map(o=>o.id)
      const index=ids.indexOf(item.id)
      ids.splice(index,1)
      if(index===(anchor?ids.indexOf(anchor)+Number(after):ids.length)){end();return}
    }
    const mouse=dragging.value
    if(mouse)end()
    busy.value=true;error.value=''
    try{
      await api('move',request({id:item.id,kind:item.kind==='asset'?'asset':undefined,parent:folder,anchor,after,revision}))
      await bootstrap();changes.value++
      reveal(item.id)
      end();toast('Положение сохранено')
    }catch(e){
      error.value=(e as Error).message
      if(mouse)toast(error.value)
    }finally{busy.value=false}
  }
  function place(id:string){
    const d=drop.value
    if(d?.id===id)void move(d.parent,d.edge==='inside'?null:id,d.edge==='after')
  }
  return {source,dragging,drop,parent,before,parents,neighbors,busy,error,start,over,end,move,place}
}
