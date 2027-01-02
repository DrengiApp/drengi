const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')

// Walk the same links an external client gets. The browser issues and revokes keys.
module.exports=async function testApi(base,member,token,browser,owner,counterpart){
  const root=base+'api/v1', headers={Authorization:'Bearer '+token}
  const visited=new Set()
  function record(method,url){
    const path=new URL(url).pathname.replace(/\/$/,'').replace('/budgets/'+member.book,'/budgets/{budget}')
      .replace(/\/(accounts|icons|assets|categories|sources|tags|transactions|receipts|requests)\/[^/]+/,'/$1/{id}')
    visited.add(method+' '+(path.startsWith('/icons/')?'/icons/{token}.png':path))
  }
  async function get(url,status=200,options={headers},allow='GET, HEAD'){
    assert.equal(new URL(url).origin,new URL(base).origin)
    const response=await fetch(url,{...options,redirect:'manual'})
    assert.equal(response.status,status,new URL(url).pathname+' returned '+response.status)
    if(status===405)assert.equal(response.headers.get('allow'),allow)
    assert.match(response.headers.get('content-type'),/^application\/json/)
    assert.match(response.headers.get('cache-control'),/no-store/)
    const body=await response.text()
    assert.ok(!body.includes(token)&&!body.includes(member.access)&&!body.includes(member.generation))
    if(url===root&&status===200)assert.ok(body.includes('Вася')&&body.includes(root))
    if(status===200&&url.startsWith(root))record('GET',url)
    const parsed=JSON.parse(body)
    if(parsed.actions?.delete)assert.equal(response.headers.get('etag'),parsed.actions.delete.ifMatch)
    return parsed
  }
  for(const url of [base+'api',base+'api/',root,root+'/']){
    assert.equal((await get(url,401,{})).error.code,'invalid_token')
    assert.equal((await get(url)).links.self,root)
  }
  const start=await get(root)
  const spec=await get(start.links.openapi,200,{})
  assert.deepEqual(spec,require('../contracts/openapi.json'))
  assert.equal(spec.info.version,start.version)
  const head=await fetch(root,{headers,method:'HEAD'})
  assert.equal(head.status,200)
  assert.equal(await head.text(),'')
  assert.equal(start.member.id,member.member)
  assert.equal(start.role,'member')
  assert.equal(start.key.scope,'ledger')
  assert.equal(start.budgets.length,1)
  assert.deepEqual((await get(start.links.budgets)).items,start.budgets)
  const budget=await get(start.budgets[0].links.self)
  assert.equal(budget.id,member.book)
  assert.equal(budget.mainAsset.code,'USD')
  assert.equal(budget.links.self,start.links.budget)
  const links=budget.links
  await get(root+'/budgets/personal/transactions',401)
  await get(links.self+'/unknown',404)
  assert.ok(!budget.actions)
  await get(links.transactions,403,{headers,method:'POST'})
  await get(links.accounts,403,{headers,method:'POST'})
  await get(links.authors,405,{headers,method:'POST'})
  const accounts=(await get(links.accounts)).items
  const cash=await get(accounts.find(a=>a.id==='cash').links.self)
  assert.equal(cash.name,'Наличные')
  assert.equal(cash.description,'')
  assert.ok(cash.iconId)
  assert.ok(!cash.links.icon&&!('icon' in cash))
  const withIcon=await get(cash.links.self+'?icon=url')
  assert.equal(withIcon.icon.id,cash.iconId)
  assert.ok(!('iconId' in withIcon))
  assert.equal((await get(links.icons)).items.length,14)
  await get(links.accounts+'?icon=png',422)
  await get(cash.links.self+'?icon=data',401,{})
  await get(links.icons,401,{})
  await get(links.icons,403,{headers,method:'POST'})
  await get(links.icons+'/unknown',404)
  for(const url of [links.accounts+'/unknown',links.accounts+'/unknown/statement',links.balances+'?account=unknown']){
    assert.equal((await get(url,404)).error.code,'not_found')
  }
  const categories=(await get(links.categories)).items, sources=(await get(links.sources)).items
  for(const [first,...rest] of [categories,sources]){
    assert.equal(first.isDefault,true)
    assert.ok(rest.every(i=>i.isDefault===false))
  }
  assert.ok(categories.some(i=>i.id==='food'))
  assert.ok((await get(links.authors)).items.some(i=>i.id===member.member))
  assert.ok((await get(links.assets)).items.some(i=>i.code==='EUR'&&i.scale===2))
  assert.ok(Array.isArray((await get(links.tags)).items))
  assert.ok((await get(links.rates+'?date=2025-01-14')).items.some(i=>i.assetId==='eur'))
  const balance=await get(cash.links.balances+'&date=2025-01-14')
  assert.deepEqual(balance.items,[{accountId:'cash',assetId:'eur',amount:'37.50',minor:'3750'}])
  assert.equal((await get(cash.links.balances+'&date=2025-01-14&target=eur')).valuation.amount,'37.50')
  const unavailable=await get(cash.links.balances+'&date=2025-01-14&target=btc')
  assert.equal(unavailable.valuation.amount,null)
  assert.deepEqual(unavailable.valuation.missingAssetIds,['btc'])
  assert.deepEqual((await get(links.summary+'?to=2025-01-31')).items,
    [{assetId:'eur',income:'0.00',expense:'12.50',net:'-12.50'}])
  assert.equal((await get(cash.links.balances+'&through=2025-01-13T00:00:00Z')).items[0].amount,'-12.50')
  for(const query of ['date=2025-02-29','through=2025','timezone=nonsense','date[]=2025','book=other']){
    assert.equal((await get(links.balances+'?'+query,422)).error.code,'invalid_parameter')
  }
  const view=(data,page)=>{
    const url=new URL(data.links.web)
    assert.equal(url.origin,new URL(base).origin)
    assert.equal(url.searchParams.get('book'),start.budgets[0].id)
    assert.ok(url.hash.startsWith('#'+page+'?'))
    const params=new URLSearchParams(url.hash.split('?')[1])
    assert.match(params.get('v'),/^[\w-]{12}$/)
    assert.ok(!params.has('cursor')&&!params.has('limit'))
    return params
  }
  assert.equal(view(balance,'balances').get('balanceAccount'),'cash')
  const summary=view(await get(links.summary+'?period=last-month&timezone=Europe/Berlin'),'report')
  assert.equal(summary.get('period'),'last-month')
  assert.equal(summary.get('tz'),'Europe/Berlin')
  const journal=await get(cash.links.transactions+'&period=all&limit=1')
  assert.equal(view(journal,'journal').get('period'),'all')
  assert.ok(!new URL(journal.links.next).searchParams.has('from'))
  assert.equal((await get(journal.links.next)).links.web,journal.links.web)
  for(const bad of ['period=all&from=2026-01-01','period=oops','period=after','period=today&type=opening']){
    await get(links.transactions+'?'+bad,422)
  }
  const precise=view(await get(links.transactions+'?timeBasis=instant&fromAt=2025-01-01T01:00:00%2B01:00&beforeAt=2025-01-02T00:00:00Z&type=expense'),'journal')
  assert.equal(precise.get('start'),'2025-01-01T00:00:00')
  assert.equal(precise.get('type'),'expense')
  const period='from=2025-01-01&to=2025-01-31&limit=1'
  const statement=await get(cash.links.statement+'?'+period)
  assert.equal(view(statement,'statement').get('account'),'cash')
  assert.equal(statement.totals[0].closingMinor,'3750')
  assert.equal(statement.items[0].runningMinor,'3750')
  assert.equal((await get(statement.links.next)).items[0].runningMinor,'-1250')
  const first=await get(cash.links.transactions+'&'+period)
  assert.equal(first.items.length,1)
  const transfer=first.items[0]
  assert.deepEqual(transfer.lines.map(r=>[r.role,r.amount,r.matched]),[['from','-50.00',false],['to','50.00',true]])
  assert.equal((await get(transfer.links.self)).id,transfer.id)
  const second=await get(first.links.next)
  assert.equal(second.items[0].type,'expense')
  assert.equal(second.links.next,null)
  await get(first.links.next+'&tag=unknown',422)
  for(const query of ['limit=0','limit=101','cursor=bad','from=2025-02-01&to=2025-01-01','type=other','author[]=0','tag=a%20b']){
    await get(links.transactions+'?'+query,422)
  }
  const line={when:'2024-02-01 23:40:00',kind:'expense',account:'cash',asset:'eur',ref:'food',minor:'-1'}
  const created=await browser('save',{request:randomUUID(),lines:[line]})
  assert.equal((await get(first.links.next,409)).error.code,'snapshot_changed')
  await get(statement.links.next,409)
  const edited=await browser('save',{request:randomUUID(),...created,lines:[{...line,minor:'-2'}]})
  const day=await get(links.transactions+'?from=2024-02-02&to=2024-02-02&timezone=Europe%2FBerlin')
  assert.equal(day.items[0].lines[0].amount,'-0.02')
  assert.equal(day.items[0].version,String(edited.version))
  const web=day.items[0].links.web
  assert.ok(web.startsWith(base+'#t/'+budget.id+'/') && web.endsWith('/'+created.op))
  assert.equal((await get(day.items[0].links.self)).links.web,web)
  assert.equal((await get(cash.links.statement+'?from=2024-02-01&to=2024-02-02')).items.find(r=>r.transactionId===created.op).links.web,web)
  assert.ok(!('timeCounts' in day)&&!('wall' in day.items[0].lines[0]))
  const detail=(await get(day.items[0].links.self+'?timeDetails=true')).lines[0]
  assert.equal(detail.wall,'2024-02-01T23:40:00')
  assert.equal(detail.calculatedOffset,false)
  const exact={timeBasis:'wall',fromAt:detail.wall,beforeAt:'2024-02-01T23:40:01',
    timezone:'Europe/Berlin',recordedZone:detail.recordedZone,recordedOffset:detail.recordedOffset,timeDetails:true}
  const at=(params={},status)=>get(links.transactions+'?'+new URLSearchParams({...exact,...params}),status)
  const hit=await at()
  assert.deepEqual(hit.items[0].lines[0],{...detail,matched:true})
  assert.deepEqual(hit.timeCounts.recordedZone,[{value:detail.recordedZone,count:1}])
  assert.ok(!('from' in hit))
  assert.equal((await at({timeBasis:'instant',fromAt:detail.occurredAt,beforeAt:'2024-02-02T12:00:00+02:00'})).items.length,1)
  assert.equal((await at({fromAt:'2024-02-01T12:00:00',beforeAt:detail.wall})).items.length,0)
  for(const bad of [{from:'2024-02-01'},{timeBasis:'instant'},{beforeAt:detail.wall},{fromAt:detail.occurredAt},
    {fromAt:'2024-02-30T00:00:00'},{recordedOffset:'+14:01'},{recordedZone:'Bad/Zone'},{type:'opening'},{timeDetails:'yes'}]){
    await at(bad,422)
  }
  await browser('void',{request:randomUUID(),...edited,reason:'Проверка синхронизации'})
  const feed=await get(links.updates+'&limit=2')
  assert.deepEqual(feed.items.map(i=>i.action),['create','edit'])
  const last=await get(feed.links.next)
  assert.equal(last.items[0].action,'void')
  assert.equal(last.items[0].transactionId,created.op)
  assert.equal(last.nextAfter,last.revision)
  assert.equal(last.links.next,null)
  assert.deepEqual((await get(last.links.poll)).items,[])
  await get(day.items[0].links.self,404)
  await get(links.changes+'?after=999999999999999999999',422)
  const when='2024-05-01 12:00:00',leg={when,kind:'transfer',asset:'eur'}
  const charged=await browser('save',{request:randomUUID(),lines:[
    {...leg,account:'card',minor:'-1000'},{...leg,account:'cash',minor:'1000'},{...line,when,ref:'fee'}
  ]})
  const range='?from=2024-05-01&to=2024-05-01'
  const matches=await get(links.transactions+range+'&type=transfer&category=fee')
  assert.deepEqual(matches.items[0].lines.map(l=>[l.role,l.matched]),[['from',false],['to',false],['fee',true]])
  assert.deepEqual((await get(links.transactions+range+'&type=expense')).items,[])
  assert.deepEqual((await get(links.transactions+range+'&source=fee')).items,[])
  assert.deepEqual((await get(links.summary+range)).items,[{assetId:'eur',income:'0.00',expense:'0.01',net:'-0.01'}])
  // Same second, different operation. The amount is larger than JavaScript's safe integer range.
  const income=await browser('save',{request:randomUUID(),lines:[
    {when,kind:'income',account:'wallet_btc',asset:'btc',ref:sources[0].id,minor:'9007199254740993'}
  ]})
  const sameTime=await get(links.transactions+range+'&limit=1')
  assert.equal(sameTime.items[0].id,income.op)
  assert.equal(sameTime.items[0].lines[0].amount,'90071992.54740993')
  assert.equal((await get(sameTime.links.next)).items[0].id,charged.op)
  const narrow=await get(links.transactions+'?timeBasis=wall&fromAt=2024-05-01T12:00:00&beforeAt=2024-05-01T12:00:01&timeDetails=true&limit=1')
  assert.equal(narrow.timeCounts.recordedOffset[0].count,2)
  assert.equal((await get(narrow.links.next)).items[0].id,charged.op)
  assert.equal((await get(links.summary+range+'&asset=btc')).items[0].income,'90071992.54740993')
  await browser('void',{request:randomUUID(),...income,reason:'Проверка точности'})
  await browser('void',{request:randomUUID(),...charged,reason:'Проверка комиссии'})
  const account=cash.id, opening=await browser('openings',{account})
  const openingData={account,revision:opening.revision,rows:[{asset:'eur',minor:'10000',scale:2},{asset:'btc',minor:'-1',scale:8}]}
  assert.equal((await browser('saveOpenings',{...openingData,request:randomUUID()},409)).allowOnce,true)
  const saved=await browser('saveOpenings',{...openingData,request:randomUUID(),once:true})
  const old='from=1900-01-01&to=1900-01-01'
  const early=await get(cash.links.statement+'?'+old+'&asset=eur')
  assert.deepEqual(early.totals,[{assetId:'eur',initialMinor:'10000',incomingMinor:'0',outgoingMinor:'0',closingMinor:'10000'}])
  assert.deepEqual(early.items,[])
  const withOpening=await get(cash.links.statement+'?'+period+'&asset=eur')
  assert.equal(withOpening.items[0].runningMinor,'13750')
  assert.equal((await get(cash.links.balances+'&date=1900-01-01&target=eur')).items.length,2)
  assert.ok((await get(cash.links.transactions)).items.every(row=>row.type!=='opening'))
  const firstOpening=await get(cash.links.transactions+'&type=opening&limit=1&'+old)
  const secondOpening=await get(firstOpening.links.next)
  assert.equal(secondOpening.links.next,null)
  const records=[...firstOpening.items,...secondOpening.items]
  assert.deepEqual(records.map(r=>r.lines[0].minor).sort(),['-1','10000'])
  for(const r of records){
    assert.equal(r.type,'opening')
    assert.ok(!r.links.web)
    assert.equal(r.lines[0].occurredAt,null)
    assert.equal((await get(r.links.self)).lines[0].occurredAt,null)
  }
  await browser('saveOpenings',{account,request:randomUUID(),revision:saved.version,
    rows:records.map(r=>({id:r.lines[0].id,remove:true}))})
  // Join before queuing receipts. The worker can otherwise hold the peer budget lock and cause a 409.
  await settlements({get,browser,owner,counterpart,base,links,member,token})
  await writes({get,record,browser,owner,base,links,member,token,defaultCategory:categories[0].id,defaultSource:sources[0].id})
  const documented=Object.entries(spec.paths).flatMap(([path,methods])=>Object.keys(methods).map(m=>m.toUpperCase()+' '+path))
  assert.deepEqual([...visited].sort(),documented.sort())
  console.log('OK v1 discovery, contract, balances, summaries, fees, paired rows, snapshot paging and create/edit/void feed')
}

