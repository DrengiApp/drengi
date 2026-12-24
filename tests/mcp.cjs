const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')

function client(url,token,modern=false){
  const headers={Authorization:'Bearer '+token,'Content-Type':'application/json',Accept:'application/json, text/event-stream'}
  const version=modern?'2026-07-28':'2025-11-25'
  async function rpc(method,params={},status=200){
    const h={...headers}, id=randomUUID()
    if(method!=='initialize')h['MCP-Protocol-Version']=version
    if(modern){
      h['Mcp-Method']=method
      if(params.name)h['Mcp-Name']=params.name
      params={...params,_meta:{'io.modelcontextprotocol/protocolVersion':version,'io.modelcontextprotocol/clientCapabilities':{}}}
    }
    const res=await fetch(url,{headers:h,method:'POST',redirect:'manual',body:JSON.stringify({jsonrpc:'2.0',id,method,params})})
    assert.equal(res.status,status,method+' HTTP '+res.status)
    assert.match(res.headers.get('cache-control'),/no-store/)
    assert.equal(res.headers.get('mcp-session-id'),null)
    if(status===401)return
    const text=await res.text()
    assert.ok(!text.includes(token))
    const data=JSON.parse(text)
    assert.equal(data.id,id)
    return data
  }
  async function call(name,args={},error){
    const {result}=await rpc('tools/call',{name,arguments:args})
    assert.ok(result,name)
    assert.equal(!!result.isError,!!error,JSON.stringify(result.content).slice(0,350))
    assert.deepEqual(result.structuredContent,JSON.parse(result.content[0].text))
    if(error)assert.equal(result.structuredContent.error.code,error)
    return result.structuredContent
  }
  const list=async()=> (await rpc('tools/list')).result.tools.map(t=>t.name)
  return {rpc,call,list,headers}
}

module.exports=async function testMcp(base,member,token,browser){
  const url=base+'mcp/'+member.book
  const {rpc,call,headers}=client(url,token)
  const {result}=await rpc('initialize',{protocolVersion:'2025-11-25',capabilities:{},clientInfo:{name:'test',version:'1'}})
  assert.equal(result.serverInfo.name,'drengi')
  assert.equal(result.protocolVersion,'2025-11-25')
  assert.equal((await fetch(url,{headers})).status,405)
  assert.equal((await fetch(url,{method:'POST',headers:{...headers,Origin:'https://invalid.example'}})).status,403)
  await client(base+'mcp/personal',token).rpc('tools/list',{},401)
  const tools=(await rpc('tools/list')).result.tools
  assert.deepEqual(tools.map(t=>t.name),['get_budget','find_catalog','balances','summary','breakdown','search_transactions','get_transaction','statement'])
  assert.ok(tools.every(t=>t.annotations.readOnlyHint && !t.annotations.openWorldHint && t.outputSchema.required.includes('budget')))
  assert.equal((await rpc('tools/call',{name:'create_expense'})).error.code,-32602)
  assert.equal((await rpc('tools/call',{name:'get_budget',arguments:{book:'other'}})).error.code,-32602)
  const modern=client(url,token,true)
  const discovery=(await modern.rpc('server/discover')).result
  assert.ok(discovery.supportedVersions.includes('2026-07-28'))
  assert.equal((await modern.rpc('tools/list')).result.cacheScope,'private')
  const profile=await modern.call('get_budget')
  assert.equal(profile.member.id,member.member)
  assert.equal(profile.budget.id,member.book)
  assert.equal(profile.mainAsset.code,'USD')
  const catalog=await call('find_catalog',{catalog:'accounts',query:'нАЛИЧ'})
  assert.equal(catalog.items.find(i=>i.id==='cash').name,'Наличные')
  assert.ok((await call('find_catalog',{catalog:'instruments',query:'CHF'})).items.some(i=>i.id==='iso:CHF'))
  const range={from:'2025-01-01',to:'2025-01-31'}
  const balances=await call('balances',{account:'cash',date:'2025-01-14',target:'btc'})
  assert.equal(balances.items[0].amount,'37.50')
  assert.equal(balances.items[0].assetCode,'EUR')
  assert.equal(balances.valuation.amount,null)
  assert.equal((await call('summary',range)).items[0].expense,'12.50')
  const report={...range,kind:'expense',target:'eur',ref:'food',groupBy:'both'}
  const breakdown=await call('breakdown',report)
  assert.equal(breakdown.total,'12.50')
  assert.equal(breakdown.items[0].period,'2025-01')
  assert.equal(breakdown.items[0].amount,'12.50')
  const missing=await call('breakdown',{...report,target:'btc'})
  assert.deepEqual([missing.total,missing.items[0].amount,missing.missingAssetIds],[null,null,['btc']])
  const filter={...range,account:'cash',limit:1,timezone:'Europe/Berlin'}
  const first=await call('search_transactions',filter)
  assert.deepEqual(first.items[0].lines.map(l=>l.role),['from','to'])
  assert.match(first.items[0].lines[0].localTime,/\+01:00$/)
  const second=await call('search_transactions',{...filter,cursor:first.nextCursor})
  assert.equal(second.nextCursor,null)
  const item=await call('get_transaction',{id:second.items[0].id})
  assert.equal(item.lines[0].account,'Наличные')
  assert.equal(item.lines[0].amount,'-12.50')
  assert.equal(item.lines[0].categoryId,'food')
  const statement=await call('statement',filter)
  assert.equal(statement.totals[0].closing,'37.50')
  assert.equal(statement.items[0].running,'37.50')
  assert.equal((await call('statement',{...filter,cursor:statement.nextCursor})).items[0].running,'-12.50')
  const issue=opts=>browser('createApiKey',{owner:member.member,name:randomUUID(),...opts})
  const revoke=key=>browser('revokeApiKey',{id:key.id})
  for(const [scope,count] of [['identity',1],['catalog',2],['balances',3]]){
    const key=await issue({scope}), limited=client(url,key.token)
    assert.equal((await limited.list()).length,count)
    assert.equal((await limited.rpc('tools/call',{name:'breakdown',arguments:report})).error.code,-32602)
    await revoke(key)
    await limited.rpc('tools/list',{},401)
  }
  console.log('OK MCP: protocol negotiation, budget isolation, permissions, catalogs, balances, reports and cursor paging')
}
