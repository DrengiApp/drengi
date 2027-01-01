type Check={signal:AbortSignal;resume:boolean;long:boolean;retry:boolean}

// One in-flight check per visible budget. A slow response moves the next check.
export function startSync(check:(request:Check)=>Promise<void>){
  let active=Date.now(),checked=active,hidden=document.hidden?active:undefined
  let timer=0,failures=0,current:AbortController|undefined
  const events=new AbortController()
  function later(delay:number){
    clearTimeout(timer)
    timer=window.setTimeout(()=>run(),delay)
  }
  async function run(resume=false,long=false){
    if(document.hidden||current)return
    clearTimeout(timer)
    checked=Date.now()
    const request=current=new AbortController()
    const timeout=window.setTimeout(()=>request.abort(),12000)
    try{
      await check({signal:request.signal,resume,long,retry:failures>0})
      if(current===request)failures=0
    }catch{
      if(current===request)failures=Math.min(failures+1,3)
    }finally{
      clearTimeout(timeout)
      if(current===request){
        current=undefined
        const idle=Date.now()-active
        const interval=idle>=300000?120000:idle>=60000?60000:15000
        later(Math.max(interval,15000*2**failures))
      }
    }
  }
  function pause(){
    clearTimeout(timer)
    current?.abort()
    current=undefined
  }
  function activity(){
    const now=Date.now(),idle=now-active
    active=now
    if(idle>=60000&&!failures&&!current){
      if(now-checked>=15000)void run()
      else later(15000-(now-checked))
    }
  }
  const options={signal:events.signal,passive:true,capture:true}
  for(const event of ['pointerdown','keydown','input','wheel'])document.addEventListener(event,activity,options)
  document.addEventListener('visibilitychange',()=>{
    if(document.hidden){
      hidden=Date.now()
      pause()
    }else{
      active=Date.now()
      void run(true,hidden!==undefined && active-hidden>30000)
      hidden=undefined
    }
  },options)
  // Spread clients that opened together over three seconds.
  if(!document.hidden)later(15000+Math.random()*3000)
  return ()=>{events.abort();pause()}
}
