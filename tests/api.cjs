const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')

// Walk the same links an external client gets. Only the browser fixture writes.
module.exports=async function testApi(base,member,token,browser){
  const root=base+'api/v1', headers={Authorization:'Bearer '+token}
  const paths=new Set()
  async function get(url,status=200,options={headers}){
    assert.equal(new URL(url).origin,new URL(base).origin)
    const response=await fetch(url,{...options,redirect:'manual'})
    assert.equal(response.status,status,new URL(url).pathname+' returned '+response.status)
    if(status===405)assert.equal(response.headers.get('allow'),'GET, HEAD')
    assert.match(response.headers.get('content-type'),/^application\/json/)
    assert.match(response.headers.get('cache-control'),/no-store/)
    const body=await response.text()
    assert.ok(!body.includes(token)&&!body.includes(member.access)&&!body.includes(member.generation))
    if(url===root&&status===200)assert.ok(body.includes('Вася')&&body.includes(root))
    if(status===200&&url.startsWith(root)){
      paths.add(new URL(url).pathname.replace(/\/$/,'').replace('/budgets/'+member.book,'/budgets/{budget}')
        .replace(/\/(accounts|transactions)\/[^/]+/,'/$1/{id}'))
    }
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
  await get(links.transactions,405,{headers,method:'POST'})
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
  assert.deepEqual([...paths].sort(),Object.keys(spec.paths).sort())
  console.log('OK v1 discovery, contract, balances, summaries, fees, paired rows, snapshot paging and create/edit/void feed')
}
