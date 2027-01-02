const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')
const initParams={protocolVersion:'2025-11-25',capabilities:{},clientInfo:{name:'test',version:'1'}}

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
  const {result}=await rpc('initialize',initParams)
  assert.equal(result.serverInfo.name,'drengi')
  assert.doesNotMatch(result.instructions,/device timezone/)
  assert.equal(result.protocolVersion,'2025-11-25')
  assert.equal((await fetch(url,{headers})).status,405)
  assert.equal((await fetch(url,{method:'POST',headers:{...headers,Origin:'https://invalid.example'}})).status,403)
  await client(base+'mcp/personal',token).rpc('tools/list',{},401)
  const tools=(await rpc('tools/list')).result.tools
  assert.deepEqual(tools.map(t=>t.name),['get_budget','find_catalog','list_icons','get_icon','balances','summary','breakdown','search_transactions','get_transaction','get_receipt_status','statement','settlement','peer_statement'])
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
  assert.match(breakdown.links.web,/#report\?.*ref=food.*section=expense/)
  assert.match((await call('summary',{period:'yesterday'})).links.web,/#report\?.*period=yesterday/)
  assert.match((await call('statement',{account:'cash',period:'30d'})).links.web,/#statement\?.*account=cash.*period=30d/)
  await call('breakdown',{...report,period:'month'},'invalid_parameter')
  assert.equal(breakdown.items[0].period,'2025-01')
  assert.equal(breakdown.items[0].amount,'12.50')
  const missing=await call('breakdown',{...report,target:'btc'})
  assert.deepEqual([missing.total,missing.items[0].amount,missing.missingAssetIds],[null,null,['btc']])
  const filter={...range,account:'cash',limit:1,timezone:'Europe/Berlin'}
  const first=await call('search_transactions',filter)
  assert.deepEqual(Object.keys(first.links),['web'])
  assert.match(first.links.web,/#journal\?.*account=cash/)
  assert.deepEqual(first.items[0].lines.map(l=>l.role),['from','to'])
  assert.match(first.items[0].lines[0].localTime,/\+01:00$/)
  const second=await call('search_transactions',{...filter,cursor:first.nextCursor})
  assert.equal(second.nextCursor,null)
  const item=await call('get_transaction',{id:second.items[0].id})
  assert.equal(item.lines[0].account,'Наличные')
  assert.equal(item.lines[0].amount,'-12.50')
  assert.equal(item.lines[0].categoryId,'food')
  assert.ok(!('wall' in item.lines[0]))
  const timed=await call('get_transaction',{id:item.id,timeDetails:true})
  const row=timed.lines[0]
  const precise=await call('search_transactions',{timeBasis:'wall',fromAt:row.wall,beforeAt:row.wall.slice(0,10)+'T23:59:59',
    recordedZone:row.recordedZone||'unnamed',recordedOffset:row.recordedOffset,timezone:'Asia/Tbilisi',timeDetails:true})
  const found=precise.items.find(tx=>tx.id===item.id).lines[0]
  assert.equal(found.occurredAt,row.occurredAt)
  assert.equal(found.wall,row.wall)
  assert.match(found.localTime,/\+04:00$/)
  assert.ok(precise.timeCounts.recordedOffset.some(c=>c.value===row.recordedOffset))
  const statement=await call('statement',filter)
  assert.equal(statement.totals[0].closing,'37.50')
  assert.equal(statement.items[0].running,'37.50')
  assert.equal((await call('statement',{...filter,cursor:statement.nextCursor})).items[0].running,'-12.50')
  const issue=opts=>browser('createApiKey',{owner:member.member,name:randomUUID(),...opts})
  const revoke=key=>browser('revokeApiKey',{id:key.id})
  for(const [scope,count] of [['identity',1],['catalog',4],['balances',5]]){
    const key=await issue({scope}), limited=client(url,key.token)
    assert.equal((await limited.list()).length,count)
    assert.equal((await limited.rpc('tools/call',{name:'breakdown',arguments:report})).error.code,-32602)
    await revoke(key)
    await limited.rpc('tools/list',{},401)
  }
  console.log('OK MCP: protocol negotiation, budget isolation, permissions, catalogs, balances, reports and cursor paging')
}

module.exports.client=client
module.exports.writes=async function testMcpWrites(base,member,browser){
  const url=base+'mcp/'+member.book
  async function connect(options){
    const key=await browser('createApiKey',{owner:member.member,name:randomUUID(),...options})
    return {...client(url,key.token),discover:()=>client(url,key.token,true).rpc('server/discover'),
      revoke:()=>browser('revokeApiKey',{id:key.id})}
  }
  const writer=await connect({scope:'ledger',writes:['create','update','void'],catalogWrites:['create']})
  const {call,rpc}=writer
  const {instructions}=(await rpc('initialize',initParams)).result
  assert.equal((await writer.discover()).result.instructions,instructions)
  const priority=/explicit times.*location at the transaction time.*device timezone.*other reliable context.*only an offset.*get_budget default/
  assert.match(instructions,priority)
  const tools=(await rpc('tools/list')).result.tools
  for(const name of ['create_expense','create_income','create_transfer','create_exchange','edit_transaction']){
    assert.match(tools.find(t=>t.name===name).inputSchema.properties.timezone.description,priority)
  }
  assert.equal(tools.length,25)
  assert.deepEqual(tools.filter(t=>t.annotations.destructiveHint).map(t=>t.name),['edit_transaction','apply_time_change','void_transaction'])
  assert.ok(tools.find(t=>t.name==='preview_time_change').annotations.readOnlyHint)
  assert.ok(tools.every(t=>t.annotations.readOnlyHint || t.annotations.idempotentHint && t.inputSchema.required.includes('requestId')))
  const restricted=await connect({scope:'catalog',writes:['create']})
  assert.deepEqual(await restricted.list(),['get_budget','find_catalog','list_icons','get_icon','create_receipt','create_expense','create_income','create_transfer','create_exchange','request_status'])
  assert.equal((await restricted.rpc('tools/call',{name:'create_catalog_item'})).error.code,-32602)
  const add=async(catalog,name,more={})=>{
    const args={catalog,name,requestId:randomUUID(),...more}
    const made=await call('create_catalog_item',args)
    assert.equal(made.item.id,made.resourceId)
    assert.equal(made.item.name,name)
    assert.equal((await call('create_catalog_item',args)).replayed,true)
    assert.equal((await call('request_status',{requestId:args.requestId})).resourceId,made.resourceId)
    return made.resourceId
  }
  const parentId=await add('categories','Дом')
  const categoryId=await add('categories','Ремонт',{parentId})
  const tag=await add('tags','Новый тег')
  const sourceId=await add('sources','Грант')
  const asset=await add('assets','Баллы',{code:'POINT',scale:3})
  const folder=await add('accounts','Проекты',{kind:'folder'})
  const description='Материалы\n[Запасы] <b>текст</b>'
  const accountId=await add('accounts','Мастерская',{parentId:folder,preferredAssetId:'eur',description})
  const tool='edit_account_description'
  assert.equal((await rpc('tools/call',{name:tool})).error.code,-32602)
  const updater=await connect({scope:'catalog',catalogWrites:['update']})
  assert.deepEqual(await updater.list(),['get_budget','find_catalog','list_icons','get_icon','rename_account',tool,'set_account_icon','edit_icon','request_status'])
  const account=async()=> (await updater.call('find_catalog',{catalog:'accounts',query:'Проекты / Мастерская'})).items[0]
  assert.equal((await account()).iconId,null)
  const {op:icon}=await browser('icon',{pixels:Buffer.alloc(64*64*4,190).toString('base64'),request:randomUUID()})
  const {revision,icons:gallery}=await browser('catalog',{})
  await browser('settings',{account:accountId,icon,revision,request:randomUUID()})
  const {op:otherIcon}=await browser('icon',{pixels:Buffer.alloc(64*64*4,191).toString('base64'),request:randomUUID()})
  const icons=await updater.call('list_icons',{limit:8})
  assert.equal(icons.nextOffset,8)
  const nextIcons=await updater.call('list_icons',{limit:8,offset:icons.nextOffset})
  assert.equal(nextIcons.nextOffset,null)
  assert.deepEqual([...icons.items,...nextIcons.items].map(i=>i.id).sort(),[...Object.keys(gallery),otherIcon].sort())
  const filtered=await updater.call('list_icons',{ids:['missing',icon,icon]})
  assert.equal(filtered.items.length,1)
  const [listed]=filtered.items
  assert.deepEqual(Object.keys(listed).sort(),['createdAt','id','url','version'])
  assert.equal(listed.id,icon)
  assert.ok(Number.isFinite(Date.parse(listed.createdAt)))
  assert.equal(new URL(listed.url).origin,new URL(base).origin)
  assert.match(new URL(listed.url).pathname,/^\/icons\/[a-f0-9-]+\.png$/)
  for(const ids of [[],[icon+','+otherIcon],Array(101).fill(icon)]){
    assert.equal((await updater.rpc('tools/call',{name:'list_icons',arguments:{ids}})).error.code,-32602)
  }
  const {result:picture}=await updater.rpc('tools/call',{name:'get_icon',arguments:{id:icon}})
  assert.equal(picture.structuredContent.id,icon)
  assert.equal(picture.structuredContent.url,listed.url)
  assert.equal(picture.structuredContent.version,listed.version)
  assert.deepEqual(picture.structuredContent,JSON.parse(picture.content[0].text))
  assert.equal(picture.structuredContent.png,undefined)
  assert.equal(picture.content[1].type,'image')
  assert.equal(picture.content[1].mimeType,'image/png')
  assert.equal(Buffer.from(picture.content[1].data,'base64').subarray(0,8).toString('hex'),'89504e470d0a1a0a')
  await updater.call('get_icon',{id:'missing'},'not_found')
  const before=await account()
  assert.equal(before.iconId,icon)
  assert.equal(before.icon,undefined)
  assert.equal(before.description,description)
  const change={requestId:randomUUID(),id:accountId,expectedVersion:before.version,description:''}
  assert.equal((await updater.rpc('tools/call',{name:tool,arguments:{...change,name:'Другое'}})).error.code,-32602)
  const saved=await updater.call(tool,change)
  assert.deepEqual([saved.action,saved.resource,saved.resourceId,saved.replayed],['edit','accounts',accountId,false])
  assert.equal((await updater.call(tool,change)).replayed,true)
  assert.equal((await updater.call('request_status',{requestId:change.requestId})).version,saved.version)
  await updater.call(tool,{...change,description},'idempotency_conflict')
  await updater.call(tool,{...change,requestId:randomUUID(),description},'version_conflict')
  const after=await account()
  assert.equal(after.description,'')
  assert.equal(after.version,saved.version)
  assert.equal(after.parentId,folder)
  await updater.call(tool,{requestId:randomUUID(),id:categoryId,description,expectedVersion:after.version},'not_found')
  await updater.call(tool,{requestId:randomUUID(),id:folder,description,expectedVersion:after.version})
  assert.equal((await account()).path,'Проекты / Мастерская')
  const remover=await connect({scope:'catalog',catalogWrites:['delete']})
  await iconWrites({writer,updater,remover,add,account,picture,browser})
  const debt=await add('accounts','Заём',{debt:true,description})
  const twin=await add('accounts','Долг',{debt:true})
  const debts=async query=>(await updater.call('find_catalog',{catalog:'accounts',query})).items
  const rename={requestId:randomUUID(),id:debt,expectedVersion:(await debts('Заём'))[0].version,name:'Долг'}
  assert.equal((await rpc('tools/call',{name:'rename_account',arguments:rename})).error.code,-32602)
  assert.equal((await updater.rpc('tools/call',{name:'rename_account',arguments:{...rename,hidden:true}})).error.code,-32602)
  assert.equal((await updater.call('rename_account',rename)).resourceId,debt)
  assert.equal((await updater.call('rename_account',rename)).replayed,true)
  assert.equal((await updater.call('request_status',{requestId:rename.requestId})).resourceId,debt)
  await updater.call('rename_account',{...rename,requestId:randomUUID(),name:'Старое имя'},'version_conflict')
  const pair=(await debts('Долг')).filter(item=>item.id===debt||item.id===twin)
  assert.equal(pair.length,2)
  assert.ok(pair.every(item=>item.name==='Долг'&&item.debt))
  assert.equal(pair.find(item=>item.id===debt).description,description)
  await remover.revoke()
  await updater.revoke()
  const found=await call('find_catalog',{catalog:'categories',query:'Дом / Ремонт'})
  assert.deepEqual(found.items.map(i=>i.id),[categoryId])
  const [category]=(await call('find_catalog',{catalog:'categories',limit:1})).items
  const [source]=(await call('find_catalog',{catalog:'sources',limit:1})).items
  assert.ok(category.isDefault && source.isDefault && !found.items[0].isDefault)
  await call('create_catalog_item',{requestId:randomUUID(),catalog:'tags',name:'Новый тег'},'invalid_parameter')
  const common={accountId,assetId:'eur',occurredAt:'2026-10-25T02:30:00+02:00',timezone:'Europe/Podgorica'}
  const requestId=randomUUID()
  const check={...common,requestId,items:[{amount:'2.40',categoryId,tagIds:[tag]},{amount:'1'}]}
  const {timezone,...withoutZone}=check
  await call('create_expense',{...check,timezone:'UTC'},'invalid_parameter')
  const both=await Promise.all([call('create_expense',check),call('create_expense',check)])
  assert.deepEqual(both.map(t=>t.replayed).sort(),[false,true])
  const tx=both.find(t=>!t.replayed).transaction
  assert.deepEqual(tx.lines.map(l=>l.amount),['-2.40','-1.00'])
  assert.deepEqual(tx.lines[0].tags,['Новый тег'])
  assert.equal(tx.lines[0].category,'Дом / Ремонт')
  assert.equal(tx.lines[1].categoryId,category.id)
  assert.equal(tx.lines[0].occurredAt,'2026-10-25T00:30:00Z')
  assert.equal((await call('get_transaction',{id:tx.id,timeDetails:true})).lines[0].recordedZone,timezone)
  assert.equal((await call('request_status',{requestId})).transactionId,tx.id)
  await restricted.call('request_status',{requestId},'not_found')
  await call('create_expense',{...check,items:[check.items[0]]},'idempotency_conflict')
  const bad={...check,requestId:randomUUID(),items:[...check.items,{amount:'1.234',categoryId}]}
  await call('create_expense',bad,'invalid_parameter')
  await call('create_expense',{...common,requestId:randomUUID(),items:[{amount:'1',categoryId:'missing'}]},'invalid_parameter')
  await call('request_status',{requestId:bad.requestId},'not_found')
  const edit={id:tx.id,expectedVersion:tx.version,lines:[{id:tx.lines[0].id,note:'Материалы'}]}
  const revised=await call('edit_transaction',{requestId:randomUUID(),...edit})
  assert.equal(revised.transactionId,tx.id)
  assert.equal(revised.transaction.lines[0].note,'Материалы')
  assert.deepEqual(revised.transaction.lines.map(l=>l.categoryId),[categoryId,category.id])
  assert.equal(revised.transaction.lines[1].amount,'-1.00')
  await call('edit_transaction',{requestId:randomUUID(),...edit},'version_conflict')
  const cancel={requestId:randomUUID(),id:tx.id,expectedVersion:revised.version,reason:'Проверка отмены'}
  assert.equal((await call('void_transaction',cancel)).action,'void')
  assert.equal((await call('void_transaction',cancel)).replayed,true)
  assert.equal((await call('create_expense',check)).transaction,undefined)
  await call('get_transaction',{id:tx.id},'not_found')
  const changes=(await browser('history',{op:tx.id})).changes
  assert.deepEqual(changes.map(c=>c.action),['void','edit','create'])
  assert.ok(changes.every(c=>c.actor.endsWith(' · MCP')))
  const income={...common,requestId:randomUUID(),items:[{amount:'123.45',sourceId},{amount:'1'}]}
  const limited=await restricted.call('create_income',income)
  assert.ok(limited.transactionId && !limited.transaction)
  const credited=await call('get_transaction',{id:limited.transactionId})
  assert.equal(credited.lines[0].source,'Грант')
  assert.deepEqual(Object.keys(credited.links),['web'])
  assert.equal(limited.links.web,credited.links.web)
  assert.equal(credited.lines[1].sourceId,source.id)
  await browser('settings',{request:randomUUID(),feeCategory:null,previous:'fee'})
  const transfer={timezone,occurredAt:common.occurredAt,fromAccountId:accountId,toAccountId:'cash',assetId:'eur',
    amount:'10',requestId:randomUUID(),fee:{amount:'0.01'}}
  const blockUrl='https://example.org/blocks/'+'abc123'.repeat(30)
  const moved=await call('create_transfer',{...transfer,related:[credited.links.web],externalLinks:[{url:blockUrl,title:'Перевод'}]})
  assert.deepEqual(moved.transaction.externalLinks,[{url:blockUrl,title:'Перевод'}])
  const byLink={from:'2026-10-25',to:'2026-10-25',text:blockUrl}
  assert.deepEqual((await call('search_transactions',byLink)).items.map(t=>t.id),[moved.transactionId])
  assert.equal((await call('statement',{...byLink,account:'cash',text:'ПЕРЕВОД'})).items[0].transactionId,moved.transactionId)
  assert.equal((await call('summary',{...byLink,text:'example.org'})).items[0].expense,'0.01')
  assert.equal((await call('breakdown',{...byLink,kind:'expense',target:'eur'})).total,'0.01')
  assert.equal(moved.links.web,moved.transaction.links.web)
  assert.equal(moved.transaction.related[0].transactionId,credited.id)
  assert.equal((await call('get_transaction',{id:credited.id})).related[0].incoming,true)
  const detached=await call('edit_transaction',{requestId:randomUUID(),id:credited.id,expectedVersion:credited.version,related:[moved.links.web],externalLinks:[{url:blockUrl}]})
  assert.deepEqual((await call('get_transaction',{id:credited.id})).externalLinks,[{url:blockUrl,title:''}])
  const detachedAgain=await call('edit_transaction',{requestId:randomUUID(),id:credited.id,expectedVersion:detached.version,removeRelated:[moved.links.web],removeExternalLinks:[blockUrl]})
  assert.deepEqual(detachedAgain.transaction.externalLinks,[])
  assert.equal(detachedAgain.transaction.related[0].incoming,true)
  const receiptLine={amount:'2.40',sourceId,tagIds:[tag],note:'Проверка вида'}
  const deposit=await call('create_income',{...common,requestId:randomUUID(),items:[receiptLine],related:[credited.links.web]})
  const retype={id:deposit.transactionId,expectedVersion:deposit.version,requestId:randomUUID(),
    lines:[{id:deposit.transaction.lines[0].id,type:'transfer'},{add:true,type:'transfer',accountId:'cash'}]}
  const paired=await call('edit_transaction',retype)
  assert.equal((await call('edit_transaction',retype)).replayed,true)
  assert.equal(paired.links.web,deposit.links.web)
  assert.equal(paired.transaction.related[0].transactionId,credited.id)
  const convertedPair=await call('get_transaction',{id:deposit.transactionId,timeDetails:true})
  assert.deepEqual(convertedPair.lines.map(l=>[l.role,l.accountId,l.amount]),[['from','cash','-2.40'],['to',accountId,'2.40']])
  for(const line of convertedPair.lines){
    assert.deepEqual([line.recordedZone,line.occurredAt,line.tagIds,line.note],[timezone,'2026-10-25T00:30:00Z',[tag],receiptLine.note])
  }
  const cost=await call('edit_transaction',{id:convertedPair.id,expectedVersion:convertedPair.version,requestId:randomUUID(),
    lines:[{id:convertedPair.lines[0].id,type:'expense',categoryId},{id:convertedPair.lines[1].id,remove:true}]})
  assert.equal(cost.transaction.lines[0].categoryId,categoryId)
  const gain=await call('edit_transaction',{id:convertedPair.id,expectedVersion:cost.version,requestId:randomUUID(),
    lines:[{id:cost.transaction.lines[0].id,type:'income',sourceId}]})
  assert.deepEqual([gain.transaction.lines[0].amount,gain.transaction.lines[0].sourceId],['2.40',sourceId])
  await call('void_transaction',{requestId:randomUUID(),id:convertedPair.id,expectedVersion:gain.version,reason:'Проверка смены вида'})
  assert.deepEqual(moved.transaction.lines.map(l=>l.amount),['-10.00','10.00','-0.01'])
  assert.equal(moved.transaction.lines[2].categoryId,category.id)
  await browser('settings',{request:randomUUID(),feeCategory:'fee',previous:null})
  const exchanged=await call('create_exchange',{...common,amount:'1',receivedAmount:'1.234',receivedAssetId:asset,
    fee:{amount:'0.02'},requestId:randomUUID()})
  assert.deepEqual(exchanged.transaction.lines.map(l=>l.amount),['-1.00','1.234','-0.02'])
  assert.equal(exchanged.transaction.lines[2].categoryId,'fee')
  const adjust={rules:[{id:moved.transactionId,expectedVersion:moved.version,mode:'shift',shiftSeconds:3,targetZone:'UTC'}]}
  const preview=await call('preview_time_change',adjust)
  assert.equal(preview.counts.change,1)
  assert.equal(preview.items[0].lines[0].account,'Проекты / Мастерская')
  assert.equal(preview.items[0].lines[2].after.occurredAt,'2026-10-25T00:30:03Z')
  const approved={...adjust,requestId:randomUUID(),previewToken:preview.previewToken}
  const time=await call('apply_time_change',approved)
  assert.equal(time.operations,1)
  assert.equal((await call('apply_time_change',approved)).replayed,true)
  assert.equal((await call('request_status',{requestId:approved.requestId})).version,time.version)
  const restored={undoVersion:time.version}
  const back=await call('preview_time_change',restored)
  await call('apply_time_change',{...restored,requestId:randomUUID(),previewToken:back.previewToken})
  const original=await call('get_transaction',{id:moved.transactionId,timeDetails:true})
  assert.deepEqual(original.lines.map(l=>l.occurredAt),Array(3).fill('2026-10-25T00:30:00Z'))
  const match=await call('preview_time_change',{rules:[{filter:{from:'2026-10-25',to:'2026-10-25',account:accountId,type:'exchange'},
    mode:'keepInstant',targetOffset:'+02:00'}]})
  assert.equal(match.total,1)
  await browser('settings',{request:randomUUID(),account:'cash',through:'2020-01-01T00:00:00Z',revision:(await browser('catalog')).revision})
  const past={rules:[{id:original.id,expectedVersion:original.version,mode:'set',wall:'2020-01-01T00:00:00',targetZone:'UTC'}]}
  const locked=await call('preview_time_change',past)
  assert.equal(locked.counts.locked,1)
  await call('apply_time_change',{...past,previewToken:locked.previewToken,requestId:randomUUID()},'account_reconciled')
  assert.equal((await call('get_transaction',{id:original.id})).version,original.version)
  const {name}=(await browser('catalog')).book
  await browser('renameBook',{name,previous:name,previousTimezone:null,defaultTimezone:'Europe/Sofia'})
  assert.equal((await call('get_budget')).timezone,'Europe/Sofia')
  await call('create_expense',{...withoutZone,requestId:randomUUID(),accountId:'cash',
    occurredAt:'2020-01-01T01:00:00+01:00'},'account_reconciled')
  const fixed=await call('create_expense',{...withoutZone,requestId:randomUUID(),occurredAt:'2026-12-24T01:00:00+01:00'})
  const fixedClock=()=>call('get_transaction',{id:fixed.transactionId,timeDetails:true})
  const exact=await fixedClock()
  assert.equal(exact.lines.length,2)
  assert.ok(exact.lines.every(l=>l.recordedZone===null && l.calculatedOffset===false && l.recordedOffset==='+01:00'
    && l.wall==='2026-12-24T01:00:00' && l.occurredAt==='2026-12-24T00:00:00Z'))
  await call('edit_transaction',{requestId:randomUUID(),id:exact.id,expectedVersion:exact.version,
    lines:[{id:exact.lines[0].id,occurredAt:'2026-12-24T05:45:00+05:45'}]})
  const revisedClock=await fixedClock()
  const edited=revisedClock.lines[0]
  assert.deepEqual([edited.wall,edited.recordedOffset,edited.recordedZone,edited.calculatedOffset,edited.occurredAt],
    ['2026-12-24T05:45:00','+05:45',null,false,'2026-12-24T00:00:00Z'])
  assert.equal(revisedClock.lines[1].recordedOffset,'+01:00')
  await call('void_transaction',{requestId:randomUUID(),id:exact.id,expectedVersion:revisedClock.version,reason:'Проверка смещения'})
  const local=await call('create_expense',{...withoutZone,requestId:randomUUID(),occurredAt:'2026-12-24T16:41:17'})
  const detail=await call('get_transaction',{id:local.transactionId,timeDetails:true})
  assert.ok(detail.lines.every(l=>l.recordedZone==='Europe/Sofia' && l.occurredAt==='2026-12-24T14:41:17Z'))
  await call('edit_transaction',{requestId:randomUUID(),id:detail.id,expectedVersion:detail.version,timezone,
    lines:detail.lines.map(l=>({id:l.id,occurredAt:l.wall}))})
  const updated=await call('get_transaction',{id:detail.id,timeDetails:true})
  assert.ok(updated.lines.every(l=>l.recordedZone===timezone && l.occurredAt==='2026-12-24T15:41:17Z'))
  await call('void_transaction',{requestId:randomUUID(),id:detail.id,expectedVersion:updated.version,reason:'Проверка пояса'})
  const receiptUrl=await receiptWrites({call,restricted,accountId,common,check,picture})
  await browser('renameBook',{name,previous:name,previousTimezone:'Europe/Sofia',defaultTimezone:null})
  await writer.revoke()
  await restricted.revoke()
  console.log('OK MCP: five catalogs, create-only rights, receipts, atomic transfers, edits, cancellations, replay and conflicts')
  return receiptUrl
}

async function receiptWrites({call,restricted,accountId,common,check,picture}){
  const source='Чай 2.40'
  // Only transactions:create lifts the normal 256 KiB limit for this connection.
  const image=Buffer.concat([Buffer.from(picture.content[1].data,'base64'),Buffer.alloc(280000)])
  const upload={requestId:randomUUID(),source,accountId,assetId:'eur',pages:['data:image/png;base64,'+image.toString('base64')]}
  const queued=await restricted.call('create_receipt',upload)
  assert.ok(queued.receiptId&&!queued.transactionId&&!JSON.stringify(queued).includes(source))
  assert.equal((await restricted.call('create_receipt',upload)).replayed,true)
  assert.equal((await restricted.call('request_status',{requestId:upload.requestId})).receiptId,queued.receiptId)
  assert.equal((await call('get_receipt_status',{receiptId:queued.receiptId})).links.web,queued.links.web)
  await restricted.call('create_receipt',{...upload,source:'Чай 1'},'idempotency_conflict')
  await call('create_receipt',{requestId:randomUUID()},'invalid_parameter')
  const receipt={pages:['data:application/pdf;base64,'+Buffer.from('%PDF-1.4\n%%EOF').toString('base64')]}
  const single={...common,items:[{amount:'2.40'}],requestId:randomUUID()}
  await call('create_expense',{...check,requestId:randomUUID(),receipt},'invalid_parameter')
  const purchase=await call('create_expense',{...single,receipt})
  assert.equal(purchase.receiptId,purchase.transaction.receiptId)
  assert.equal(purchase.links.receiptWeb,purchase.transaction.links.receiptWeb)
  assert.equal((await call('get_receipt_status',{receiptId:purchase.receiptId})).transactionId,purchase.transactionId)
  assert.equal((await call('create_expense',{...single,receipt})).replayed,true)
  await call('create_expense',{...single,requestId:randomUUID(),receipt},'write_conflict')
  const expense=await call('create_expense',{...single,requestId:randomUUID()})
  const attach={requestId:randomUUID(),id:expense.transactionId,expectedVersion:expense.version,receipt:{source}}
  const attached=await call('edit_transaction',attach)
  assert.equal((await call('get_transaction',{id:expense.transactionId})).receiptId,attached.receiptId)
  assert.equal((await call('edit_transaction',attach)).replayed,true)
  assert.equal((await call('request_status',{requestId:attach.requestId})).links.receiptWeb,attached.links.receiptWeb)
  for(const record of [purchase,attached])await call('void_transaction',{
    requestId:randomUUID(),id:record.transactionId,expectedVersion:record.version,reason:'Проверка чеков'})
  return queued.links.web
}

async function iconWrites({writer,updater,remover,add,account,picture,browser}){
  assert.deepEqual(await remover.list(),['get_budget','find_catalog','list_icons','get_icon','delete_icon','request_status'])
  for(const [key,name] of [[writer,'edit_icon'],[updater,'delete_icon'],[remover,'create_icon']]){
    assert.equal((await key.rpc('tools/call',{name})).error.code,-32602)
  }
  const old=picture.structuredContent, before=await account()
  const edit={id:old.id,requestId:randomUUID(),expectedVersion:before.version}
  await updater.call('edit_icon',edit,'invalid_parameter')
  await updater.call('edit_icon',{...edit,expectedVersion:old.version,resetUrl:true},'version_conflict')
  const {large}=require('./api.cjs').iconFiles()
  const prefix='data:image/png;base64,'
  const replacement=await updater.call('edit_icon',{...edit,url:prefix+large.toString('base64')})
  assert.deepEqual(replacement.item,{id:old.id,createdAt:old.createdAt,url:old.url,version:replacement.version})
  assert.equal((await account()).iconId,old.id)
  const pixels=Buffer.from(await (await fetch(old.url)).arrayBuffer())
  assert.deepEqual([pixels.readUInt32BE(16),pixels.readUInt32BE(20)],[64,64])
  assert.notEqual(pixels.toString('base64'),picture.content[1].data)
  for(const url of ['https://drengi.example.com/icon.png',prefix+'!!']){
    await writer.call('create_icon',{requestId:randomUUID(),url},'invalid_parameter')
  }
  const upload={requestId:randomUUID(),url:prefix+picture.content[1].data}
  const created=await writer.call('create_icon',upload)
  const id=created.resourceId
  assert.deepEqual([created.resource,created.action,created.item.id],['icons','create',id])
  assert.equal((await writer.call('create_icon',{...upload,requestId:randomUUID()},'write_conflict')).error.existing,id)
  const rotate={requestId:randomUUID(),id,expectedVersion:created.version,resetUrl:true}
  const rotated=await updater.call('edit_icon',rotate)
  assert.notEqual(rotated.item.url,created.item.url)
  assert.equal((await fetch(created.item.url)).status,404)
  assert.equal((await updater.call('edit_icon',rotate)).replayed,true)
  const folder=await add('accounts','С иконкой',{kind:'folder',iconId:id})
  const set={requestId:randomUUID(),id:before.id,expectedVersion:(await account()).version,iconId:id}
  await updater.call('set_account_icon',{...set,expectedVersion:before.version},'version_conflict')
  await updater.call('set_account_icon',set)
  assert.equal((await account()).iconId,id)
  const used=await remover.call('get_icon',{id})
  assert.ok(used.deleteBlocked)
  assert.deepEqual([used.accountIds,used.folderIds],[[before.id],[folder]])
  assert.deepEqual(await updater.call('get_icon',{id}),used)
  assert.equal((await writer.call('get_icon',{id})).accountIds,undefined)
  const remove={id,requestId:randomUUID(),expectedVersion:used.version}
  const blocked=await remover.call('delete_icon',remove,'catalog_in_use')
  assert.deepEqual([blocked.error.accountIds,blocked.error.folderIds],[[before.id],[folder]])
  for(const target of [before.id,folder]){
    await updater.call('set_account_icon',{id:target,requestId:randomUUID(),expectedVersion:(await account()).version,iconId:null})
  }
  assert.equal((await account()).iconId,null)
  await remover.call('delete_icon',remove,'version_conflict')
  const free=await remover.call('get_icon',{id})
  const drop={...remove,requestId:randomUUID(),expectedVersion:free.version}
  // An avatar can start using the icon without changing the catalog version.
  const {member}=await writer.call('get_budget')
  const avatar=(icon,previous)=>browser('profile',{target:member.id,name:member.name,icon,previous:{name:member.name,icon:previous,active:true}})
  await avatar(id,null)
  const linked=await updater.call('get_icon',{id})
  assert.deepEqual(linked,{...free,deleteBlocked:used.deleteBlocked,accountIds:[],folderIds:[]})
  await updater.call('edit_icon',{...drop,requestId:randomUUID(),url:upload.url},'catalog_in_use')
  await remover.call('delete_icon',drop,'catalog_in_use')
  await avatar(null,id)
  assert.equal((await remover.call('delete_icon',drop)).action,'delete')
  assert.equal((await remover.call('delete_icon',drop)).replayed,true)
  assert.equal((await remover.call('request_status',{requestId:drop.requestId})).resourceId,id)
  await remover.call('get_icon',{id},'not_found')
  assert.equal((await fetch(rotated.item.url)).status,404)
  const replay=await writer.call('create_icon',upload)
  assert.ok(replay.replayed && !replay.item)
  console.log('OK MCP icons: 5 MiB replacement, creation, assignment, public link reset, deletion, permissions and replay')
}
