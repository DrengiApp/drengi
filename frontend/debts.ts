import {computed,ref,shallowRef,watch} from 'vue'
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

let nextCheck=0, reading:AbortController|undefined
const hasDebts=computed(()=>state.value?.objects.some(o=>o.debt&&o.kind==='account'))
function receive(links:DebtLink[]){
  linked.value=Object.fromEntries(links.map(row=>[row.account,row]))
  linkError.value=''
  linksReady.value=true
  nextCheck=Date.now()+30000
}
export function syncLinks(resume:boolean){
  if(reading || (!resume && Date.now()<nextCheck) || !hasDebts.value)return
  const previous=linked.value
  return (links:DebtLink[])=>{
    if(!reading && previous===linked.value)receive(links)
  }
}
export async function refreshLinks(){
  reading?.abort()
  reading=undefined
  nextCheck=0
  if(!state.value||locked.value||replaced.value){
    linked.value={}
    linkError.value=''
    linksReady.value=false
    return
  }
  if(!hasDebts.value){
    linked.value={}
    linkError.value=''
    linksReady.value=true
    return
  }
  if(document.hidden)return
  const ctrl=reading=new AbortController()
  const timer=window.setTimeout(()=>ctrl.abort(),12000)
  try{
    const {links}=await api('debtList',{},ctrl.signal)
    if(!ctrl.signal.aborted)receive(links)
  }catch(e){
    if(!ctrl.signal.aborted)linkError.value=(e as Error).message
  }finally{
    clearTimeout(timer)
    if(reading===ctrl)reading=undefined
  }
}

export function followLinks(){
  watch([()=>state.value?.viewer.access_id,changes,locked,replaced],([access],[previous])=>{
    // An ordinary edit cannot change balances on a link that doesn't exist.
    if(access && access===previous && !locked.value && !replaced.value &&
        Date.now()<nextCheck && !Object.keys(linked.value).length)return
    void refreshLinks()
  },{immediate:true})
}

export async function requestSync(link:DebtLink){
  if(link.origin)await api('debtChange',{action:'refresh',account:link.account,link:link.id})
  await refreshLinks()
}