async function settlements({get,browser,owner,counterpart,base,links,member,token}){
  const debt=async (post,name)=>(await post('add',{kind:'account',name,debt:true,request:randomUUID()})).op
  const account=await debt(browser,'Для сверки'),peer=await debt(counterpart,'Частное название')
  const pay=minor=>counterpart('save',{request:randomUUID(),zone:'UTC',lines:[{account:peer,kind:'expense',
    ref:'food',asset:'eur',minor,note:'Частное примечание',when:'2025-03-13 19:00:00'}]})
  await pay('-2050')
  await pay('-1000')
  await browser('debtChange',{action:'invite',account,scope:'history'},403)
  const invite=await owner('debtChange',{action:'invite',account,scope:'history'})
  await counterpart('debtChange',{action:'join',account:peer,code:invite.code,scope:'history'})
  const item=await get(links.accounts+'/'+account)
  assert.equal(item.linked,true)
  const limited=await browser('createApiKey',{owner:member.member,name:'Только остатки',scope:'balances'})
  for(const url of [item.links.settlement,item.links.peerStatement]){
    await get(url,403,{headers:{Authorization:'Bearer '+limited.token}})
  }
  await browser('revokeApiKey',{id:limited.id})
  const data=await get(item.links.settlement+'?date=2025-03-13&timezone=UTC')
  assert.equal(data.through,'2025-03-13T23:59:59Z')
  assert.equal(data.equal,false)
  assert.equal(data.since,'2025-03-13T19:00:00Z')
  assert.equal(data.balances[0].peerMinor,'3050')
  assert.equal((await get(item.links.settlement+'?through=2025-03-13T18:59:59Z')).equal,true)
  const first=await get(item.links.peerStatement+'?from=2025-03-01&to=2025-03-31&limit=1')
  assert.equal(first.items[0].runningMinor,'3050')
  assert.equal((await get(first.links.next)).items[0].runningMinor,'2050')
  assert.deepEqual(Object.keys(first.items[0]).sort(),['assetKey','minor','occurredAt','runningMinor','wall'])
  assert.ok(!JSON.stringify([first,data]).includes('Частное'))
  const {call}=require('./mcp.cjs').client(base+'mcp/'+member.book,token)
  assert.ok((await call('find_catalog',{catalog:'accounts',query:'Для сверки'})).items[0].linked)
  assert.equal((await call('settlement',{account})).balances[0].peerAmount,'30.50')
  const p={account,from:'2025-03-01',to:'2025-03-31',limit:1}
  const page=await call('peer_statement',p)
  assert.equal(page.items[0].running,'30.50')
  assert.equal((await call('peer_statement',{...p,cursor:page.nextCursor})).items[0].amount,'20.50')
  await pay('-1')
  await get(first.links.next,409)
  await browser('debtChange',{action:'disconnect',account,link:invite.id})
  await get(item.links.settlement,404)
  await get(item.links.peerStatement,404)
  const light=await counterpart('debtChange',{action:'invite',account:peer,scope:'balances'})
  const join={action:'join',account,code:light.code,scope:'balances'}
  await browser('debtChange',join,403)
  const second=await owner('debtChange',join)
  const current=await get(item.links.settlement)
  assert.equal(current.scope,'balances')
  assert.equal(current.since,null)
  assert.deepEqual(current.marks,[])
  assert.equal((await get(links.accounts+'/'+account)).links.peerStatement,undefined)
  await get(item.links.settlement+'?date=2025-03-13',409)
  await get(item.links.peerStatement+'?from=2025-03-01&to=2025-03-31',409)
  assert.equal((await call('settlement',{account})).balances[0].peerAmount,'30.51')
  await browser('debtChange',{action:'disconnect',account,link:second.id})
  console.log('OK API and MCP debt comparison, private fields, peer-only paging, rights and revocation')
}

