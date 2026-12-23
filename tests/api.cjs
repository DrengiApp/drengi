const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')

// Walk the same links an external client gets. The browser issues and revokes keys.
module.exports=async function testApi(base,member,token,browser,owner){
  const root=base+'api/v1', headers={Authorization:'Bearer '+token}
  const visited=new Set()
  function record(method,url){
    const path=new URL(url).pathname.replace(/\/$/,'').replace('/budgets/'+member.book,'/budgets/{budget}')
      .replace(/\/(accounts|transactions|requests)\/[^/]+/,'/$1/{id}')
    visited.add(method+' '+path)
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
    return JSON.parse(body)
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
  await get(links.accounts,405,{headers,method:'POST'})
  const accounts=(await get(links.accounts)).items
  const cash=await get(accounts.find(a=>a.id==='cash').links.self)
  assert.equal(cash.name,'Наличные')
  for(const url of [links.accounts+'/unknown',links.accounts+'/unknown/statement',links.balances+'?account=unknown']){
    assert.equal((await get(url,404)).error.code,'not_found')
  }
  assert.ok((await get(links.categories)).items.some(i=>i.id==='food'))
  assert.ok((await get(links.sources)).items.some(i=>i.id==='income'))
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
  const period='from=2025-01-01&to=2025-01-31&limit=1'
  const statement=await get(cash.links.statement+'?'+period)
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
    {when,kind:'income',account:'cash',asset:'btc',ref:'income',minor:'9007199254740993'}
  ]})
  const sameTime=await get(links.transactions+range+'&limit=1')
  assert.equal(sameTime.items[0].id,income.op)
  assert.equal(sameTime.items[0].lines[0].amount,'90071992.54740993')
  assert.equal((await get(sameTime.links.next)).items[0].id,charged.op)
  assert.equal((await get(links.summary+range+'&asset=btc')).items[0].income,'90071992.54740993')
  await browser('void',{request:randomUUID(),...income,reason:'Проверка точности'})
  await browser('void',{request:randomUUID(),...charged,reason:'Проверка комиссии'})
  await writes({get,record,browser,owner,base,links,member,token})
  const documented=Object.entries(spec.paths).flatMap(([path,methods])=>Object.keys(methods).map(m=>m.toUpperCase()+' '+path))
  assert.deepEqual([...visited].sort(),documented.sort())
  console.log('OK v1 discovery, contract, balances, summaries, fees, paired rows, snapshot paging and create/edit/void feed')
}

