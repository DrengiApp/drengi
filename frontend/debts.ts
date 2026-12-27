import {ref,shallowRef,watch} from 'vue'
import {api,changes,locked,replaced,state,type Line} from './model'

export type Unit={key:string;name:string;scale:number;code:string;instrument:string|null}
export type Amount=Pick<Unit,'key'|'code'|'scale'|'name'>&{minor:string}
export type Side='own'|'peer'
export type DebtScope='history'|'notes'|'balances'
export type DebtLink={
  scope:DebtScope;asOf:string|null
  account:string;id:string;state:'invite'|'join'|'verify'|'active'|'local';notes:boolean;origin:string|null
  checked:string|null;expires:string|null;protocol:number|null;issue:string|null;pendingMark:boolean;markIssue:string|null
  stale:boolean;busy:boolean;equal:boolean|null;differences:{code:string;scale:number;minor:string}[]
}
export type Balance={own:Unit|null;peer:Unit|null;manual:boolean;scale:number;ownMinor:string;peerMinor:string;difference:string;since:string|null}
export type Mark={at:string;through:string;side:Side;amounts:Amount[];previous:boolean;changed:boolean;own?:Amount[];peer?:Amount[]}
export type Movement={side:Side;asset:string;moment:string;wall:string;minor:string;running:string;note?:string;line?:Line}
type Pair={own:string;peer:string}
export type Mapping={revision:string;pairs:Pair[];proposals:Pair[]}
export type Comparison={equal:boolean;through:string;quote:string|null;since:string|null;balances:Balance[];marks:Mark[];mapping:Mapping}
export type DebtStatement=Comparison&{rows:Movement[];initial:Record<Side,Record<string,string>>;total:number;snapshot:string}
export type DebtView={status:Omit<DebtLink,'equal'|'differences'|'asOf'>}&(DebtStatement|Comparison&{quote:null}|{equal:null})

export const debtInvite=ref(location.hash.startsWith('#debt=')?location.origin+'/'+location.hash:'')
if(debtInvite.value)history.replaceState(null,'',location.pathname+location.search+'#settlements')
export const linked=shallowRef<Record<string,DebtLink>>({})
export const linksReady=ref(false),linkError=ref('')
export const activeLink=(link?:DebtLink)=>link?.state==='local'||link?.state==='active'
export const amountUnit=(unit:{code:string;scale:number},name=unit.code)=>({code:unit.code,scale:unit.scale,name})
export const discrepancy=(account:string)=>linked.value[account]?.equal===false

let timer=0, reading:AbortController|undefined
export async function refreshLinks(){
  clearTimeout(timer)
  reading?.abort()
  if(!state.value||locked.value||replaced.value){
    linked.value={}
    linkError.value=''
    linksReady.value=false
    return
  }
  if(!state.value.objects.some(o=>o.debt&&o.kind==='account')){
    linked.value={}
    linksReady.value=true
    return
  }
  if(document.hidden)return
  const ctrl=reading=new AbortController()
  let delay=30000
  try{
    const {links}=await api('debtList',{},ctrl.signal)
    if(ctrl.signal.aborted)return
    linked.value=Object.fromEntries(links.map(row=>[row.account,row]))
    linkError.value=''
    linksReady.value=true
    if(links.some(r=>r.busy||r.pendingMark||(!activeLink(r)&&!r.issue)))delay=2500
  }catch(e){
    if(!ctrl.signal.aborted)linkError.value=(e as Error).message
  }finally{
    if(!ctrl.signal.aborted)timer=window.setTimeout(refreshLinks,delay)
  }
}

export function followLinks(){
  watch([()=>state.value?.book.book,changes,locked,replaced],refreshLinks,{immediate:true})
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)void refreshLinks()})
}

export async function requestSync(link:DebtLink){
  if(link.origin)await api('debtChange',{action:'refresh',account:link.account,link:link.id})
  await refreshLinks()
}