async function writes({get,record,browser,owner,base,links,member,token,defaultCategory,defaultSource}){
  const service=await owner('createServiceAccount',{name:'Импорт чеков',timezone:'Europe/Podgorica'})
  const bot=await owner('createApiKey',{owner:service.id,name:'Загрузка',scope:'catalog',writes:['create']})
  const editor=await browser('createApiKey',{owner:member.member,name:'Сверка',scope:'ledger',writes:['create','update','void']})
  const headers=key=>({Authorization:'Bearer '+key.token})
  const read=(key,url,status=200)=>get(url,status,{headers:headers(key)})
  async function send(key,action,data,status=200,request=randomUUID(),extra={}){
    assert.equal(new URL(action.href).origin,new URL(base).origin)
    const form=data instanceof FormData
    const res=await fetch(action.href,{method:action.method,redirect:'manual',
      headers:{...headers(key),...(data===undefined||form?{}:{'Content-Type':'application/json'}),
        'Idempotency-Key':request,...(action.ifMatch?{'If-Match':action.ifMatch}:{}),...extra},
      body:form||typeof data==='string'?data:JSON.stringify(data)})
    const body=await res.json()
    assert.ok([status].flat().includes(res.status),action.method+' '+new URL(action.href).pathname+' '+res.status+' '+(body.error?.message||''))
    assert.ok(!JSON.stringify(body).includes(key.token))
    if(res.status===201)assert.equal(res.headers.get('location'),body.links.resource||body.links.transaction||body.links.receipt||body.links.self)
    if(res.ok){
      if(!action.href.endsWith('/time-changes/preview'))assert.equal(body.requestId,request.toLowerCase())
      record(action.method,action.href)
    }
    return body
  }
  const access=await read(bot,links.self), create=access.actions.createTransaction
  assert.deepEqual(access.permissions,['budget:read','catalog:read','transactions:create'])
  assert.deepEqual(create,{method:'POST',href:links.transactions})
  assert.ok(!access.links.transactions&&!access.links.balances)
  assert.ok((await read(bot,links.accounts)).items.every(a=>!a.links?.balances&&!a.links?.transactions))
  await read(bot,links.transactions,403)
  await read(bot,links.balances,403)
  const view=await read(editor,base+'api/v1')
  assert.deepEqual(view.permissions.slice(-3),['transactions:create','transactions:update','transactions:void'])
  const line={type:'expense',occurredAt:'2025-02-01T16:00:00Z',accountId:'cash',assetId:'eur',
    categoryId:'food',amount:'-12.50',note:'Суп',tagIds:[]}
  const payload={lines:[line]}, request=randomUUID()
  await send({token},create,payload,403)
  await send(bot,{...create,href:base+'api/v1/budgets/personal/transactions'},payload,401)
  await send(bot,create,payload,400,'')
  await send(bot,create,'{',400)
  await send(bot,create,'{"lines":[{"amount":1e999}]}',422)
  await send(bot,create,payload,415,randomUUID(),{'Content-Type':'text/plain'})
  for(const invalid of [{...payload,once:true},{...payload,owner:'me'},{...payload,expectedVersion:'0'},[],
    ...[{amount:-12.5},{amount:'-1.234'},{minor:'-1250'},{authorId:'me'},{id:'1'},{tagIds:[null]},
      {categoryId:''},{categoryId:null},{categoryId:'missing'},{categoryId:defaultSource},
      {type:'opening'},{occurredAt:'2025-02-01T17:00'},{occurredAt:'2025-02-30T17:00:00Z'},
      {occurredAt:'2025-02-01T17:00:00+14:01'},{occurredAt:'2025-02-30T16:00:00+00:00'},
      {occurredAt:'1899-12-31T23:59:59-01:00'}].map(i=>({lines:[{...line,...i}]}))]){
    await send(bot,create,invalid,422)
  }
  const [a,b]=await Promise.all([send(bot,create,payload,201,request),send(bot,create,payload,201,request)])
  assert.equal(a.transactionId,b.transactionId)
  assert.deepEqual([a.replayed,b.replayed].sort(),[false,true])
  const reordered=Object.fromEntries(Object.entries(line).reverse())
  assert.equal((await send(bot,create,{lines:[reordered]},201,request.toUpperCase())).replayed,true)
  assert.ok(!a.links.transaction)
  assert.equal((await read(bot,a.links.self)).version,a.version)
  await read({token},a.links.self,403)
  await read(editor,a.links.self,404)
  await read(bot,links.transactions+'/'+a.transactionId,403)
  const conflict=await send(bot,create,{lines:[{...line,note:'Другое'}]},409,request)
  assert.equal(conflict.error.code,'idempotency_conflict')
  await send(editor,create,payload,409,request)
  const tx=await read(editor,links.transactions+'/'+a.transactionId)
  assert.equal(tx.lines[0].authorId,bot.owner)
  assert.equal(a.links.web,tx.links.web)
  await send(bot,create,{lines:[{...line,note:tx.links.web}]},403)
  assert.equal(tx.lines[0].occurredAt,'2025-02-01T16:00:00Z')
  assert.equal((await read(editor,tx.links.self+'?timeDetails=true')).lines[0].recordedZone,'UTC')
  assert.equal(tx.lines[0].minor,'-1250')
  assert.equal((await browser('operation',{op:tx.id})).changes[0].actor,'Импорт чеков · API')
  const {update,void:cancel}=tx.actions, id=tx.lines[0].id
  assert.deepEqual(update,{method:'PATCH',href:tx.links.self})
  await get(create.href,405,{headers:headers(editor),method:'PUT'},'GET, HEAD, POST')
  await get(update.href,405,{headers:headers(editor),method:'PUT'},'GET, HEAD, PATCH')
  await get(cancel.href,405,{headers:headers(editor)},'POST')
  const {categoryId,...unclassified}=line
  const split={expectedVersion:tx.version,lines:[{id,amount:'-10.00'},{add:true,...unclassified,amount:'-2.50',note:'Чай'}]}
  await send(bot,update,split,403)
  await send(bot,cancel,{expectedVersion:tx.version,reason:'Отмена'},403)
  await send(editor,update,{lines:split.lines},422)
  await send(editor,update,{...split,lines:[{id,authorId:'me'}]},422)
  await send(editor,update,{...split,lines:[{id,assetId:'btc'}]},422)
  await send(editor,update,{...split,lines:[{id,categoryId:''}]},422)
  await send(editor,update,{...split,lines:[{id,note:'1'},{id,note:'2'}]},422)
  await send(editor,update,{...split,lines:[{id,remove:true}]},422)
  await send(editor,update,{expectedVersion:tx.version,timezone:'Europe/Sofia',lines:[{id,note:'Обед'}]},422)
  await send(editor,update,{expectedVersion:tx.version,lines:[{id,occurredAt:'2025-02-01T17:00:00+01:60'}]},422)
  const editId=randomUUID()
  const edited=await send(editor,update,split,200,editId)
  assert.equal((await send(editor,update,split,200,editId)).replayed,true)
  assert.equal((await send(editor,update,split,409)).error.code,'version_conflict')
  const next=await read(editor,tx.links.self)
  assert.equal(edited.version,next.version)
  assert.deepEqual(next.lines.map(l=>l.categoryId),[categoryId,defaultCategory])
  assert.deepEqual(next.lines.map(l=>[l.note,l.amount,l.authorId]),[['Суп','-10.00',bot.owner],['Чай','-2.50',member.member]])
  assert.equal((await owner('operation',{op:tx.id})).changes[0].actor,'Вася · API')
  await send(editor,cancel,{expectedVersion:tx.version,reason:'Отмена'},409)
  await send(editor,cancel,{expectedVersion:next.version},422)
  await send(editor,cancel,{expectedVersion:next.version,reason:' \u00a0 '},422)
  const cancelId=randomUUID(),voidBody={expectedVersion:next.version,reason:'Повторный чек'}
  const removed=await send(editor,cancel,voidBody,200,cancelId)
  assert.equal(removed.action,'void')
  assert.equal((await send(editor,cancel,voidBody,200,cancelId)).replayed,true)
  await read(editor,tx.links.self,404)
  assert.equal((await send(bot,create,payload,201,request)).transactionId,tx.id)
  await read(editor,tx.links.self,404)
  const history=await browser('history',{op:tx.id})
  assert.deepEqual(history.changes.map(h=>h.action),['void','edit','create'])
  assert.equal(history.changes[0].reason,voidBody.reason)
  assert.equal((await read(editor,removed.links.self)).action,'void')

  const credit=await send(editor,create,{lines:[{...unclassified,type:'income',amount:'1'}]},201)
  const credited=await read(editor,credit.links.transaction)
  assert.equal(credited.lines[0].sourceId,defaultSource)
  await send(editor,credited.actions.void,{expectedVersion:credited.version,reason:'Проверка источника'})

  const grant=right=>browser('createApiKey',{owner:member.member,name:right,scope:'ledger',writes:[right]})
  const revise=await grant('update'), undo=await grant('void')
  const leg={type:'transfer',occurredAt:line.occurredAt,assetId:'eur'}
  const pair=[{...leg,accountId:'cash',minor:'-1000'},{...leg,accountId:'card',minor:'1000'}]
  const payment={lines:[...pair,{...line,categoryId:'fee',amount:'-0.40'}]}
  await send(revise,create,payment,403)
  // The key authenticated even though the write transaction rolled back.
  const {keys}=await browser('apiKeys',{})
  assert.ok(keys.find(k=>k.id===revise.id).lastUsed)
  assert.equal(keys.find(k=>k.id===undo.id).lastUsed,null)
  await send(editor,create,{lines:pair.slice(0,1)},422)
  const sent=await send(editor,create,payment,201)
  const move=await read(revise,sent.links.transaction)
  assert.equal(move.links.web,sent.links.web)
  const hash='aB12'.repeat(16)
  const external='https://example.org/tx/'+hash+'?memo='+'x'.repeat(180)+'&test=1#details'
  const linked=await send(editor,create,{lines:[{...unclassified,note:'Компенсация '+move.links.web+' '+external}],
    externalLinks:[{url:external,title:'Квитанция'}]},201)
  const related=await read(editor,linked.links.transaction)
  assert.equal(related.lines[0].note,'Компенсация')
  assert.deepEqual(related.externalLinks,[{url:external,title:'Квитанция'}])
  const byLink=(endpoint,text)=>read(editor,endpoint+'?'+new URLSearchParams({period:'all',text}))
  for(const text of [hash.toUpperCase(),external,'КВИТАНЦИЯ']){
    const page=await byLink(links.transactions,text)
    assert.deepEqual(page.items.map(t=>t.id),[related.id])
    assert.equal(new URLSearchParams(new URL(page.links.web).hash.split('?')[1]).get('text'),text)
  }
  assert.equal((await byLink(links.summary,'квитанц')).items[0].expense,'12.50')
  assert.deepEqual((await byLink(links.accounts+'/cash/statement',hash)).items.map(r=>r.transactionId),[related.id])
  await read(editor,links.transactions+'?text='+'x'.repeat(4097),422)
  await send(editor,related.actions.update,{expectedVersion:related.version,externalLinks:[{url:'javascript:alert(1)'}]},422)
  assert.equal(related.related[0].links.web,move.links.web)
  assert.equal((await read(editor,sent.links.transaction)).related[0].incoming,true)
  await send(editor,move.actions.update,{removeRelated:[related.links.web],expectedVersion:move.version},409)
  const unlink={removeRelated:[move.links.web],removeExternalLinks:[external],expectedVersion:related.version}
  const removedLink=await send(editor,related.actions.update,unlink)
  await send(editor,related.actions.update,unlink,409)
  const afterUnlink=await read(editor,linked.links.transaction)
  assert.deepEqual(afterUnlink.related,[])
  assert.deepEqual(afterUnlink.externalLinks,[])
  assert.deepEqual((await byLink(links.transactions,hash)).items,[])
  assert.deepEqual(afterUnlink.lines,related.lines)
  await send(editor,related.actions.void,{expectedVersion:removedLink.version,reason:'Проверка связи'})
  const reverse=await read(undo,sent.links.transaction)
  assert.deepEqual(move.lines.map(l=>l.role),['from','to','fee'])
  assert.equal(move.lines[2].categoryId,'fee')
  assert.deepEqual(Object.keys(move.actions),['update'])
  assert.deepEqual(Object.keys(reverse.actions),['void'])
  const patch=note=>({expectedVersion:move.version,lines:[{id:move.lines[2].id,note}]})
  const voidMove={expectedVersion:move.version,reason:'Возврат'}
  await send(revise,reverse.actions.void,voidMove,403)
  await send(undo,move.actions.update,patch('Комиссия'),403)
  const settings=async change=>browser('settings',{request:randomUUID(),account:'card',
    revision:(await browser('catalog')).revision,...change})
  await settings({through:'2025-02-01T16:00:00Z'})
  const localPayment={timezone:'Europe/Podgorica',lines:pair.map(l=>({...l,occurredAt:'2025-02-01T17:00:00'}))}
  assert.equal((await send(editor,create,localPayment,409)).error.code,'account_reconciled')
  const locked=(await read(editor,links.self)).links.updates
  const applyTime={method:'POST',href:links.self+'/time-changes'}
  const previewTime={method:'POST',href:applyTime.href+'/preview'}
  await get(previewTime.href,405,{headers:headers(editor)},'POST')
  const setZone={mode:'keepInstant',targetZone:'Europe/Podgorica'}
  const transferClock={rules:[{id:move.id,expectedVersion:move.version,...setZone}]}
  await send(undo,previewTime,transferClock,403)
  await send(bot,applyTime,transferClock,403)
  const frozen=await send(revise,previewTime,transferClock,200,'')
  assert.equal(frozen.counts.locked,1)
  assert.equal(frozen.items[0].lines.length,3)
  assert.equal((await send(revise,applyTime,{...transferClock,previewToken:frozen.previewToken},409)).error.code,'account_reconciled')
  const collapse={expectedVersion:move.version,lines:[{id:move.lines[0].id,type:'expense'},{id:move.lines[1].id,remove:true}]}
  for(const [action,body] of [[create,payment],[move.actions.update,patch('Комиссия')],[move.actions.update,collapse],[reverse.actions.void,voidMove]]){
    assert.equal((await send(editor,action,body,409)).error.code,'account_reconciled')
  }
  assert.deepEqual((await read(editor,locked)).items,[])
  await settings({through:null,reason:'Открыть период',allowed:['usd']})
  assert.equal((await send(editor,create,payment,409)).error.code,'asset_not_allowed')
  await settings({allowed:[]})
  const race=await Promise.all(['Банк','Комиссия'].map(note=>send(revise,move.actions.update,patch(note),[200,409])))
  assert.equal(race.filter(r=>r.error?.code==='version_conflict').length,1)
  const changed=await read(editor,sent.links.transaction)
  assert.equal(changed.version,race.find(r=>!r.error).version)
  assert.deepEqual(changed.lines.map(l=>l.amount),['-10.00','10.00','-0.40'])
  const noFee=await send(revise,move.actions.update,{expectedVersion:changed.version,lines:[{id:changed.lines[2].id,remove:true}]})
  assert.equal((await read(editor,sent.links.transaction)).lines.length,2)
  await send(undo,reverse.actions.void,{...voidMove,expectedVersion:noFee.version})
  // An update-only key can turn another author's expense into a pair and back without recreating it.
  const initial=await send(bot,create,payload,201)
  const readConversion=()=>read(revise,links.transactions+'/'+initial.transactionId+'?timeDetails=true')
  const expense=await readConversion()
  const convert={expectedVersion:expense.version,lines:[
    {add:true,type:'transfer',accountId:'card'},{id:expense.lines[0].id,type:'transfer'}]}
  await send(revise,expense.actions.update,{...convert,lines:convert.lines.slice(1)},422)
  await send(revise,expense.actions.update,{...convert,lines:[{...convert.lines[0],assetId:'usd'},convert.lines[1]]},422)
  await send(revise,expense.actions.update,{...convert,lines:[{...convert.lines[0],accountId:'cash'},convert.lines[1]]},422)
  const key=randomUUID()
  const converted=await send(revise,expense.actions.update,convert,200,key)
  assert.equal(converted.action,'edit')
  assert.equal((await send(revise,expense.actions.update,convert,200,key)).replayed,true)
  assert.equal((await send(revise,expense.actions.update,convert,409)).error.code,'version_conflict')
  const paired=await readConversion()
  assert.equal(paired.links.web,expense.links.web)
  assert.deepEqual(paired.lines.map(l=>[l.accountId,l.amount,l.categoryId]),[['cash','-12.50',null],['card','12.50',null]])
  for(const side of paired.lines)for(const field of ['authorId','note','occurredAt','wall','recordedZone','recordedOffset']){
    assert.equal(side[field],expense.lines[0][field])
  }
  const exchange={expectedVersion:paired.version,lines:[{id:paired.lines[0].id,type:'exchange'},
    {id:paired.lines[1].id,type:'exchange',accountId:'cash',assetId:'usd',amount:'14.00',note:'Вторая сторона'}]}
  await send(revise,paired.actions.update,exchange)
  const bought=await readConversion()
  assert.equal(bought.type,'exchange')
  await send(revise,bought.actions.update,{expectedVersion:bought.version,lines:[
    {id:bought.lines[0].id,remove:true},{id:bought.lines[1].id,type:'income'}]})
  const incoming=await readConversion()
  assert.deepEqual(incoming.lines.map(l=>[l.type,l.amount,l.sourceId,l.note,l.authorId]),
    [['income','14.00',defaultSource,'Суп\nВторая сторона',bot.owner]])
  await send(undo,(await read(undo,incoming.links.self)).actions.void,{expectedVersion:incoming.version,reason:'Проверка смены вида'})
  const fresh=await send(editor,create,{lines:[{...line,occurredAt:'2021-10-25T05:10:15Z'}]},201)
  const selection={from:'2021-10-25',to:'2021-10-25',account:'cash',category:'food',type:'expense'}
  const time={timezone:'Europe/Sofia',rules:[{filter:selection,...setZone}]}
  for(const bad of [{...time,once:true},{...time,reason:'Проверка'},{rules:[]},{rules:[{...setZone,filter:{}}]},
    {rules:[{...setZone,filter:{...selection,type:''}}]},
    {rules:[{id:fresh.transactionId,...setZone}]},{rules:[{filter:selection,...setZone,shiftSeconds:120}]},
    {rules:[{...setZone,filter:{...selection,timeBasis:'instant'}}]},{rules:[{filter:selection,...setZone,amount:'1'}]}]){
    await send(revise,previewTime,bad,422)
  }
  const pp=await send(revise,previewTime,time,200,'')
  assert.equal(pp.total,1)
  assert.equal(pp.items[0].lines[0].after.wall,'2021-10-25T07:10:15')
  const plan={...time,previewToken:pp.previewToken}
  await send(revise,applyTime,time,422)
  await send(revise,applyTime,plan,400,'')
  assert.equal((await send(editor,applyTime,plan,409)).error.code,'preview_changed')
  const timeId=randomUUID()
  const applied=await send(revise,applyTime,plan,200,timeId)
  assert.equal(applied.action,'timeChange')
  assert.equal(applied.operations,1)
  assert.equal((await send(revise,applyTime,plan,200,timeId)).replayed,true)
  assert.equal((await read(revise,applied.links.self)).operations,1)
  assert.equal((await read(revise,fresh.links.transaction+'?timeDetails=true')).lines[0].recordedZone,'Europe/Podgorica')
  const restore={undoVersion:applied.version}
  const revert=await send(revise,previewTime,restore,200,'')
  await send(revise,applyTime,{...restore,previewToken:revert.previewToken})
  const restored=await read(editor,fresh.links.transaction)
  assert.equal(restored.lines[0].occurredAt,'2021-10-25T05:10:15Z')
  await send(editor,restored.actions.void,{expectedVersion:restored.version,reason:'Проверка времени завершена'})
  for(const key of [revise,undo])await browser('revokeApiKey',{id:key.id})

  // A fee added in UTC must share both the instant and the original local time of the transfer.
  const prior=await browser('save',{request:randomUUID(),zone:'Europe/Berlin',lines:pair.map(p=>({
    kind:'transfer',when:'2025-02-01 17:00:00',account:p.accountId,minor:p.minor,asset:p.assetId}))})
  const berlin=await read(editor,links.transactions+'/'+prior.op)
  const fee=await send(editor,berlin.actions.update,{expectedVersion:berlin.version,
    lines:[{...unclassified,add:true,amount:'-0.40',occurredAt:berlin.lines[0].occurredAt}]})
  const charged=await browser('operation',{op:prior.op})
  assert.equal(charged.lines[2].ref,'fee')
  assert.deepEqual(charged.lines.map(l=>l.wall),Array(3).fill('2025-02-01 17:00:00'))
  await send(editor,berlin.actions.void,{...voidMove,expectedVersion:fee.version})

  const foreign={type:'exchange',accountId:'stash',occurredAt:leg.occurredAt}
  const exchanged=await send(editor,create,{lines:[{...foreign,assetId:'eur',amount:'-1'},
    {...foreign,assetId:'btc',amount:'0.00000001'}]},201)
  const small=await read(editor,exchanged.links.transaction)
  assert.deepEqual(small.lines.map(l=>l.minor),['-100','1'])
  await catalogs({read,send,record,browser,owner,editor,bot,member,links,token,tx:small,create,payload})
  await send(editor,small.actions.void,{expectedVersion:small.version,reason:'Проверка обмена'})
  const local=(occurredAt,timezone)=>({timezone,lines:[{...line,occurredAt}]})
  const fixedTime=local('2026-12-24T01:00:00+01:00'),fixedRequest=randomUUID()
  const fixed=await send(bot,create,fixedTime,201,fixedRequest)
  assert.ok((await send(bot,create,fixedTime,201,fixedRequest)).replayed)
  const readFixed=()=>read(editor,links.transactions+'/'+fixed.transactionId+'?timeDetails=true')
  const original=await readFixed()
  const checkFixed=(tx,wall,offset,instant)=>{
    const l=tx.lines[0]
    assert.deepEqual([l.wall,l.recordedOffset,l.occurredAt,l.recordedZone,l.calculatedOffset],[wall,offset,instant,null,false])
  }
  checkFixed(original,'2026-12-24T01:00:00','+01:00','2026-12-24T00:00:00Z')
  const byZone=recordedZone=>read(editor,links.transactions+'?'+new URLSearchParams({
    from:'2026-12-24',to:'2026-12-24',recordedZone,recordedOffset:'+01:00'}))
  assert.deepEqual((await byZone('unnamed')).items.map(t=>t.id),[fixed.transactionId])
  assert.equal((await byZone('archive')).items.length,0)
  const reviseFixed=async(tx,occurredAt)=>{
    await send(editor,tx.actions.update,{expectedVersion:tx.version,lines:[{id:tx.lines[0].id,occurredAt}]})
    return readFixed()
  }
  const zero=await reviseFixed(original,'2026-12-24T00:00:00+00:00')
  checkFixed(zero,'2026-12-24T00:00:00','+00:00','2026-12-24T00:00:00Z')
  const west=await reviseFixed(zero,'2026-12-23T23:41:17-03:30')
  checkFixed(west,'2026-12-23T23:41:17','-03:30','2026-12-24T03:11:17Z')
  await send(editor,west.actions.void,{expectedVersion:west.version,reason:'Проверка смещения'})
  const city='Europe/Podgorica',fold='2026-10-25T02:30:00'
  for(const zone of [null,'device','+01:00','archive',42])await send(bot,create,local(fold,zone),422)
  await send(bot,create,local('2026-03-29T02:30:00'),422)
  await send(bot,create,local('2026-03-29T02:30:00+01:00',city),422)
  await send(bot,create,local('2026-07-12T12:00:00+01:00',city),422)
  await send(bot,create,local('2026-07-12T12:00:00Z',city),422)
  const ambiguous=await send(bot,create,local(fold),409)
  assert.match(ambiguous.error.message,/Europe\/Podgorica.*\+02:00.*\+01:00/)
  const clockRequest=randomUUID(),winter=local('2026-12-24T16:41:17')
  const saved=await send(bot,create,winter,201,clockRequest)
  const inspect=()=>read(editor,links.transactions+'/'+saved.transactionId+'?timeDetails=true')
  const winterTx=await inspect()
  const clockOf=t=>[t.lines[0].wall,t.lines[0].recordedZone,t.lines[0].occurredAt]
  assert.deepEqual(clockOf(winterTx),['2026-12-24T16:41:17',city,'2026-12-24T15:41:17Z'])
  await owner('profile',{target:service.id,name:'Импорт чеков',timezone:'Europe/Sofia',
    previous:{name:'Импорт чеков',icon:null,active:true,timezone:city}})
  assert.ok((await send(bot,create,winter,201,clockRequest)).replayed)
  assert.equal((await send(bot,create,{...winter,timezone:city},409,clockRequest)).error.code,'idempotency_conflict')
  const changeClock=async(t,fields,timezone)=>{
    await send(editor,t.actions.update,{expectedVersion:t.version,timezone,lines:[{id:t.lines[0].id,...fields}]})
    return inspect()
  }
  const annotated=await changeClock(winterTx,{note:'Ужин'})
  assert.deepEqual(clockOf(annotated),clockOf(winterTx))
  const firstHour=await changeClock(annotated,{occurredAt:fold+'+02:00'},city)
  assert.deepEqual(clockOf(firstHour),[fold,city,'2026-10-25T00:30:00Z'])
  const secondHour=await changeClock(firstHour,{occurredAt:fold+'+01:00'},city)
  assert.deepEqual(clockOf(secondHour),[fold,city,'2026-10-25T01:30:00Z'])
  await send(editor,secondHour.actions.void,{expectedVersion:secondHour.version,reason:'Проверка пояса'})
  await purchaseReceipts({send,read,browser,access,bot,editor,token,create,payload})
  await owner('revokeApiKey',{id:bot.id})
  await send(bot,create,payload,401)
  await browser('revokeApiKey',{id:editor.id})
  await send(editor,create,payload,401)
  console.log('OK v1 scoped writes, actor, duplicate requests, receipts, guarded split edits, void and revocation')
}