async function writes({get,record,browser,owner,base,links,member,token}){
  const bot=await owner('createApiKey',{serviceName:'Импорт чеков',name:'Загрузка',scope:'catalog',writes:['create']})
  const editor=await browser('createApiKey',{owner:member.member,name:'Сверка',scope:'ledger',writes:['create','update','void']})
  const headers=key=>({Authorization:'Bearer '+key.token})
  const read=(key,url,status=200)=>get(url,status,{headers:headers(key)})
  async function send(key,action,data,status=200,request=randomUUID(),extra={}){
    assert.equal(new URL(action.href).origin,new URL(base).origin)
    const res=await fetch(action.href,{method:action.method,redirect:'manual',
      headers:{...headers(key),'Content-Type':'application/json','Idempotency-Key':request,...extra},
      body:typeof data==='string'?data:JSON.stringify(data)})
    const body=await res.json()
    assert.ok([status].flat().includes(res.status),action.method+' '+new URL(action.href).pathname+' '+res.status+' '+(body.error?.message||''))
    assert.ok(!JSON.stringify(body).includes(key.token))
    if(res.status===201)assert.equal(res.headers.get('location'),body.links.transaction||body.links.self)
    if(res.ok){
      assert.equal(body.requestId,request.toLowerCase())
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
  const line={type:'expense',occurredAt:'2025-02-01T17:00:00+01:00',accountId:'cash',assetId:'eur',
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
      {type:'opening'},{occurredAt:'2025-02-01T17:00:00'},{occurredAt:'2025-02-30T17:00:00Z'}].map(i=>({lines:[{...line,...i}]}))]){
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
  assert.equal(tx.lines[0].occurredAt,'2025-02-01T16:00:00Z')
  assert.equal(tx.lines[0].minor,'-1250')
  assert.equal((await browser('operation',{op:tx.id})).changes[0].actor,'Импорт чеков · API')
  const {update,void:cancel}=tx.actions, id=tx.lines[0].id
  assert.deepEqual(update,{method:'PATCH',href:tx.links.self})
  await get(create.href,405,{headers:headers(editor),method:'PUT'},'GET, HEAD, POST')
  await get(update.href,405,{headers:headers(editor),method:'PUT'},'GET, HEAD, PATCH')
  await get(cancel.href,405,{headers:headers(editor)},'POST')
  const split={expectedVersion:tx.version,lines:[{id,amount:'-10.00'},{add:true,...line,amount:'-2.50',note:'Чай'}]}
  await send(bot,update,split,403)
  await send(bot,cancel,{expectedVersion:tx.version,reason:'Отмена'},403)
  await send(editor,update,{lines:split.lines},422)
  await send(editor,update,{...split,lines:[{id,authorId:'me'}]},422)
  await send(editor,update,{...split,lines:[{id,assetId:'btc'}]},422)
  await send(editor,update,{...split,lines:[{id,note:'1'},{id,note:'2'}]},422)
  await send(editor,update,{...split,lines:[{id,remove:true}]},422)
  const editId=randomUUID()
  const edited=await send(editor,update,split,200,editId)
  assert.equal((await send(editor,update,split,200,editId)).replayed,true)
  assert.equal((await send(editor,update,split,409)).error.code,'version_conflict')
  const next=await read(editor,tx.links.self)
  assert.equal(edited.version,next.version)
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

  const grant=right=>browser('createApiKey',{owner:member.member,name:right,scope:'ledger',writes:[right]})
  const revise=await grant('update'), undo=await grant('void')
  const leg={type:'transfer',occurredAt:line.occurredAt,assetId:'eur'}
  const pair=[{...leg,accountId:'cash',minor:'-1000'},{...leg,accountId:'card',minor:'1000'}]
  const payment={lines:[...pair,{...line,categoryId:'fee',amount:'-0.40'}]}
  await send(revise,create,payment,403)
  await send(editor,create,{lines:pair.slice(0,1)},422)
  const sent=await send(editor,create,payment,201)
  const move=await read(revise,sent.links.transaction)
  const reverse=await read(undo,sent.links.transaction)
  assert.deepEqual(move.lines.map(l=>l.role),['from','to','fee'])
  assert.deepEqual(Object.keys(move.actions),['update'])
  assert.deepEqual(Object.keys(reverse.actions),['void'])
  const patch=note=>({expectedVersion:move.version,lines:[{id:move.lines[2].id,note}]})
  const voidMove={expectedVersion:move.version,reason:'Возврат'}
  await send(revise,reverse.actions.void,voidMove,403)
  await send(undo,move.actions.update,patch('Комиссия'),403)
  const settings=async change=>browser('settings',{request:randomUUID(),account:'card',
    revision:(await browser('catalog')).revision,...change})
  await settings({through:'2025-02-01T16:00:00Z'})
  const locked=(await read(editor,links.self)).links.updates
  for(const [action,body] of [[create,payment],[move.actions.update,patch('Комиссия')],[reverse.actions.void,voidMove]]){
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
  for(const key of [revise,undo])await browser('revokeApiKey',{id:key.id})

  // A fee added in UTC must share both the instant and the original local time of the transfer.
  const prior=await browser('save',{request:randomUUID(),zone:'Europe/Berlin',lines:pair.map(p=>({
    kind:'transfer',when:'2025-02-01 17:00:00',account:p.accountId,minor:p.minor,asset:p.assetId}))})
  const berlin=await read(editor,links.transactions+'/'+prior.op)
  const fee=await send(editor,berlin.actions.update,{expectedVersion:berlin.version,
    lines:[{...payment.lines[2],add:true,occurredAt:berlin.lines[0].occurredAt}]})
  const charged=await browser('operation',{op:prior.op})
  assert.deepEqual(charged.lines.map(l=>l.wall),Array(3).fill('2025-02-01 17:00:00'))
  await send(editor,berlin.actions.void,{...voidMove,expectedVersion:fee.version})

  const foreign={type:'exchange',accountId:'cash',occurredAt:leg.occurredAt}
  const exchanged=await send(editor,create,{lines:[{...foreign,assetId:'eur',amount:'-1'},
    {...foreign,assetId:'btc',amount:'0.00000001'}]},201)
  const small=await read(editor,exchanged.links.transaction)
  assert.deepEqual(small.lines.map(l=>l.minor),['-100','1'])
  await send(editor,small.actions.void,{expectedVersion:small.version,reason:'Проверка обмена'})
  await owner('revokeApiKey',{id:bot.id})
  await send(bot,create,payload,401)
  await browser('revokeApiKey',{id:editor.id})
  await send(editor,create,payload,401)
  console.log('OK v1 scoped writes, actor, duplicate requests, receipts, guarded split edits, void and revocation')
}
