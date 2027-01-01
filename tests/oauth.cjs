const assert=require('node:assert/strict')
const {randomUUID,randomBytes,createHash}=require('node:crypto')
const {client}=require('./mcp.cjs')

module.exports=async function testOAuth({base,pg,api,layout,click,fill,ownerPass,id,book,otherUser}){
  const origin=base.slice(0,-1),resource=base+'mcp/'+book
  const redirect_uri='https://drengi.example.com/oauth/return?via=client'
  const challenge=await fetch(resource,{method:'POST'})
  assert.equal(challenge.status,401)
  const metadata=challenge.headers.get('www-authenticate').match(/^Bearer resource_metadata="([^"]+)", scope="mcp"$/)[1]
  assert.equal(metadata,base+'.well-known/oauth-protected-resource/mcp/'+book)
  const prm=await (await fetch(metadata)).json()
  assert.equal(prm.resource,resource)
  assert.deepEqual(prm.authorization_servers,[origin])
  assert.deepEqual(prm.scopes_supported,['mcp'])
  const server=await (await fetch(base+'.well-known/oauth-authorization-server')).json()
  assert.equal(server.issuer,origin)
  assert.deepEqual(server.code_challenge_methods_supported,['S256'])
  const register=async(data={},status=201)=>{
    const res=await fetch(server.registration_endpoint,{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({redirect_uris:[redirect_uri],client_name:'Клиент с длинным названием для проверки формы',
        token_endpoint_auth_method:'none',grant_types:['authorization_code','refresh_token'],...data})})
    assert.equal(res.status,status)
    assert.match(res.headers.get('cache-control'),/no-store/)
    return res.json()
  }
  for(const url of ['http://drengi.example.com/cb','javascript:alert(1)','https://user@drengi.example.com/',
    redirect_uri+'#fragment',redirect_uri+'&%63ode=foo','http://localhost.example.com/cb','https://drengi.example.com\\@other.example']){
    assert.equal((await register({redirect_uris:[url]},400)).error,'invalid_redirect_uri')
  }
  await register({redirect_uris:['http://127.0.0.1:8080/cb','http://[::1]:8080/cb']})
  await register({grant_types:['password']},400)
  const {client_id,client_secret}=await register()
  assert.equal(client_secret,undefined)
  const code_verifier=randomBytes(48).toString('base64url')
  const code_challenge=createHash('sha256').update(code_verifier).digest('base64url')
  const params={resource,client_id,redirect_uri,response_type:'code',code_challenge,code_challenge_method:'S256',
    scope:'mcp offline_access',state:randomUUID()+' &=+%'}
  const url=extra=>server.authorization_endpoint+'?'+new URLSearchParams({...params,...extra})
  const begin=async(extra={},status=303,suffix='')=>{
    const res=await fetch(url(extra)+suffix,{redirect:'manual'})
    assert.equal(res.status,status)
    if(status!==303){assert.ok(!res.headers.has('location'));return}
    const target=new URL(res.headers.get('location'),base)
    assert.equal(target.origin,origin)
    return new URLSearchParams(target.hash.slice(1)).get('oauth')
  }
  for(const invalid of [{redirect_uri:redirect_uri+'2'},{code_challenge_method:'plain'},{code_challenge:''},
    {response_type:'token'},{scope:'mcp admin'},{resource:base+'api'},{resource:''},{resource:resource+'/'}])await begin(invalid,400)
  await begin({client_id:'invalid'},400)
  await begin({},400,'&resource='+encodeURIComponent(resource))
  const form=(endpoint,p,headers={})=>fetch(endpoint,{method:'POST',headers,body:new URLSearchParams(p),redirect:'manual'})
  const token=async(p,status=200,headers={})=>{
    const res=await form(server.token_endpoint,{resource,client_id,...p},headers)
    assert.equal(res.status,status)
    assert.match(res.headers.get('cache-control'),/no-store/)
    const data=await res.json()
    if(status===200){
      assert.equal(data.token_type,'Bearer')
      assert.equal(data.expires_in,900)
      assert.ok(data.access_token)
    }
    return data
  }
  const callback=async()=>{
    await pg.waitForURL(redirect_uri+'&*')
    const result=new URL(pg.url()).searchParams
    assert.equal(result.get('iss'),origin)
    assert.equal(result.get('state'),params.state)
    assert.equal(result.get('via'),'client')
    assert.ok(!result.has('access_token')&&!result.has('refresh_token'))
    return result
  }
  // The fake app never goes out over the network.
  await pg.route('https://drengi.example.com/**',r=>r.fulfill({contentType:'text/html',body:'OK'}))
  await api(pg,'signIn',otherUser)
  const switchUser=pg.getByRole('button',{name:'Выйти и сменить аккаунт'})
  await pg.goto(base+'#oauth=bad')
  await pg.getByText(/Запрос на подключение недействителен/).waitFor()
  assert.equal(await switchUser.count(),0)
  await pg.goto(url())
  const denied=pg.getByRole('alert').filter({hasText:'нет доступа к этому бюджету'})
  await denied.waitFor()
  assert.ok((await denied.innerText()).includes(otherUser.login))
  assert.doesNotMatch(await pg.locator('.gate').innerText(),/Ассистент|Разрешить доступ/)
  assert.equal(pg.url(),base)
  await layout(pg)
  await click(pg,'Светлая тема')
  await layout(pg)
  await click(pg,'Тёмная тема')
  await switchUser.click()
  await pg.locator('#auth-signIn').waitFor()
  assert.equal((await api(pg,'session')).user,null)
  // Continue the original request after signing in. The callback must retain its state.
  await fill(pg,'Логин','local-owner')
  await fill(pg,'Пароль',ownerPass)
  await click(pg,'Войти')
  const identity=pg.getByLabel('Только проверка подключения')
  await identity.waitFor()
  assert.ok(await identity.isChecked())
  assert.equal(pg.url(),base)
  assert.match(await pg.locator('.gate').innerText(),/Ассистент.*Автор/s)
  assert.equal(await pg.getByRole('checkbox').count(),0)
  const duration=pg.getByRole('combobox',{name:'Срок доступа'})
  assert.equal(await duration.inputValue(),'30d')
  assert.equal(await duration.locator('option').count(),3)
  await layout(pg)
  await click(pg,'Отклонить')
  const denial=await callback()
  assert.equal(denial.get('error'),'access_denied')
  assert.ok(!denial.has('code'))
  const keys=async()=> (await api(pg,'apiKeys',{book})).keys
  assert.deepEqual(await keys(),[])
  const ticket=await begin()
  await api(pg,'oauthPreview',{ticket:'bad'},400)
  const {context}=await api(pg,'oauthPreview',{ticket})
  const consent={...context,identity:id,ticket}
  assert.equal((await api(pg,'oauthApprove',consent,403)).step,'reauth')
  await api(pg,'oauthApprove',{...consent,generation:randomUUID()},409)
  const accessOnly={client_id:(await register({grant_types:['authorization_code']})).client_id,scope:'mcp'}
  await pg.goto(url(accessOnly))
  await pg.getByText('Доступ на 15 минут. Приложение не поддерживает продление.').waitFor()
  assert.equal(await duration.count(),0)
  await pg.goto(url({scope:'mcp'}))
  assert.equal(await duration.inputValue(),'once')
  await duration.selectOption('180d')
  await duration.press('Tab')
  assert.equal(await pg.locator(':focus').innerText(),'Отклонить')
  assert.equal(await duration.inputValue(),'180d')
  await pg.getByLabel('Справочники без остатков').check()
  const create=pg.getByRole('checkbox',{name:'Создавать операции'})
  await create.check()
  await pg.getByText(/запросить данные у налоговой и использовать ИИ, если он разрешён/).waitFor()
  await layout(pg)
  await create.uncheck()
  const catalog=pg.getByRole('group',{name:'Справочники',exact:true})
  const labels=['Добавлять','Редактировать','Удалять']
  assert.deepEqual((await catalog.locator('label').allTextContents()).map(text=>text.trim()),labels)
  for(const label of labels){
    const option=catalog.getByRole('checkbox',{name:label+' элементы справочников',exact:true})
    assert.equal(await option.isChecked(),false)
    await option.check()
  }
  assert.equal(await pg.getByText(/объединять дубли/).count(),0)
  await pg.locator('details summary').click()
  await layout(pg)
  await click(pg,await pg.getByRole('button',{name:'Светлая тема'}).count()?'Светлая тема':'Тёмная тема')
  await layout(pg)
  await click(pg,'Разрешить доступ')
  await fill(pg,'Текущий пароль',ownerPass)
  await click(pg,'Подтвердить вход')
  const code=(await callback()).get('code')
  assert.ok(code)
  for(const catalogWrites of [['delete','delete'],['merge']])await api(pg,'oauthApprove',{...consent,scope:'ledger',catalogWrites},422)
  await api(pg,'oauthApprove',{...consent,scope:'identity',catalogWrites:['delete']},422)
  for(const value of ['once','365d',null,180])await api(pg,'oauthApprove',{...consent,duration:value},422)
  await api(pg,'oauthApprove',{...consent,ticket:await begin(accessOnly),duration:'until_revoked'},422)
  const extend=(key,value='until_revoked')=>({book,...context,identity:id,id:key.id,previous:key.expires,duration:value})
  const [pending]=await keys()
  assert.equal(pending.canExtend,false)
  assert.ok(pending.expires-pending.created<=180)
  await api(pg,'oauthExtend',extend(pending),409)
  const exchange={code,redirect_uri,code_verifier,grant_type:'authorization_code'}
  await token({...exchange,resource:''},400)
  for(const invalid of [{redirect_uri:redirect_uri+'2'},{client_id:(await register()).client_id},{resource:base+'mcp/personal'},
    {code_verifier:code_verifier+'x'}])assert.equal((await token({...exchange,...invalid},400)).error,'invalid_grant')
  const issued=await token(exchange)
  assert.ok(issued.refresh_token)
  const [initial]=await keys()
  const checkDays=(key,days)=>assert.ok(Math.abs(key.expires-Date.now()/1000-days*86400)<60)
  checkDays(initial,180)
  const mcp=client(resource,issued.access_token)
  assert.deepEqual((await mcp.call('get_budget')).permissions,
    ['budget:read','catalog:read','catalog:create','catalog:update','catalog:delete'])
  await client(base+'mcp/personal',issued.access_token).rpc('tools/list',{},401)
  await client(resource,issued.refresh_token).rpc('tools/list',{},401)
  for(const path of ['api/v1','api/v1/budgets/'+book])assert.equal((await fetch(base+path,{headers:mcp.headers})).status,401)
  const tools=await mcp.list()
  assert.ok(tools.includes('create_catalog_item')&&!tools.includes('create_expense')&&!tools.includes('create_receipt'))
  const schema=(await mcp.rpc('tools/list')).result.tools
  for(const name of ['rename_account','create_icon','edit_icon','set_account_icon','delete_icon']){
    const tool=schema.find(t=>t.name===name)
    assert.equal(tool.annotations.readOnlyHint,false)
    assert.equal(tool.annotations.destructiveHint,name!=='create_icon')
    assert.ok(tool.annotations.idempotentHint && tool.inputSchema.required.includes('requestId'))
    if(name!=='create_icon')assert.ok(tool.inputSchema.required.includes('expectedVersion'))
  }
  const icon=await mcp.call('create_icon',{requestId:randomUUID(),
    url:'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='})
  const edit=await mcp.call('edit_icon',{requestId:randomUUID(),id:icon.resourceId,expectedVersion:icon.version,resetUrl:true})
  assert.equal((await mcp.call('delete_icon',{requestId:randomUUID(),id:icon.resourceId,expectedVersion:edit.version})).action,'delete')
  const requestId=randomUUID()
  const made=await mcp.call('create_catalog_item',{requestId,catalog:'tags',name:'Через OAuth'})
  const refresh={grant_type:'refresh_token',refresh_token:issued.refresh_token}
  await token({...refresh,resource:base+'mcp/personal'},400)
  const rotated=await token(refresh)
  assert.ok(rotated.refresh_token && rotated.refresh_token!==issued.refresh_token)
  await mcp.rpc('tools/list',{},401)
  const connected=client(resource,rotated.access_token)
  assert.equal((await connected.call('request_status',{requestId})).resourceId,made.resourceId)
  const [key]=await keys()
  assert.equal(key.redirect,'drengi.example.com')
  assert.equal(key.expires,initial.expires)
  assert.ok(key.canExtend && key.lastUsed)
  await api(pg,'oauthExtend',extend(key,'365d'),422)
  const other=await api(pg,'oauthPreview',{ticket:await begin({resource:base+'mcp/personal'})})
  await api(pg,'oauthExtend',{...extend(key),...other.context,book:'personal'},409)
  await api(pg,'logout',{identity:id})
  await api(pg,'signIn',{login:'local-owner',password:ownerPass})
  assert.equal((await api(pg,'oauthExtend',extend(key),403)).step,'reauth')
  await pg.goto(base+'?book='+book)
  await click(pg,'Настройки')
  await click(pg,'API и MCP')
  const summary='Справочники — добавлять, редактировать, удалять'
  await pg.getByText(summary,{exact:true}).waitFor()
  await click(pg,'Продлить')
  await pg.getByRole('dialog',{name:'Продлить доступ MCP'}).getByText(summary).waitFor()
  assert.equal(await duration.inputValue(),'180d')
  await duration.selectOption('until_revoked')
  await layout(pg)
  await click(pg,'Продлить доступ')
  await fill(pg,'Текущий пароль',ownerPass)
  assert.equal((await keys())[0].expires,key.expires)
  await click(pg,'Подтвердить вход')
  await pg.getByText('Срок доступа изменён').waitFor()
  await pg.getByText(/MCP.*drengi.example.com.*до отзыва/).waitFor()
  assert.equal(await pg.getByRole('button',{name:'Продлить',exact:true}).count(),0)
  await layout(pg)
  const [extended]=await keys()
  assert.equal(extended.expires,null)
  assert.equal(extended.canExtend,false)
  assert.equal(extended.id,key.id)
  await api(pg,'oauthExtend',extend(key,'180d'),409)
  assert.deepEqual(await connected.list(),tools)
  const renewed=await token({...refresh,refresh_token:rotated.refresh_token})
  assert.equal((await keys())[0].expires,null)
  assert.equal((await token(refresh,400)).error,'invalid_grant')
  await client(resource,renewed.access_token).rpc('tools/list',{},401)
  await token({...refresh,refresh_token:renewed.refresh_token},400)
  assert.deepEqual(await keys(),[])
  await api(pg,'oauthExtend',extend(key),409)

  async function approve(extra={},options={}){
    const approval={...consent,ticket:await begin(extra),...options}
    const {redirect}=await api(pg,'oauthApprove',approval)
    await api(pg,'oauthApprove',approval,409)
    return {...exchange,code:new URL(redirect).searchParams.get('code')}
  }
  const single=await approve({scope:'mcp'})
  const short=await token(single)
  assert.equal(short.refresh_token,undefined)
  const [once]=await keys()
  assert.equal(once.canExtend,false)
  await api(pg,'oauthExtend',extend(once),409)
  assert.deepEqual(await client(resource,short.access_token).list(),['get_budget'])
  await token(single,400)
  await client(resource,short.access_token).rpc('tools/list',{},401)
  const race=await token(await approve())
  const [monthly]=await keys()
  checkDays(monthly,30)
  await api(pg,'oauthExtend',extend(monthly,'180d'))
  checkDays((await keys())[0],180)
  await api(pg,'oauthExtend',extend(monthly),409)
  const renew=()=>form(server.token_endpoint,{resource,client_id,...refresh,refresh_token:race.refresh_token})
  const concurrent=await Promise.all([renew(),renew()])
  assert.deepEqual(concurrent.map(r=>r.status).sort(),[200,400])
  await client(resource,(await concurrent.find(r=>r.ok).json()).access_token).rpc('tools/list',{},401)
  assert.deepEqual(await keys(),[])
  const uploader=client(resource,(await token(await approve({},{scope:'catalog',writes:['create']}))).access_token)
  const uploadTools=await uploader.list()
  assert.ok(uploadTools.includes('create_receipt')&&!uploadTools.includes('get_receipt_status')&&!uploadTools.includes('edit_transaction'))
  const upload=await uploader.call('create_receipt',{requestId:randomUUID(),source:'Чай 2 EUR'})
  assert.equal((await uploader.call('request_status',{requestId:upload.requestId})).receiptId,upload.receiptId)
  await api(pg,'revokeApiKey',{...context,book,id:(await keys())[0].id})
  await uploader.rpc('tools/list',{},401)
  for(const method of ['client_secret_basic','client_secret_post']){
    const creds=await register({token_endpoint_auth_method:method})
    const approval=await approve({client_id:creds.client_id},{duration:'until_revoked'})
    await token({...approval,client_id:creds.client_id},401)
    const headers=method==='client_secret_basic'?{Authorization:'Basic '+Buffer.from(creds.client_id+':'+creds.client_secret).toString('base64')}:{}
    const auth={client_id:creds.client_id,...(headers.Authorization?{}:{client_secret:creds.client_secret})}
    const access=await token({...approval,...auth},200,headers)
    assert.equal((await keys())[0].expires,null)
    if(headers.Authorization){
      for(const value of [access.refresh_token,access.refresh_token,'unknown']){
        assert.equal((await form(server.revocation_endpoint,{...auth,token:value},headers)).status,200)
      }
    }else{
      await api(pg,'revokeApiKey',{...context,book,id:(await keys())[0].id})
    }
    await client(resource,access.access_token).rpc('tools/list',{},401)
    await token({...refresh,...auth,refresh_token:access.refresh_token},400,headers)
  }
  assert.deepEqual(await keys(),[])
  await api(pg,'logout',{identity:id})
  await pg.context().close()
  console.log('OK MCP OAuth: discovery, registration, consent, PKCE, budget binding, grant durations, extension, renewal, replay and revocation')
}