async function purchaseReceipts({send,read,browser,access,bot,editor,token,create,payload}){
  const upload=access.actions.createReceipt
  assert.deepEqual(upload,{method:'POST',href:access.links.self+'/receipts'})
  const png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
  const image='data:image/png;base64,'+png
  const source='Покупка для разбора 12,50'
  const input={source,accountId:'cash',assetId:'eur'}
  await send({token},upload,input,403)
  for(const data of [{},{source:null},{source:' '},{source:'a'.repeat(32001)},{pages:[]},{pages:[image,null]},
    {pages:['data:image/jpeg;base64,'+png]},{pages:['data:image/png;base64,!!!']},{pages:['https://drengi.example.com/x.png']},
    {pages:Array(21).fill(image)},{...input,op:'other'},{...input,accountId:'missing'},{...input,assetId:'missing'}]){
    await send(bot,upload,data,422)
  }
  const key=randomUUID()
  const [a,b]=await Promise.all([send(bot,upload,input,201,key),send(bot,upload,input,201,key)])
  assert.deepEqual([a.replayed,b.replayed].sort(),[false,true])
  assert.equal(a.action,'receipt')
  assert.equal(a.receiptId,b.receiptId)
  assert.ok(!a.links.receipt&&!a.transactionId&&!JSON.stringify(a).includes(source))
  assert.equal(new URL(a.links.web).hash.split('?')[0],'#receipts')
  assert.equal(new URLSearchParams(new URL(a.links.web).hash.split('?')[1]).get('receipt'),a.receiptId)
  assert.equal((await read(bot,a.links.self)).receiptId,a.receiptId)
  await read(editor,a.links.self,404)
  const status=upload.href+'/'+a.receiptId
  await read(bot,status,403)
  const current=await read(editor,status)
  assert.equal(current.receiptId,a.receiptId)
  assert.equal(current.completed,false)
  assert.equal(current.links.web,a.links.web)
  assert.ok(!JSON.stringify(current).includes(source))
  assert.equal((await send(bot,upload,{...input,source:'Другая покупка'},409,key)).error.code,'idempotency_conflict')
  await send(bot,create,payload,409,key)
  await send(editor,upload,input,409,key)
  const form=new FormData()
  form.append('pages[]',new Blob([Buffer.from(png,'base64')]),'one.png')
  form.append('pages[]',new Blob([Buffer.from('%PDF-1.4\n%%EOF')]),'two.pdf')
  const pages=await send(editor,upload,form,201)
  const doc=(await browser('receipt',{id:pages.receiptId})).receipt
  assert.deepEqual(doc.files.map(f=>f.mime),['image/png','application/pdf'])
  assert.equal((await read(editor,pages.links.receipt)).receiptId,pages.receiptId)
  const pdf='data:application/pdf;base64,'+Buffer.from('%PDF-1.4\n%%EOF').toString('base64')
  assert.equal((await send(editor,upload,{pages:[image,pdf]},201,pages.requestId)).replayed,true)
  await send(editor,upload,{pages:[pdf,image]},409,pages.requestId)
  await send(bot,upload,form,409)
  const tooMany=new FormData()
  for(let i=0;i<21;i++)tooMany.append('pages[]',new Blob([Buffer.from(png,'base64')]),'page.png')
  await send(bot,upload,tooMany,422)
  const receipt={source,pages:['data:image/png;base64,'+Buffer.concat([Buffer.from(png,'base64'),Buffer.alloc(280000)]).toString('base64')]}
  const body={...payload,receipt}
  for(const bad of [{...body,receipt:{...receipt,accountId:'cash'}},{...body,receipt:null},
    {...body,lines:[...payload.lines,...payload.lines]},{...body,lines:[{...payload.lines[0],type:'income',categoryId:undefined,amount:'1'}]}]){
    await send(bot,create,bad,422)
  }
  const made=await send(bot,create,body,201)
  assert.ok(made.receiptId&&made.links.receiptWeb&&!made.links.transaction&&!made.links.receipt)
  const url=access.links.self+'/transactions/'+made.transactionId
  const t=await read(editor,url)
  assert.equal(t.receiptId,made.receiptId)
  assert.equal(t.links.receiptWeb,made.links.receiptWeb)
  assert.equal((await read(editor,t.links.receipt)).transactionId,t.id)
  assert.equal((await send(bot,create,body,201,made.requestId)).receiptId,t.receiptId)
  await send(bot,create,payload,409,made.requestId)
  await send(bot,create,{...payload,receipt:{source}},409,made.requestId)
  const failed=randomUUID()
  await send(bot,create,body,409,failed)
  await read(bot,access.links.self+'/requests/'+failed,404)
  const second=await send(editor,create,payload,201)
  const update=(await read(editor,second.links.transaction)).actions.update
  const attach={expectedVersion:second.version,receipt:{source}}
  await send(bot,update,attach,403)
  await send(editor,update,{...attach,expectedVersion:'0'},409)
  const linked=await send(editor,update,attach)
  assert.equal(linked.transactionId,second.transactionId)
  assert.equal((await send(editor,update,attach,200,linked.requestId)).replayed,true)
  await send(editor,update,{...attach,expectedVersion:linked.version},409)
  const after=await read(editor,linked.links.transaction)
  assert.equal(after.version,linked.version)
  assert.equal(after.receiptId,linked.receiptId)
  assert.equal(after.lines[0].amount,'-12.50')
  for(const tx of [t,after])await send(editor,tx.actions.void,{expectedVersion:tx.version,reason:'Проверка чеков'})
  console.log('OK v1 receipt submission, file order, status, scope, replay and atomic attachment')
}

async function catalogs({read,send,record,browser,owner,editor,bot,member,links,token,tx,create,payload}){
  const add=await owner('createApiKey',{owner:bot.owner,name:'Загрузка справочников',scope:'catalog',catalogWrites:['create']})
  const edit=await browser('createApiKey',{owner:member.member,name:'Правка справочников',scope:'catalog',catalogWrites:['update']})
  const budget=await read(add,links.self), actions=budget.actions
  assert.deepEqual(budget.permissions,['budget:read','catalog:read','catalog:create'])
  assert.deepEqual((await read(edit,links.root)).permissions,['budget:read','catalog:read','catalog:update'])
  assert.ok(!(await read(edit,links.self)).actions)
  assert.deepEqual(Object.keys(actions).sort(),['createAccount','createAsset','createCategory','createIcon','createSource','createTag'])
  for(const k of ['balances','transactions','changes','authors','rates']){
    assert.ok(!budget.links[k])
    await read(edit,links[k],403)
  }
  const card=await read(edit,links.accounts+'/card')
  assert.deepEqual(card.actions.update,{href:card.links.self,method:'PATCH'})
  assert.equal(card.version,budget.catalogVersion)
  for(const key of [add,edit]){
    await send(key,create,payload,403)
    await send(key,tx.actions.update,{expectedVersion:tx.version},403)
    await send(key,tx.actions.void,{expectedVersion:tx.version,reason:'Отмена'},403)
  }
  for(const key of [bot,editor,{token},edit])await send(key,actions.createTag,{name:'Тег'},403)
  for(const key of [bot,editor,{token},add]){
    assert.ok(!(await read(key,card.links.self)).actions)
    await send(key,card.actions.update,{expectedVersion:card.version,hidden:true},403)
  }
  await send(add,{...actions.createTag,href:links.root+'/budgets/personal/tags'},{name:'Тег'},401)
  const modify=(item,fields,status=200,request)=>send(edit,item.actions.update,{expectedVersion:item.version,...fields},status,request)
  for(const fields of [{},{reason:'Причина'},{through:null},{reconciledThrough:null},{name:null},{name:'  '},{hidden:0},
    {description:null},{description:false},{description:'a\0b'},{description:'я'.repeat(10001)},
    {expectedVersion:1,name:'Счёт'},{kind:'folder'},{debt:true},{name:'я'.repeat(65)},{feeCategory:null},{preferredAssetId:'missing'},
    {allowed:{}},{allowed:[null]},{allowed:['eur','eur']},{allowed:['usd'],preferredAssetId:'eur'},{authorId:'me'},{parentId:'food'}]){
    await modify(card,fields,422)
  }
  await send(edit,card.actions.update,{name:'Карта'},422)
  for(const [group,id] of [['categories','cash'],['accounts','food'],['tags',member.member],['sources','cash'],['assets','cash']]){
    const href=links[group]+'/'+id
    await read(edit,href,404)
    await send(edit,{method:'PATCH',href},{name:'Другое',expectedVersion:card.version},404)
  }
  for(const fields of [{kind:'author'},{name:' '},{kind:'folder',allowed:[]},{kind:'account',debt:true,excluded:true},
    {allowed:['missing']},{through:null},{hidden:'false'},{parentId:'card'},{expectedVersion:card.version}]){
    await send(add,actions.createAccount,{name:'Тест',...fields},422)
  }
  await modify(card,{name:'Наличные'})
  const sameName=await read(edit,card.links.self)
  assert.deepEqual([sameName.id,sameName.name],['card','Наличные'])
  assert.equal((await read(edit,links.accounts+'/cash')).name,'Наличные')
  await modify(sameName,{name:card.name})
  const feed=(await read(editor,links.self)).links.updates
  const make=async(resource,action,fields)=>{
    assert.deepEqual(action,{method:'POST',href:links[resource]})
    const receipt=await send(add,action,fields,201)
    assert.equal(receipt.resource,resource)
    assert.equal(receipt.action,'create')
    assert.equal(receipt.links.resource,links[resource]+'/'+receipt.resourceId)
    const item=await read(edit,receipt.links.resource)
    assert.equal(receipt.version,item.version)
    const list=await read(edit,action.href)
    assert.equal(list.catalogVersion,item.version)
    assert.deepEqual(list.items.find(r=>r.id===item.id).actions,item.actions)
    return item
  }
  const description='На отпуск\nБилеты и жильё [лето]'
  const folder=await make('accounts',actions.createAccount,{kind:'folder',name:'Запас',description})
  assert.equal(folder.description,description)
  assert.equal(folder.kind,'folder')
  assert.ok(!(await read(editor,folder.links.self)).links.statement)
  await modify(folder,{excluded:true},422)
  await modify(folder,{name:'Сбережения',description:'Резерв'})
  assert.equal((await read(edit,folder.links.self)).description,'Резерв')
  await send(add,actions.createAccount,{parentId:folder.id,name:'Счёт',excluded:true},422)
  const acct=await make('accounts',actions.createAccount,{name:'Банк',parentId:folder.id,allowed:['fiat'],preferredAssetId:'eur',description})
  assert.equal((await read(add,links.accounts)).items.find(i=>i.id===acct.id).description,description)
  await modify(acct,{name:'Депозит',reason:'Уточнение'})
  const renamed=await read(edit,acct.links.self)
  assert.equal(renamed.description,description)
  assert.deepEqual([renamed.name,renamed.parentId,renamed.preferredAssetId,renamed.allowed],['Депозит',folder.id,'eur',['fiat']])
  const history=(await browser('history',{op:'account-'+acct.id})).changes[0]
  assert.deepEqual([history.reason,history.actor,history.prior.name,history.result.name],['Уточнение','Вася · API','Банк','Депозит'])
  await modify(renamed,{parentId:null,preferredAssetId:null,allowed:[],excluded:true})
  const outside=await read(edit,acct.links.self)
  assert.deepEqual([outside.parentId,outside.preferredAssetId,outside.allowed,outside.excluded],[null,null,[],true])
  const events=(await read(editor,feed)).items
  assert.deepEqual(events.map(e=>e.resourceId),[folder.id,folder.id,acct.id,acct.id,acct.id])
  assert.ok(events.every(e=>e.resource==='accounts'&&e.links.resource===links.accounts+'/'+e.resourceId))

  await modify(outside,{description:''})
  assert.equal((await read(edit,acct.links.self)).description,'')
  const icon=await browser('icon',{request:randomUUID(),pixels:Buffer.alloc(64*64*4,71).toString('base64')})
  const listed=(await read(add,budget.links.icons)).items.find(i=>i.id===icon.op)
  assert.deepEqual(Object.keys(listed).sort(),['createdAt','id','links','url','version'])
  assert.equal(listed.version,String(icon.version))
  assert.match(listed.createdAt,/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/)
  assert.equal(listed.links.self,budget.links.icons+'/'+icon.op)
  assert.deepEqual(await read(add,listed.links.self),listed)
  assert.deepEqual(await read(add,listed.links.self+'?format=url'),listed)
  const image=new URL(listed.url)
  assert.equal(image.origin,new URL(links.root).origin)
  assert.match(image.pathname,/^\/icons\/[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\.png$/)
  assert.equal(image.href,image.origin+image.pathname)
  const png=await fetch(image,{redirect:'error'})
  assert.equal(png.status,200)
  record('GET',image)
  assert.equal(png.headers.get('cross-origin-resource-policy'),'cross-origin')
  assert.equal(png.headers.get('access-control-allow-origin'),'*')
  assert.match(png.headers.get('cache-control'),/no-store/)
  assert.equal(png.headers.get('content-type'),'image/png')
  const encoded=(await browser('catalog')).icons[icon.op]
  assert.equal(Buffer.from(await png.arrayBuffer()).toString('base64'),encoded)
  assert.equal((await fetch(image.origin+'/icons/'+randomUUID()+'.png',{redirect:'error'})).status,404)
  const inline=await read(add,listed.links.self+'?format=data')
  assert.deepEqual(inline,{...listed,url:'data:image/png;base64,'+encoded,links:{self:listed.links.self+'?format=data'}})
  const ids='?ids='+[icon.op,...Array(98).fill('unknown'),icon.op].join(',')
  assert.deepEqual((await read(add,links.icons+ids+'&format=url')).items,[listed])
  assert.deepEqual((await read(add,links.icons+ids+'&format=data')).items,[inline])
  assert.deepEqual((await read(add,links.icons+'?ids=unknown')).items,[])
  const longIds=new URLSearchParams({ids:Array(100).fill('z'.repeat(160)).join(',')})
  assert.deepEqual((await read(add,links.icons+'?'+longIds)).items,[])
  for(const query of [ids+',extra','?ids=','?ids=a,,b','?ids=bad.id','?ids='+'a'.repeat(161),'?format=png']){
    await read(add,links.icons+query,422)
  }
  await read(add,listed.links.self+'?ids=unknown',422)
  await read(add,listed.links.self+'?format=png',422)
  const identity=await browser('createApiKey',{owner:member.member,name:'Без справочников',scope:'identity'})
  assert.ok(!(await read(identity,links.self)).links.icons)
  await read(identity,links.icons,403)
  await read(identity,listed.links.self,403)
  await read(identity,links.icons+ids+'&format=data',403)
  await read(identity,links.accounts+'?icon=url',403)
  await browser('revokeApiKey',{id:identity.id})
  await read(add,links.root+'/budgets/personal/icons/'+icon.op,401)
  const drop=await browser('createApiKey',{owner:member.member,name:'Удаление иконок',scope:'catalog',catalogWrites:['delete']})
  const del=(await read(drop,listed.links.self)).actions.delete
  await send(add,del,undefined,403)
  await send(edit,del,undefined,403)
  await send(drop,actions.createIcon,{url:inline.url},403)
  await send(add,actions.createIcon,{url:inline.url},409)
  await send(add,actions.createAccount,{name:'Ошибочная иконка',iconId:'missing'},422)
  for(const item of [folder,outside]){
    await modify(await read(edit,item.links.self),{iconId:icon.op})
    const current=await read(edit,item.links.self)
    assert.equal(current.iconId,icon.op)
    assert.ok(!current.links.icon&&!('icon' in current))
    for(const iconId of ['missing',false,'',{},'a/b'])await modify(current,{iconId},422)
    await modify(current,{icon:null},422)
  }
  const blocked=await read(drop,listed.links.self)
  assert.ok(blocked.deleteBlocked&&!blocked.actions?.delete)
  assert.deepEqual([blocked.accountIds,blocked.folderIds],[[outside.id],[folder.id]])
  const {error}=await send(drop,del,undefined,409)
  assert.deepEqual([error.code,error.accountIds,error.folderIds],['catalog_in_use',[outside.id],[folder.id]])
  assert.deepEqual((await send(drop,{method:'DELETE',href:listed.links.self},undefined,409)).error,error)
  for(const [format,expected] of [['url',listed],['data',inline]]){
    const query='?icon='+format
    const {items}=await read(add,links.accounts+query)
    for(const item of [folder,outside]){
      for(const entry of [items.find(i=>i.id===item.id),await read(add,item.links.self+query)]){
        assert.deepEqual(entry.icon,{...expected,version:entry.version})
        assert.ok(!('iconId' in entry)&&!entry.links.icon)
      }
    }
    assert.equal(items.find(i=>i.id==='cash').icon.id,(await read(add,links.accounts+'/cash')).iconId)
  }
  for(const item of [folder,outside]){
    await modify(await read(edit,item.links.self),{iconId:null})
    assert.equal((await read(add,item.links.self)).iconId,null)
    assert.equal((await read(add,item.links.self+'?icon=url')).icon,null)
  }
  await send(drop,del,undefined,412)
  await send(drop,(await read(drop,listed.links.self)).actions.delete,undefined)
  assert.equal((await fetch(image)).status,404)
  await iconWrites({add,edit,drop,editor,actions,links,read,send,inline,make,modify,browser,member})
  await browser('revokeApiKey',{id:drop.id})
  await send(add,actions.createTag,{name:'С описанием',description},422)
  const income=await make('sources',actions.createSource,{name:'Выплаты'})
  await modify(income,{description},422)
  const cat=await make('categories',actions.createCategory,{name:'Походы',parentId:'fee'})
  await modify(cat,{parentId:income.id},422)
  await modify(cat,{name:'Пикники',parentId:'food'})
  const food=await read(edit,links.categories+'/food')
  await modify(food,{parentId:cat.id},422)
  assert.equal((await read(edit,cat.links.self)).parentId,'food')
  const src=await make('sources',actions.createSource,{name:'Бонус',parentId:income.id})
  const editId=randomUUID()
  await modify(src,{hidden:true},200,editId)
  assert.equal((await read(edit,src.links.self)).hidden,true)
  const instruments=(await read(add,budget.links.instruments)).items
  const chf=instruments.find(i=>i.id==='iso:CHF')
  assert.equal(chf.scale,2)
  const unit=await make('assets',actions.createAsset,{instrument:chf.id})
  assert.deepEqual([unit.name,unit.code,unit.scale,unit.crypto,unit.instrument],['CHF','CHF',2,false,chf.id])
  await send(add,actions.createAsset,{instrument:chf.id,name:'Франк'},422)
  for(const fields of [{code:'XYZ'},{crypto:true},{price:'1.01'},{instrument:'iso:USD'},{auto_rate:false}]){
    await modify(unit,fields,422)
  }
  await modify(unit,{name:'Франк'})
  await modify(await read(edit,links.assets+'/usd'),{hidden:true},422)
  await modify(await read(edit,links.assets+'/eur'),{scale:3},422)
  for(const fields of [{code:'A',scale:19},{instrument:'missing'},{code:'T',scale:2,main:true},{code:'A',scale:'2'},{code:' X',scale:1}]){
    await send(add,actions.createAsset,{name:'Локальная',...fields},422)
  }
  const custom=await make('assets',actions.createAsset,{code:'PTS',name:'Баллы',scale:0})
  await modify(custom,{code:'TOK',crypto:true,scale:18,main:true})
  assert.equal((await read(add,links.self)).mainAsset.id,custom.id)
  await modify(await read(edit,links.assets+'/usd'),{main:true})
  assert.ok((await modify(src,{hidden:true},200,editId)).replayed)

  const key=randomUUID(),tag={name:'Отпуск',hidden:false}
  const created=await send(add,actions.createTag,tag,201,key)
  const item=await read(edit,created.links.resource)
  await read(edit,created.links.self,404)
  await send(add,actions.createCategory,tag,409,key)
  await send(add,actions.createTag,{name:'отпуск'},422)
  const entry=await send(editor,create,{lines:[{...payload.lines[0],tagIds:[item.id]}]},201)
  assert.equal((await read(edit,item.links.self)).version,item.version)
  const race=await Promise.all(['Лето','Зима'].map(name=>modify(item,{name},[200,409])))
  assert.equal(race.filter(r=>r.error?.code==='version_conflict').length,1)
  const winner=race.find(r=>!r.error)
  assert.equal(winner.action,'edit')
  assert.equal(winner.resource,'tags')
  const current=await read(edit,item.links.self)
  assert.equal(winner.version,current.version)
  assert.equal((await read(editor,entry.links.transaction)).lines[0].tagIds[0],current.id)
  await browser('settings',{request:randomUUID(),revision:(await browser('catalog')).revision,object:item.id,name:'Каникулы'})
  assert.equal((await modify(current,{hidden:true},409)).error.code,'version_conflict')
  assert.equal((await read(edit,item.links.self)).name,'Каникулы')
  assert.ok((await send(add,actions.createTag,{hidden:false,name:tag.name},201,key)).replayed)
  assert.equal((await read(add,created.links.self)).version,created.version)
  await removals({read,send,browser,editor,member,links,token,create,payload,add,edit,actions})
  await owner('revokeApiKey',{id:add.id})
  await browser('revokeApiKey',{id:edit.id})
  await send(add,actions.createTag,tag,401)
  await modify(current,{hidden:true},401)
  console.log('OK v1 independent catalog permissions, six catalogs, instruments, shared revisions, history and retries')
}

module.exports.iconFiles=function(){
  const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAD0lEQVQImWNUMnZhYGAAAALpAJvGRxXRAAAAAElFTkSuQmCC','base64')
  // A valid 5 MiB file tests both HTTP body limits and removal of PNG metadata.
  const text=Buffer.alloc(5*1024*1024-png.length,65)
  text.writeUInt32BE(text.length-12)
  text.write('tEXtNote\0',4)
  text.writeUInt32BE(require('node:zlib').crc32(text.subarray(4,-4)),text.length-4)
  return {png,large:Buffer.concat([png.subarray(0,-12),text,png.subarray(-12)])}
}

async function iconWrites({add,edit,drop,editor,actions,links,read,send,inline,make,modify,browser,member}){
  const create=actions.createIcon, source={url:inline.url}
  assert.deepEqual(create,{method:'POST',href:links.icons})
  const file=(bytes,fields={})=>{
    const body=new FormData()
    body.set('file',new Blob([bytes]),'icon.png')
    for(const [key,value] of Object.entries(fields))body.set(key,value)
    return body
  }
  const {png,large}=module.exports.iconFiles()
  await send(add,create,'file=test',415,randomUUID(),{'Content-Type':'application/x-www-form-urlencoded'})
  for(const invalid of [{},{url:'https://drengi.example.com/image.png'},{url:'data:image/png;base64,!!'},
    {url:'data:image/jpeg;base64,'+png.toString('base64')},{...source,resetUrl:true},{...source,other:1},
    file(''),file('<svg/>'),file(png.subarray(0,30)),file(png,source),file(png,{expectedVersion:1}),
    file(Buffer.concat([large,Buffer.of(0)]))]){
    await send(add,create,invalid,422)
  }
  const feed=(await read(editor,links.self)).links.updates
  const key=randomUUID()
  const created=await send(add,create,source,201,key)
  assert.deepEqual([created.resource,created.action],['icons','create'])
  assert.equal((await send(add,create,file(Buffer.from(source.url.split(',')[1],'base64')),201,key)).replayed,true)
  const href=created.links.resource
  const original=await read(edit,href+'?format=data')
  assert.equal(original.url,source.url)
  assert.deepEqual(original.actions.update,{method:'PATCH',href})
  await send(add,original.actions.update,{expectedVersion:original.version,resetUrl:true},403)
  for(const fields of [{},{resetUrl:'true'},{resetUrl:false},{url:null},{rotate:original.id},{url:source.url,remove:original.id}]){
    await modify(original,fields,422)
  }
  const account=await make('accounts',actions.createAccount,{name:'С иконкой',iconId:original.id})
  assert.equal(account.iconId,original.id)
  await modify(original,{resetUrl:true},409)
  const before=await read(edit,href)
  const patch=await send(edit,before.actions.update,file(large,{expectedVersion:before.version}))
  assert.deepEqual([patch.action,patch.resourceId],['edit',before.id])
  const changed=await read(edit,href)
  assert.equal(changed.url,before.url)
  assert.equal(changed.createdAt,before.createdAt)
  const attached=await read(add,account.links.self+'?icon=data')
  assert.equal(attached.icon.id,before.id)
  assert.notEqual(attached.icon.url,inline.url)
  const pixels=Buffer.from(await (await fetch(before.url)).arrayBuffer())
  assert.equal(attached.icon.url,'data:image/png;base64,'+pixels.toString('base64'))
  assert.deepEqual([pixels.readUInt32BE(16),pixels.readUInt32BE(20)],[64,64])
  const rotate=randomUUID()
  await modify(changed,{resetUrl:true},200,rotate)
  const rotated=await read(edit,href)
  assert.notEqual(rotated.url,before.url)
  assert.equal((await fetch(before.url)).status,404)
  assert.deepEqual(Buffer.from(await (await fetch(rotated.url)).arrayBuffer()),pixels)
  assert.ok((await modify(changed,{resetUrl:true},200,rotate)).replayed)
  assert.equal((await read(edit,href)).url,rotated.url)
  await modify(rotated,{...source,resetUrl:true})
  assert.equal((await fetch(rotated.url)).status,404)
  assert.equal((await read(edit,href+'?format=data')).url,source.url)
  const uploaded=await send(add,create,file(large),201)
  assert.ok((await send(add,create,{url:'data:image/png;base64,'+large.toString('base64')},201,uploaded.requestId)).replayed)
  const other=await read(drop,uploaded.links.resource)
  assert.equal((await read(add,other.links.self+'?format=data')).url,attached.icon.url)
  await modify(await read(edit,href),{url:attached.icon.url,resetUrl:true},409)
  await send(drop,{...other.actions.delete,ifMatch:null},undefined,428)
  const avatar=(icon,previous)=>browser('profile',{target:member.member,name:'Вася',icon,previous:{name:'Вася',icon:previous,active:true}})
  await avatar(other.id,null)
  const used=(await send(drop,other.actions.delete,undefined,409)).error
  assert.deepEqual(used,{code:'catalog_in_use',message:used.message,accountIds:[],folderIds:[]})
  const current=await read(edit,other.links.self)
  assert.equal((await modify(current,{...source,resetUrl:true},409)).error.code,'catalog_in_use')
  assert.equal((await read(edit,other.links.self)).url,other.url)
  await avatar(null,other.id)
  const deleted=await send(drop,other.actions.delete,undefined)
  assert.deepEqual([deleted.action,deleted.resource,deleted.resourceId],['delete','icons',other.id])
  assert.ok(!deleted.links.resource)
  assert.ok((await send(drop,other.actions.delete,undefined,200,deleted.requestId)).replayed)
  assert.equal((await read(drop,deleted.links.self)).action,'delete')
  await read(edit,other.links.self,404)
  assert.equal((await fetch(other.url)).status,404)
  const events=(await read(editor,feed)).items.filter(e=>e.resource==='icons')
  assert.deepEqual(events.map(e=>e.action),['add','settings','settings','settings','add','remove'])
  assert.equal(events[0].links.resource,href)
  assert.equal(events.at(-1).resourceId,other.id)
  assert.ok(!events.at(-1).links?.resource)
  console.log('OK icon uploads, references, replacement, link rotation, guarded deletion and replay')
}

async function removals({read,send,browser,editor,member,links,token,create,payload,add,edit,actions}){
  const grant=(name,...catalogWrites)=>browser('createApiKey',{owner:member.member,name,scope:'catalog',catalogWrites})
  const drop=await grant('Очистка','delete'), modify=await grant('Настройка','create','update')
  const partial=await grant('Исправления','update','delete'), join=await grant('Дубли','create','delete')
  const second=await grant('Повтор','delete','create')
  assert.deepEqual((await read(drop,links.root)).permissions,['budget:read','catalog:read','catalog:delete'])
  assert.deepEqual((await read(join,links.root)).permissions,['budget:read','catalog:read','catalog:create','catalog:delete'])
  for(const group of ['categories','sources']){
    const first=(await read(join,links[group])).items[0]
    const item=await read(join,first.links.self)
    assert.ok(item.isDefault && item.deleteBlocked && !item.actions?.delete && !item.links.mergePreview)
  }
  const make=async(action,name,fields={})=>{
    const created=await send(add,action,{name,...fields},201)
    return read(join,created.links.resource)
  }
  const spare=await make(actions.createTag,'Лишний тег'), del=spare.actions.delete
  assert.deepEqual(Object.keys(spare.actions),['delete'])
  assert.equal(del.method,'DELETE')
  assert.equal(del.href,spare.links.self)
  const preview=(item,target)=>item.links.mergePreview+'?targetId='+target.id
  const merge={method:'POST',href:spare.links.mergePreview}
  for(const key of [add,edit,modify,partial,drop,editor,{token}]){
    const view=await read(key,del.href)
    assert.ok(!view.links.mergePreview)
    await read(key,preview(spare,spare),403)
    await send(key,merge,{},403)
    if(key!==partial&&key!==drop){
      assert.ok(!view.actions?.delete)
      await send(key,del,undefined,403)
    }
  }
  await send(drop,actions.createTag,{name:'Нельзя'},403)
  await send(join,{method:'PATCH',href:del.href},{expectedVersion:spare.version,name:'Нельзя'},403)
  await send(join,create,payload,403)
  await read(join,links.transactions,403)
  await read(join,merge.href,422)
  await read(join,preview(spare,spare),422)
  await read(join,merge.href+'?targetId=food',404)
  await read(join,merge.href+'?targetId[]=food',422)
  await send(join,{...del,ifMatch:null},undefined,428)
  await send(join,del,undefined,400,'')
  await send(join,del,{},422)
  await send(join,{...del,ifMatch:'*'},undefined,412)
  await send(drop,del,undefined,412)
  await send(join,{...del,href:links.sources+'/'+spare.id},undefined,404)
  await send(join,{...del,href:links.root+'/budgets/personal/tags/'+spare.id},undefined,401)
  await send(modify,{method:'PATCH',href:del.href},{expectedVersion:spare.version,name:'Новое имя'})
  assert.equal((await send(join,del,undefined,412)).error.code,'version_conflict')
  const remove=async(item,group)=>{
    const feed=(await read(editor,links.self)).links.updates
    const action=(await read(drop,item.links.self)).actions.delete
    const key=randomUUID()
    const result=await send(drop,action,undefined,200,key)
    assert.equal(result.action,'delete')
    assert.equal(result.resource,group)
    assert.equal(result.resourceId,item.id)
    assert.ok(!result.links.resource&&!result.links.target)
    await read(drop,item.links.self,404)
    assert.ok((await send(drop,action,undefined,200,key)).replayed)
    assert.equal((await send(drop,{...action,ifMatch:'*'},undefined,409,key)).error.code,'idempotency_conflict')
    assert.equal((await read(drop,result.links.self)).version,result.version)
    await read(join,result.links.self,404)
    await send(drop,action,undefined,404)
    const events=(await read(editor,feed)).items
    assert.deepEqual(events.map(e=>[e.action,e.resource,e.resourceId,e.revision]),[['remove',group,item.id,result.version]])
    assert.ok(!events[0].links?.resource)
  }
  await remove(spare,'tags')
  for(const [group,action,fields] of [['accounts',actions.createAccount,{}],['accounts',actions.createAccount,{kind:'folder'}],
    ['categories',actions.createCategory,{}],['sources',actions.createSource,{}],['assets',actions.createAsset,{code:'DEL',scale:1}]]){
    await remove(await make(action,'Свободный элемент',fields),group)
  }
  const referenced=await make(actions.createTag,'В истории')
  const saved=await send(editor,create,{lines:[{...payload.lines[0],tagIds:[referenced.id]}]},201)
  const expense=await read(editor,saved.links.transaction)
  assert.equal((await send(join,referenced.actions.delete,undefined,409)).error.code,'catalog_in_use')
  await send(editor,expense.actions.void,{expectedVersion:expense.version,reason:'Тест'})
  await send(join,referenced.actions.delete,undefined,409)
  for(const url of [referenced.links.self,links.accounts+'/cash',links.assets+'/usd']){
    const blocked=await read(drop,url)
    assert.ok(blocked.deleteBlocked&&!blocked.actions?.delete)
    assert.ok(!(await read(edit,url)).deleteBlocked)
  }
  await merges({read,send,browser,editor,links,create,payload,join,second,make,preview})
  for(const key of [drop,modify,partial,join,second])await browser('revokeApiKey',{id:key.id})
  await send(drop,del,undefined,401)
  await read(join,preview(spare,spare),401)
  console.log('OK v1 independent deletion, dependencies, preconditions, merge permission pairs and receipts')
}

async function merges({read,send,browser,editor,links,create,payload,join,second,make,preview}){
  const a=(await read(join,links.self)).actions
  const source=await make(a.createAccount,'Карта 1'), folder={kind:'folder'}
  const group=await make(a.createAccount,'Группа 1',folder), group2=await make(a.createAccount,'Группа 2',folder)
  const asset=await make(a.createAsset,'Баллы 1',{code:'A1',scale:2})
  const asset2=await make(a.createAsset,'Баллы 2',{code:'A2',scale:4})
  const small=await make(a.createAsset,'Целые баллы',{code:'A3',scale:0})
  const account=await make(a.createAccount,'Карта 2',{parentId:group.id,allowed:[asset.id,asset2.id],preferredAssetId:asset.id})
  const cat=await make(a.createCategory,'Статья 1'), cat2=await make(a.createCategory,'Статья 2')
  const child=await make(a.createCategory,'Дочерняя',{parentId:cat.id,hidden:true})
  const income=await make(a.createSource,'Доход 1'), income2=await make(a.createSource,'Доход 2')
  const tag=await make(a.createTag,'Метка 1'), tag2=await make(a.createTag,'Метка 2')
  const data={...payload.lines[0],accountId:source.id,assetId:asset.id,categoryId:cat.id,tagIds:[tag.id,tag2.id]}
  const usage=async()=>(await browser('quotes',{day:'2025-02-01',asset:asset.id})).used
  assert.equal(await usage(),false)
  const tx=(await send(editor,create,{lines:[data]},201)).links.transaction
  assert.equal(await usage(),true)
  const line=async()=>(await read(editor,tx)).lines[0]
  // The initial transfer goes from card to cash. Merging its accounts would collapse both sides.
  assert.match((await read(join,links.accounts+'/card/merge?targetId=cash',422)).error.message,/разных счёта/)
  await read(join,preview(group,account),422)
  await read(join,preview(cat,child),422)
  await read(join,preview(asset,small),422)
  await read(join,links.assets+'/usd/merge?targetId=eur',422)
  assert.ok(!(await read(join,links.assets+'/usd')).links.mergePreview)
  await read(join,links.assets+'/eur/merge?targetId=btc',422)
  const settings=async through=>browser('settings',{request:randomUUID(),account:source.id,through,reason:'Сверка',
    revision:(await browser('catalog')).revision})
  await settings('2025-02-01T16:00:00Z')
  assert.equal((await read(join,preview(tag,tag2),409)).error.code,'account_reconciled')
  await settings(null)
  const check=async(from,to)=>{
    const plan=await read(join,preview(from,to))
    assert.equal(plan.source.id,from.id)
    assert.equal(plan.target.id,to.id)
    assert.equal(plan.links.target,to.links.self)
    assert.equal(plan.actions.merge.href,from.links.mergePreview)
    assert.deepEqual(Object.keys(plan).sort(),['actions','impact','links','previewToken','source','target'])
    assert.ok(!JSON.stringify(plan).includes(data.note))
    return plan
  }
  const body=plan=>({targetId:plan.target.id,previewToken:plan.previewToken,reason:'Дубль после импорта'})
  const old=await check(tag,tag2), action=old.actions.merge
  assert.equal(old.impact.transactions,1)
  assert.equal(old.impact.lines,1)
  assert.deepEqual((await line()).tagIds,data.tagIds)
  for(const invalid of [{targetId:tag2.id},{...body(old),filter:{}},{...body(old),once:true},{...body(old),expectedVersion:tag.version}]){
    await send(join,action,invalid,422)
  }
  await send(second,action,body(old),409)
  await send(join,{...action,href:tag2.links.mergePreview},{...body(old),targetId:tag.id},409)
  await send(join,action,{...body(old),previewToken:'0'.repeat(64)},409)
  const credited=await send(editor,create,{lines:[{type:'income',amount:'2',assetId:'eur',accountId:'cash',
    occurredAt:data.occurredAt,sourceId:income.id}]},201)
  assert.equal((await send(join,action,body(old),409)).error.code,'preview_changed')
  assert.deepEqual((await line()).tagIds,data.tagIds)
  const apply=async(from,to,group,counts)=>{
    const feed=(await read(editor,links.self)).links.updates
    const plan=await check(from,to), commit=plan.actions.merge, request=randomUUID()
    for(const [k,v] of Object.entries(counts))assert.equal(plan.impact[k],v)
    const results=await Promise.all([1,2].map(()=>send(join,commit,body(plan),200,request)))
    assert.deepEqual(results.map(r=>r.replayed).sort(),[false,true])
    const result=results[0]
    assert.deepEqual([result.action,result.resource,result.resourceId,result.targetId],['merge',group,from.id,to.id])
    assert.equal(result.links.target,to.links.self)
    assert.ok(!result.links.resource)
    await read(join,from.links.self,404)
    await read(join,result.links.target)
    assert.equal((await read(join,result.links.self)).targetId,to.id)
    await read(second,result.links.self,404)
    const changes=await read(editor,feed), event=changes.items.at(-1)
    assert.deepEqual([event.action,event.resource,event.resourceId,event.targetId],['merge',group,from.id,to.id])
    assert.equal(event.links.target,to.links.self)
    assert.equal(changes.items.length,1+counts.transactions)
    assert.equal(event.revision,result.version)
    await send(join,commit,{...body(plan),reason:'Другое'},409,request)
  }
  await apply(tag,tag2,'tags',{transactions:1})
  assert.deepEqual((await line()).tagIds,[tag2.id])
  await apply(group,group2,'accounts',{transactions:0,children:1})
  assert.equal((await read(join,account.links.self)).parentId,group2.id)
  await apply(cat,cat2,'categories',{transactions:1,children:1})
  assert.equal((await line()).categoryId,cat2.id)
  assert.equal((await read(join,child.links.self)).parentId,cat2.id)
  await apply(income,income2,'sources',{transactions:1})
  assert.equal((await read(editor,credited.links.transaction)).lines[0].sourceId,income2.id)
  await apply(source,account,'accounts',{transactions:1})
  assert.equal((await line()).accountId,account.id)
  await apply(asset,asset2,'assets',{transactions:1,accounts:1})
  const moved=await line(), changed=await read(join,account.links.self)
  assert.deepEqual([moved.assetId,moved.minor,moved.amount,moved.note],[asset2.id,'-125000','-12.5000',data.note])
  assert.deepEqual([changed.allowed,changed.preferredAssetId],[[asset2.id],asset2.id])
  const history=await browser('operation',{op:(await read(editor,tx)).id})
  assert.equal(history.changes[0].actor,'Вася · API')
  console.log('OK v1 merge preview, replay, reconciliation, references, transfer of children, tags and exact asset precision')
}
