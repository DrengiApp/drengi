// Fresh, isolated Compose project. Only its own ledger, image and temporary keys are removed.
const assert=require('node:assert/strict')
const {spawnSync}=require('node:child_process')
const {randomUUID}=require('node:crypto')
const fs=require('node:fs')
const http=require('node:http')
const https=require('node:https')
const {tmpdir}=require('node:os')
const {chromium}=require('playwright')
const totp=require('./totp.cjs')
const dir=fs.mkdtempSync(tmpdir()+'/drengi-install-')
const instance='test-'+randomUUID().slice(0,12), project='drengi-server-'+instance
const version=fs.readFileSync('VERSION','utf8').trim()
const image=project+':'+version
const home=dir+'/'+project
const env={...process.env,XDG_DATA_HOME:dir,DRENGI_INSTANCE:instance,DRENGI_RATES:'on',DRENGI_TELEGRAM:'on',DRENGI_HOME:home}
const host='drengi.test', origin='https://'+host
let port
const run=(cmd,args,ok=true,input)=>{
  const {status,stdout,stderr}=spawnSync(cmd,args,{env,encoding:'utf8',input})
  if(ok)assert.equal(status,0,cmd+' '+args[0]+' '+stderr?.slice(-1800))
  else assert.ok(status>0,'Expected refusal for '+args[1])
  return stdout
}
const server=(...args)=>run('bin/drengi',['server',...args])
const reject=(...args)=>run('bin/drengi',['server',...args],false)
const compose=['compose','--env-file','/dev/null','-f','compose.yaml','-p',project]
const postgres=[...compose,'exec','-T','--user','postgres','db']
const sql=(query,db='drengi')=>run('docker',[...postgres,'psql','-d',db,'-Atqc',query]).trim()
function code(output){
  const match=output.match(/[0-9A-F]{4}(?:-[0-9A-F]{4}){3}/)
  assert.ok(match,'Missing installation code')
  return match[0]
}
function post(path,data,status,headers={}){
  return new Promise((resolve,reject)=>{
    const fields={host,origin,'X-Forwarded-Proto':'https','X-Drengi':'1','Content-Type':'application/json',...headers}
    if(fields.origin===null)delete fields.origin
    const req=http.request({hostname:'127.0.0.1',port,path,method:'POST',headers:fields},res=>{
      res.resume()
      if(![status].flat().includes(res.statusCode))reject(new Error(path+' expected '+status+', got '+res.statusCode))
      else resolve(res.statusCode)
    })
    req.on('error',reject)
    req.end(JSON.stringify(data))
  })
}
// Passkey autofill can already be listening. Its short browser binding never authorizes a session.
async function signedOut(page){
  const cookies=await page.context().cookies()
  assert.ok(cookies.every(c=>c.name==='__Host-drengi_session_passkey' && c.secure && c.httpOnly && c.sameSite==='Strict'
    && c.path==='/' && c.expires<Date.now()/1000+370))
}
const failures='SELECT otp_failures FROM app_users'
const expireLimits=()=>sql("UPDATE login_limits SET until_at=now()-interval '1 minute'")
async function passwordReset(browser,page,credentials,used,revoked,unused){
  const identity=sql('SELECT id FROM app_users')
  const cookie=(await page.context().cookies()).find(c=>c.name==='__Host-drengi_session')
  const session={Cookie:cookie.name+'='+cookie.value}
  const current={identity,currentPassword:credentials.password}
  const rejected={...credentials,otp:used}
  const unchanged="SELECT (SELECT count(*) FROM sessions),cardinality(otp_recovery),otp_secret IS NOT NULL,(SELECT count(*) FROM api_keys) FROM app_users"
  assert.equal(sql(unchanged),'2|10|t|1')
  assert.equal(sql(failures),'0')
  expireLimits()
  await post('/api/reauthenticate',{...current,appOnly:false,otp:revoked},422,session)
  await post('/api/credentials',{...current,login:credentials.login,password:randomUUID(),otp:revoked},422,session)
  assert.equal(sql(failures),'2')
  // The ten-minute limit expires independently. Password-only challenges and wrong passwords do not break a streak.
  for(const n of [10,20,29]){
    expireLimits()
    const previous=Number(sql(failures))
    for(let i=previous;i<n;i++)await post('/api/signIn',rejected,422,{'X-Real-IP':'192.0.2.1'})
    assert.equal(sql(failures),String(n))
  }
  expireLimits()
  await post('/api/signIn',{...rejected,password:'wrong'},401)
  await post('/api/signIn',{...credentials,otp:''},422)
  const fresh=await browser.newPage({ignoreHTTPSErrors:true,viewport:{width:320,height:680}})
  fresh.setDefaultTimeout(8000)
  await fresh.goto(origin)
  const fill=(name,value)=>fresh.locator('input[name="'+name+'"]').fill(value)
  const signIn=()=>fresh.getByRole('button',{name:'Войти',exact:true}).click()
  await fill('username',credentials.login.toUpperCase())
  await fill('current-password',credentials.password)
  await signIn()
  await fresh.locator('input[name=otp]').waitFor()
  assert.equal(sql(failures),'29')
  await fill('otp',used)
  await signIn()
  await fresh.getByRole('alert').filter({hasText:'Пароль сброшен'}).waitFor()
  assert.ok(await fresh.evaluate(()=>document.documentElement.scrollWidth<=innerWidth))
  assert.ok(!await fresh.locator('input[name="current-password"]').inputValue())
  await signedOut(fresh)
  await fresh.close()
  assert.equal(sql(unchanged),'2|10|t|1')
  await post('/api/signIn',{...credentials,otp:unused},401)
  await post('/api/reauthenticate',{...current,appOnly:false,otp:unused},403,session)
  await page.reload()
  await page.getByRole('dialog',{name:'Одноразовые коды'}).getByRole('button',{name:'Закрыть',exact:true}).click()
  await page.getByRole('button',{name:'Настройки',exact:true}).click()
  await page.getByRole('alert').filter({hasText:'Пароль сброшен'}).waitFor()
  assert.equal(sql(unchanged),'2|10|t|1')
  const reset=(password,confirm=password,login='OWNER',ok=true)=>{
    const out=run('bin/drengi',['server','reset-password',login],ok,password+'\n'+confirm+'\n')
    assert.ok(!out.includes(password))
    if(ok)assert.match(out,/Пароль изменён/)
  }
  reject('reset-password')
  reject('reset-password','owner','unexpected')
  reset('short','short','owner',false)
  reset(randomUUID(),randomUUID(),'owner',false)
  const next='  '+randomUUID()+' фраза \\  '
  reset(next,next,'missing',false)
  await post('/api/signIn',{...credentials,password:next,otp:unused},401)
  reset(next)
  assert.equal(sql(unchanged),'2|10|t|1')
  await page.reload()
  const settings=page.getByRole('dialog',{name:'Настройки',exact:true})
  await settings.waitFor()
  assert.equal(await page.getByText(/Пароль сброшен/).count(),0)
  await settings.getByRole('button',{name:'Закрыть',exact:true}).click()
  await settings.waitFor({state:'hidden'})
  await post('/api/signIn',{...credentials,otp:unused},401)
  credentials.password=next
  await post('/api/signIn',credentials,422)
  await post('/api/reauthenticate',{identity,currentPassword:next,appOnly:false,otp:unused},200,session)
  assert.equal(sql(unchanged),'2|9|t|1')
  // The first rejection disables the password before the other request can check a code.
  sql('UPDATE app_users SET otp_failures=29')
  const race=await Promise.all([0,1].map(()=>post('/api/signIn',{...credentials,otp:revoked},[401,422])))
  assert.deepEqual(race.sort(),[401,422])
  assert.equal(sql(unchanged),'2|9|t|1')
  credentials.password=randomUUID()
  reset(credentials.password)
  console.log('OK 30 consecutive second-factor failures, preserved sessions and keys, shell password recovery and concurrent boundary')
}
async function main(){
  const probe=http.createServer()
  await new Promise((resolve,reject)=>probe.once('error',reject).listen(0,'127.0.0.1',resolve))
  port=probe.address().port
  await new Promise(resolve=>probe.close(resolve))
  reject('install','http://'+host)
  reject('install',origin,'70000')
  assert.equal(run('bin/drengi',['version']).trim(),version)
  const initial=code(server('install',origin,String(port)))
  assert.equal(run('docker',[...compose,'exec','-T','app','php','bin/console','--version']).trim(),'Drengi '+version)
  // No currencies or bots are configured yet. Idle workers must exit before Docker forces a kill.
  const workers=['telegram','receipts','rates','debts']
  const ids=run('docker',[...compose,'--profile','prices','ps','-q',...workers]).trim().split('\n')
  assert.equal(ids.length,workers.length)
  run('docker',[...compose,'--profile','prices','stop','--timeout','5',...workers])
  const state='{{.Config.StopSignal}} {{.State.Status}} {{.State.ExitCode}} {{.RestartCount}}'
  assert.deepEqual(run('docker',['inspect','-f',state,...ids]).trim().split('\n'),workers.map(()=>'SIGTERM exited 0 0'))
  env.DRENGI_RATES=env.DRENGI_TELEGRAM='off'
  server('start')
  console.log('OK idle workers stop cleanly on SIGTERM without restarts')
  assert.equal(fs.existsSync(home+'/Drengi.html'),false)
  reject('install','https://other.test')
  assert.equal(sql('SELECT count(*) FROM app_users'),'0')
  await post('/session',{},404)
  await post('/api/session',{},403,{origin:'https://other.test'})
  await post('/api/session',{},403,{host:'other.test'})
  await post('/api/session',{},403,{'X-Forwarded-Proto':'http'})
  await post('/api/v1',{},403,{host:'other.test'})
  await post('/api/v1',{},403,{'X-Forwarded-Proto':'http'})
  const peer={origin:'https://peer.drengi.example.com',action:'read',version:2,scope:'history'}
  const peerHeaders={origin:null,Authorization:'Bearer '+'a'.repeat(64)}
  await post('/api/debt-peer',peer,403,{...peerHeaders,origin})
  await post('/api/debt-peer',peer,403,{...peerHeaders,'X-Forwarded-Proto':'http'})
  await post('/api/debt-peer',peer,401,{origin:null})
  await post('/api/debt-peer',{...peer,version:1},409,peerHeaders)
  await post('/api/debt-peer',peer,410,peerHeaders)
  console.log('OK peer origin, HTTPS, authorization, incompatible protocol and revoked grant')
  for(const path of ['/mcp/family-home','/oauth/register','/oauth/token']){
    await post(path,{},403,{host:'other.test'})
    await post(path,{},403,{'X-Forwarded-Proto':'http'})
  }
  for(let i=0;i<5;i++)await post('/api/setup',{code:'wrong'},403)
  await post('/api/setup',{code:initial},403)
  const expired=code(server('code'))
  sql("UPDATE server_setup SET expires=now()-interval '1 minute'")
  await post('/api/setup',{code:expired},403)
  const valid=code(server('code'))
  await post('/api/setup',{code:expired},403)
  const credentials={login:'owner',password:randomUUID()}
  await post('/api/setup',{...credentials,code:valid,name:'Home',profile:'Test',firstAccount:'Cash',timezone:'invalid'},422)
  await post('/api/setup',{...credentials,code:valid,name:'Home',profile:'Test',firstAccount:'Cash',bookId:'a/b'},422)
  assert.equal(sql('SELECT count(*) FROM books'),'0')
  assert.equal(sql('SELECT count(*) FROM app_users'),'0')
  assert.equal(sql('SELECT count(*) FROM sessions'),'0')
  console.log('OK HTTPS origin, disabled launcher, attempt limit, expiry, rotation, rollback')

  // HTTPS terminates at a test proxy on loopback. No DNS or public server is involved.
  run('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-subj','/CN='+host,'-days','1',
    '-keyout',dir+'/key','-out',dir+'/cert'])
  const proxy=https.createServer({key:fs.readFileSync(dir+'/key'),cert:fs.readFileSync(dir+'/cert')},(req,res)=>{
    const upstream=http.request({hostname:'127.0.0.1',port,path:req.url,method:req.method,
      headers:{...req.headers,'x-forwarded-proto':'https','x-real-ip':'127.0.0.1'}},response=>{
      res.writeHead(response.statusCode,response.headers)
      response.pipe(res)
    })
    upstream.on('error',()=>res.writeHead(502).end())
    req.pipe(upstream)
  })
  await new Promise(resolve=>proxy.listen(0,'127.0.0.1',resolve))
  let browser
  try{
    browser=await chromium.launch({channel:'chrome',args:['--disable-background-networking','--no-proxy-server',
      '--host-resolver-rules=MAP '+host+' 127.0.0.1:'+proxy.address().port]})
    const page=await browser.newPage({ignoreHTTPSErrors:true,colorScheme:'dark',viewport:{width:375,height:810}})
    page.setDefaultTimeout(8000)
    const checkLayout=async locator=>{
      const size=page.viewportSize()
      for(const width of [320,1280]){
        await page.setViewportSize({width,height:800})
        const themes=await locator.evaluate(el=>{
          const root=document.documentElement,previous=root.dataset.theme
          try{
            return ['dark','light'].map(theme=>{
              root.dataset.theme=theme
              if(el.matches('table') && el.tHead.offsetWidth<el.clientWidth-1)return false
              return [root,el.closest('dialog,.panel'),el].every(node=>node.scrollWidth<=node.clientWidth+1)
                && getComputedStyle(el).colorScheme
            })
          }finally{root.dataset.theme=previous}
        })
        assert.deepEqual(themes,['dark','light'])
      }
      await page.setViewportSize(size)
    }
    const input=(name,value)=>page.locator('input[name="'+name+'"]').fill(value)
    const click=name=>page.getByRole('button',{name,exact:true}).last().click()
    const pick=async(label,text)=>{
      await page.locator('button[aria-label^="'+label+' ·"]').click()
      await page.getByRole('combobox').fill(text)
      await page.keyboard.press('Enter')
    }
    await page.goto(origin)
    const client=await page.context().newCDPSession(page)
    const manifest=await client.send('Page.getAppManifest')
    assert.deepEqual(manifest.errors,[])
    const {display,start_url,scope,id,icons}=JSON.parse(manifest.data)
    assert.deepEqual([display,start_url,scope,id],['standalone','/','/','/'])
    assert.ok(icons.some(icon=>icon.purpose==='maskable'))
    const sizes=await page.evaluate(({url,icons})=>Promise.all(icons.map(async icon=>{
      const img=new Image()
      img.src=new URL(icon.src,url)
      await img.decode()
      return img.naturalWidth+'x'+img.naturalHeight
    })),{url:manifest.url,icons})
    assert.deepEqual(sizes,icons.map(icon=>icon.sizes))
    assert.ok(sizes.includes('192x192')&&sizes.includes('512x512'))
    console.log('OK standalone manifest and application icons from the server bundle')
    await input('code',valid)
    assert.equal(await page.locator('#setup-code').getAttribute('autocomplete'),'off')
    assert.equal(await page.locator('#auth-setup [autocomplete=new-password]').getAttribute('passwordrules'),'minlength: 15; maxlength: 256;')
    await input('username',credentials.login)
    await input('new-password',credentials.password)
    await click('Настроить бюджет')
    await input('budget','Семья')
    await input('bookId','family-home')
    await input('profile','Автор')
    await input('firstAccount','Кошелёк')
    await pick('Основная валюта','USD')
    await pick('Часовой пояс','Берлин')
    await click('Назад')
    await click('Светлая тема')
    await click('Настроить бюджет')
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth))
    const setup=page.waitForResponse(r=>r.url()===origin+'/api/setup')
    await click('Создать и открыть')
    assert.equal((await setup).status(),200)
    const opened=page.getByRole('button',{name:'Мои бюджеты · Семья',exact:true})
    await opened.waitFor()
    await click('Настроить 2FA')
    await page.getByRole('dialog',{name:'Одноразовые коды'}).getByRole('button',{name:'Показать QR-код'}).waitFor()
    await page.keyboard.press('Escape')
    assert.equal(await page.getByRole('button',{name:'Настроить 2FA'}).count(),0)
    assert.equal(new URL(page.url()).searchParams.get('book'),'family-home')
    assert.equal(await page.locator('.composer .picker[aria-label^="Счёт ·"]').innerText(),'Кошелёк')
    assert.ok((await page.locator('.local-info').textContent()).includes(' · '+version))
    const cookie=(await page.context().cookies()).find(c=>c.name==='__Host-drengi_session')
    assert.ok(cookie?.secure && cookie.httpOnly && cookie.path==='/' && cookie.sameSite==='Strict')
    const verify="SELECT u.login,u.theme,o.name,m.timezone,m.admin,a.code,c.name FROM server_setup s JOIN app_users u ON u.id=s.owner_id JOIN book_members m ON m.user_id=u.id JOIN objects o ON o.book=m.book AND o.id=m.member JOIN assets a ON a.book=m.book AND a.main JOIN objects c ON c.book=m.book AND c.kind='account' AND c.position=1 WHERE s.digest IS NULL AND NOT u.launcher"
    assert.equal(await page.locator('html').getAttribute('data-theme'),'light')
    const expected='owner||Автор|Europe/Berlin|t|USD|Кошелёк'
    assert.equal(sql(verify),expected)
    assert.equal(sql("SELECT count(*) FROM objects WHERE kind='account' AND icon IS NOT NULL"),'5')
    const changePassword=origin+'/.well-known/change-password'
    const passwordDialog=page.getByRole('dialog',{name:'Логин и пароль'})
    const redirect=await page.goto(changePassword+'?next=https://other.test/')
    const first=await redirect.request().redirectedFrom().response()
    assert.equal(first.status(),302)
    assert.equal(first.headers().location,'/#change-password')
    await passwordDialog.locator('[autocomplete=new-password]').waitFor()
    assert.equal(await page.locator('.offer').count(),0)
    assert.equal(await passwordDialog.locator('[autocomplete=new-password]').getAttribute('passwordrules'),'minlength: 15; maxlength: 256;')
    assert.equal(await passwordDialog.locator('[autocomplete=current-password]').getAttribute('passwordrules'),null)
    assert.match(new URL(page.url()).hash,/[?&]settings=account(&|$)/)
    assert.equal(await page.evaluate(async()=>(
      await fetch('/.well-known/resource-that-should-not-exist-whose-status-code-should-not-be-200-ok')
    ).status),404)
    await page.keyboard.press('Escape')
    await click('Настройки')
    await click('API и MCP')
    const endpoint=origin+'/api/v1/budgets/family-home'
    await page.getByText(endpoint,{exact:true}).waitFor()
    await page.getByText(origin+'/mcp/family-home',{exact:true}).waitFor()
    await click('Создать ключ')
    await input('keyName','Проверка HTTPS')
    await page.getByRole('radio',{name:/Весь учёт/}).check()
    await page.getByRole('checkbox',{name:'Создавать операции'}).check()
    await page.getByRole('checkbox',{name:'Редактировать операции'}).check()
    await page.getByRole('checkbox',{name:'Добавлять элементы справочников'}).check()
    await page.getByRole('checkbox',{name:'Редактировать элементы справочников'}).check()
    await page.getByRole('checkbox',{name:'Удалять элементы справочников'}).check()
    assert.ok(await page.evaluate(()=>[...document.querySelectorAll('dialog[open]')].every(el=>el.scrollWidth<=el.clientWidth+1)))
    await click('Создать ключ')
    await input('current-password',credentials.password)
    await click('Подтвердить вход')
    await page.getByRole('heading',{name:'Ключ создан'}).waitFor()
    const result=await page.evaluate(async ()=>{
      const token=document.querySelector('code.api-value').textContent
      const options={credentials:'omit',redirect:'error',headers:{Authorization:'Bearer '+token}}
      const mcp='/mcp/family-home'
      const challenge=await fetch(mcp,{method:'POST'})
      const metadata=location.origin+'/.well-known/oauth-protected-resource'+mcp
      if(challenge.status!==401||!challenge.headers.get('www-authenticate')?.includes(metadata))throw new Error('Missing OAuth challenge')
      const resource=await (await fetch(metadata)).json()
      const server=await (await fetch('/.well-known/oauth-authorization-server')).json()
      if(resource.resource!==location.origin+mcp||resource.authorization_servers[0]!==location.origin||
        server.issuer!==location.origin||server.token_endpoint!==location.origin+'/oauth/token')throw new Error('Unexpected OAuth origin')
      const list=await fetch(mcp,{...options,method:'POST',headers:{...options.headers,'Content-Type':'application/json',
        Accept:'application/json, text/event-stream','MCP-Protocol-Version':'2025-11-25'},
        body:JSON.stringify({jsonrpc:'2.0',id:1,method:'tools/list'})})
      if(!(await list.json()).result.tools.some(t=>t.name==='create_catalog_item'))throw new Error('Missing MCP catalog tool')
      const root=await (await fetch('/api/v1/',options)).json()
      const spec=await (await fetch(root.links.openapi,{credentials:'omit'})).json()
      if(new URL(root.links.budget).origin!==location.origin)throw new Error('Unexpected API origin')
      const data=await (await fetch(root.links.budget,options)).json()
      async function change({method,href,ifMatch},payload,status){
        if(new URL(href).origin!==location.origin)throw new Error('Unexpected write origin')
        const response=await fetch(href,{...options,method,body:JSON.stringify(payload),
          headers:{...options.headers,'Idempotency-Key':crypto.randomUUID(),
            ...(ifMatch?{'If-Match':ifMatch}:{'Content-Type':'application/json'})}})
        if(response.status!==status)throw new Error(method+' returned '+response.status)
        const receipt=await response.json()
        if(method==='DELETE')return receipt.action
        const url=receipt.links.resource||receipt.links.transaction||receipt.links.target
        if(new URL(url).origin!==location.origin)throw new Error('Unexpected resource origin')
        const res=await fetch(url,options), item=await res.json()
        if(item.actions?.delete&&item.actions.delete.ifMatch!==res.headers.get('etag'))throw new Error('Missing ETag')
        return item
      }
      const tag=await change(data.actions.createTag,{name:'Проверка'},201)
      const renamed=await change(tag.actions.update,{expectedVersion:tag.version,name:'Поездка'},200)
      // Two different instants with the same wall time in Berlin.
      const tx=await change(data.actions.createTransaction,{timezone:'Europe/Berlin',lines:[{type:'income',assetId:'usd',
        tagIds:[tag.id],accountId:'cash',amount:'1.20',occurredAt:'2025-10-26T02:30:00+02:00'}]},201)
      if(!tx.lines[0].sourceId)throw new Error('Missing default source')
      const updated=await change(tx.actions.update,{expectedVersion:tx.version,timezone:'Europe/Berlin',
        lines:[{id:tx.lines[0].id,occurredAt:'2025-10-26T02:30:00+01:00'}]},200)
      const unused=await change(data.actions.createTag,{name:'Свободный'},201)
      const deleted=await change(unused.actions.delete,undefined,200)
      const target=await change(data.actions.createTag,{name:'Отпуск'},201)
      const preview=new URL(renamed.links.mergePreview)
      if(preview.origin!==location.origin)throw new Error('Unexpected preview origin')
      preview.searchParams.set('targetId',target.id)
      const plan=await (await fetch(preview,options)).json()
      const kept=await change(plan.actions.merge,{targetId:target.id,previewToken:plan.previewToken},200)
      const moved=await (await fetch(tx.links.self,options)).json()
      return [root.links.budget,root.role,root.key.scope,data.id,data.name,data.member.name,data.key.name,data.timezone,
        renamed.name,updated.lines[0].tagIds[0]===tag.id,tx.lines[0].occurredAt,updated.lines[0].occurredAt,
        updated.lines[0].minor,Object.keys(updated.actions),deleted,kept.name,moved.lines[0].tagIds[0]===target.id,spec]
    })
    assert.deepEqual(result,[endpoint,'admin','ledger','family-home','Семья','Автор','Проверка HTTPS','Europe/Berlin',
      'Поездка',true,'2025-10-26T00:30:00Z','2025-10-26T01:30:00Z','120',['update'],'delete','Отпуск',true,
      JSON.parse(fs.readFileSync('contracts/openapi.json','utf8'))])
    await click('Готово')
    await page.getByText('Проверка HTTPS',{exact:true}).waitFor()
    await page.getByRole('region',{name:'API и MCP'}).locator('time').waitFor()
    await page.keyboard.press('Escape')
    console.log('OK HTTPS discovery, bundled OpenAPI, Bearer writes and DST without cookies or redirects')
    await post('/api/setup',{code:valid},410)
    reject('code')
    // Exercise Apple markup without handing a real secret to the OS or touching the host clipboard.
    await page.evaluate(()=>{
      Object.defineProperty(navigator,'userAgent',{value:'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)',configurable:true})
      Object.defineProperty(navigator,'clipboard',{value:{writeText:async text=>{
        if(text!==document.querySelector('details.manual code').textContent)throw Error('Incorrect setup key')
      }},configurable:true})
    })
    await click('Настройки')
    await click('Одноразовые коды')
    const provision=async()=>{
      await input('current-password',credentials.password)
      await click('Показать QR-код')
      assert.ok(await page.locator('img.qr').evaluate(async img=>{
        await img.decode()
        return img.src.startsWith('data:image/png;base64,') && img.naturalWidth>=440 && img.width>=220 && img.height===img.width
      }),'QR must be large enough to scan')
      await page.getByText('Ввести ключ вручную').click()
      return page.locator('details.manual code').innerText()
    }
    const expiredKey=await provision()
    assert.ok(await page.locator('a[href^="apple-otpauth:"]').evaluate((a,login)=>{
      const url=new URL(a.href)
      return url.host==='totp' && decodeURIComponent(url.pathname)==='/'+location.hostname+':'+login &&
        url.searchParams.get('issuer')===location.hostname &&
        url.searchParams.get('secret')===document.querySelector('details.manual code').textContent
    },credentials.login))
    await click('Скопировать ключ')
    await page.getByText('Ключ скопирован',{exact:true}).waitFor()
    await page.evaluate(()=>{
      navigator.clipboard.writeText=async()=>{throw new DOMException('Denied','NotAllowedError')}
      document.querySelector('details.manual').open=false
    })
    await click('Скопировать ключ')
    await page.getByText('Скопируй выделенный ключ вручную.').waitFor()
    assert.ok(await page.evaluate(()=>getSelection().toString()===document.querySelector('details.manual code').textContent))
    await page.evaluate(()=>{delete navigator.userAgent;delete navigator.clipboard})
    assert.equal(sql('SELECT otp_secret IS NULL FROM app_users'),'t')
    sql("UPDATE sessions SET otp_until=now()-interval '1 minute'")
    await input('otp',totp(expiredKey))
    await click('Подключить коды')
    await page.getByRole('alert').filter({hasText:'истекло'}).waitFor()
    const secret=await provision()
    assert.ok(secret!==expiredKey)
    await input('otp',totp(secret))
    await click('Подключить коды')
    await page.getByText('Одноразовые коды подключены',{exact:true}).waitFor()
    const recoveryList=page.getByRole('region',{name:'Резервные коды'}).locator('code')
    const readCodes=async()=>{
      const codes=(await recoveryList.textContent()).split('\n')
      assert.equal(codes.length,10)
      assert.equal(new Set(codes).size,10)
      assert.ok(codes.every(code=>/^[A-HJ-NP-Z2-9]{6}(-[A-HJ-NP-Z2-9]{6}){3}$/.test(code)))
      const stored=sql('SELECT otp_recovery FROM app_users')
      assert.ok(!codes.some(code=>stored.includes(code.replaceAll('-',''))))
      assert.equal(stored.match(/[a-f0-9]{64}/g)?.length,10)
      return codes
    }
    const original=await readCodes()
    const saving=page.waitForEvent('download')
    await click('Скачать .txt')
    const download=await saving
    assert.equal(download.suggestedFilename(),'Drengi-recovery-codes.txt')
    assert.ok(fs.readFileSync(await download.path(),'utf8').trim()===original.join('\n'))
    await download.delete()
    assert.equal(await page.locator('img.qr,details.manual,a[href^="apple-otpauth:"]').count(),0)
    assert.ok(!await page.evaluate(key=>JSON.stringify([localStorage,sessionStorage,location.href]).includes(key),secret))
    assert.equal(sql('SELECT otp_draft IS NULL AND otp_until IS NULL FROM sessions'),'t')
    assert.ok(!sql('SELECT otp_secret FROM app_users').includes(secret))
    await page.keyboard.press('Escape')
    await click('Закрыть доступ')
    await click('Закрыть доступ')
    await page.getByRole('heading',{name:'Вход в Дреньги'}).waitFor()
    await page.getByRole('link',{name:'Подробнее о Дреньгах'}).waitFor()
    await checkLayout(page.getByRole('heading',{name:'Что это?'}))
    await signedOut(page)
    console.log('OK first login, settings, Secure cookie, single owner and sign out')
    await post('/api/passkeyStart',{intent:'login'},200)
    assert.ok(Number(sql('SELECT count(*) FROM passkey_attempts'))>0)
    server('stop')
    server('install',origin)
    fs.writeFileSync(home+'/server.updating','')
    reject('start')
    reject('install',origin)
    reject('reset-password','owner')
    reject('reset-passkeys',randomUUID())
    server('update')
    await page.goto(changePassword)
    await page.locator('input[name=username]').waitFor()
    assert.equal(await passwordDialog.count(),0)
    await input('username',credentials.login)
    await input('current-password',credentials.password)
    await click('Войти')
    await page.locator('input[name="otp"]').waitFor()
    assert.equal(await page.locator('#auth-signIn [type=hidden][autocomplete=username]').inputValue(),credentials.login)
    assert.equal(await page.locator('#auth-signIn [autocomplete=one-time-code]').count(),1)
    await click('Использовать резервный код')
    assert.equal(await page.locator('[autocomplete=one-time-code]').count(),0)
    await page.locator('[name=recovery-code][autocomplete=off][data-1p-ignore]').waitFor()
    await click('Ввести код из приложения')
    await page.locator('[autocomplete=one-time-code]:not([data-1p-ignore])').waitFor()
    await signedOut(page)
    sql('UPDATE app_users SET otp_failures=29')
    const used=totp(secret,1)
    await input('otp',used)
    await click('Войти')
    await passwordDialog.locator('[autocomplete=current-password]').waitFor()
    assert.equal(await passwordDialog.locator('[autocomplete=username]').inputValue(),credentials.login)
    await page.keyboard.press('Escape')
    await opened.waitFor()
    console.log('OK change-password link before and after password + OTP sign-in')
    assert.equal(sql(failures),'0')
    const recent="SELECT verified_by FROM sessions WHERE verified_until-clock_timestamp() BETWEEN interval '9 minutes 30 seconds' AND interval '10 minutes'"
    assert.equal(sql(recent),'app')
    const until='SELECT verified_until FROM sessions'
    const deadline=sql(until)
    await click('Настройки')
    const stats=page.waitForResponse(r=>r.url()===origin+'/api/installationStats')
    await click('Сведения об установке')
    const totals=await (await stats).json()
    assert.equal(totals.users,1)
    assert.equal(totals.protectedUsers,1)
    assert.equal(totals.books,1)
    assert.equal(totals.registration,'invite')
    assert.equal(totals.newUsersDay,1)
    assert.equal(totals.newBooksWeek,1)
    assert.equal(totals.activeBooksDay,1)
    assert.equal(totals.startedBooksWeek,1)
    assert.equal(totals.importsDay,0)
    assert.ok(totals.remainingMs>0 && totals.remainingMs<=600000)
    await page.getByText('Размер базы',{exact:true}).waitFor()
    const activity=page.getByRole('table',{name:'Активность на установке'})
    await checkLayout(activity)
    assert.deepEqual(await activity.locator('tbody td').allTextContents(),['1','1','1','1','1','1','1','1','0','0'])
    await page.getByText('Регистрация · Только по приглашениям').waitFor()
    const refresh=page.waitForResponse(r=>r.url()===origin+'/api/installationStats')
    await click('Обновить')
    assert.equal((await refresh).status(),200)
    assert.ok(await page.locator('dialog[open]').evaluate(el=>el.scrollWidth<=el.clientWidth+1))
    await click('Пользователи')
    await page.getByRole('radio',{name:'Только по приглашениям'}).waitFor()
    await page.keyboard.press('Escape')
    assert.equal(sql(until),deadline)
    console.log('OK server owner, fresh TOTP login opens installation totals without extending the deadline')
    assert.equal(sql(verify),expected)
    const [file]=fs.readdirSync(home+'/backups').filter(f=>f.endsWith('.tar'))
    const archive=home+'/backups/'+file
    assert.equal(fs.statSync(archive).mode&0o077,0)
    // bin/drengi sets umask 077. Preserve the Compose secrets' modes inside the private directory.
    assert.equal(fs.statSync(dir).mode&0o077,0)
    run('tar',['-xpf',archive,'-C',dir])
    for(const key of ['login','init','server']){
      assert.ok(fs.readFileSync(dir+'/'+key).equals(fs.readFileSync(home+'/'+key)))
      assert.equal(fs.statSync(dir+'/'+key).mode&0o777,fs.statSync(home+'/'+key).mode&0o777)
    }
    run('docker',[...postgres,'createdb','restore_test'])
    run('docker',[...postgres,'pg_restore','--exit-on-error','-d','restore_test'],true,fs.readFileSync(dir+'/ledger.dump'))
    assert.equal(sql(verify,'restore_test'),expected)
    assert.equal(sql("SELECT resolve_book('family-home')=book FROM books",'restore_test'),'t')
    const saved="SELECT count(*) FROM history h JOIN api_keys k ON h.api_key_id=k.id WHERE k.writes=ARRAY['create','update'] AND k.catalog_writes=ARRAY['create','update','delete']"
    assert.equal(sql(saved),'9')
    assert.equal(sql(saved,'restore_test'),'9')
    assert.equal(sql('SELECT count(*) FROM sessions','restore_test'),'0')
    assert.equal(sql('SELECT count(*) FROM passkey_attempts','restore_test'),'0')
    assert.equal(sql('SELECT otp_secret IS NOT NULL AND otp_step IS NOT NULL FROM app_users','restore_test'),'t')
    const remaining='SELECT cardinality(otp_recovery) FROM app_users'
    assert.equal(sql(remaining,'restore_test'),'10')
    const restored=run('env',['DRENGI_HOME='+dir,'DRENGI_IMAGE='+image,'docker',
      ...compose,'run','-T','--rm','--no-deps','--user','999:999','-e','DRENGI_ORIGIN='+origin,'-e','DRENGI_DATABASE=restore_test',
      'app','php','bin/console','server','check'])
    assert.match(restored,/Владелец настроен/)
    console.log('OK repeat install, update, password login and pg_restore')
    for(let i=0;i<10;i++)await post('/api/signIn',{...credentials,otp:used},422)
    await post('/api/signIn',{...credentials,otp:used},429)
    assert.equal(sql(failures),'10')
    expireLimits()
    await click('Настройки')
    await click('Одноразовые коды')
    await page.getByText('Осталось 10 из 10').waitFor()
    assert.equal(await recoveryList.count(),0)
    await click('Заменить резервные коды')
    await click('Создать новые коды')
    await page.getByText('Новый набор готов').waitFor()
    const replacement=await readCodes()
    assert.ok(replacement.every(code=>!original.includes(code)))
    assert.equal(sql(until),deadline)
    await click('Готово')
    await click('Одноразовые коды')
    await click('Заменить резервные коды')
    // Let the confirmation expire while the form is open. The browser does not decide the deadline.
    sql("UPDATE sessions SET verified_until=clock_timestamp()-interval '1 second'")
    const previous=(await page.context().cookies()).find(c=>c.name==='__Host-drengi_session')
    await click('Создать новые коды')
    await page.getByRole('dialog',{name:'Обновление авторизации'}).waitFor()
    assert.ok(await page.evaluate(()=>[...document.querySelectorAll('dialog[open]')].every(el=>el.scrollWidth<=el.clientWidth+1)))
    await input('current-password','wrong')
    await click('Использовать резервный код')
    await input('recovery-code',replacement[0])
    await click('Подтвердить вход')
    await page.getByRole('alert').filter({hasText:'Неверный текущий пароль'}).waitFor()
    assert.equal(sql(recent),'')
    assert.equal(sql(remaining),'10')
    await input('current-password',credentials.password)
    await input('recovery-code',replacement[0])
    await click('Подтвердить вход')
    await page.getByText('Новый набор готов').waitFor()
    assert.equal(sql(recent),'recovery')
    assert.equal(sql(failures),'0')
    const rotated=(await page.context().cookies()).find(c=>c.name==='__Host-drengi_session')
    assert.ok(rotated?.value && rotated.value!==previous.value)
    await post('/api/otpRegenerate',{identity:sql('SELECT id FROM app_users')},401,{Cookie:previous.name+'='+previous.value})
    console.log('OK fixed 10-minute session verification, expiry during confirmation, reauthentication and cookie rotation')
    const fresh=await readCodes()
    assert.ok(fresh.every(code=>!replacement.includes(code)))
    await post('/api/signIn',{...credentials,otp:replacement[1]},422)
    await post('/api/signIn',{...credentials,otp:original[1]},422)
    await post('/api/signIn',{...credentials,password:'wrong',otp:fresh[0]},401)
    assert.equal(sql(remaining),'10')
    const loginWithBackup=async code=>{
      await page.keyboard.press('Escape')
      await click('Закрыть доступ')
      await click('Закрыть доступ')
      await input('username',credentials.login)
      await input('current-password',credentials.password)
      await click('Войти')
      await click('Использовать резервный код')
      await input('recovery-code',code)
      // Sign-in verifies the code, then the reloaded page fetches the session and catalog.
      const [signedIn]=await Promise.all([page.waitForResponse(origin+'/api/signIn'),click('Войти')])
      assert.equal(signedIn.status(),200)
      await opened.waitFor()
      await click('Настройки')
      await click('Одноразовые коды')
    }
    await click('Готово')
    await loginWithBackup(fresh[0].toLowerCase().replaceAll('-',' '))
    assert.equal(sql(recent),'recovery')
    await page.getByText('Осталось 9 из 10').waitFor()
    await post('/api/signIn',{...credentials,otp:fresh[0]},422)
    const race=await Promise.all([0,1].map(()=>post('/api/signIn',{...credentials,otp:fresh[1]},[200,422])))
    assert.deepEqual(race.sort(),[200,422])
    assert.equal(sql(remaining),'8')
    // Keep just the next unused code. Losing the phone must not require a second code to get a new set.
    sql('UPDATE app_users SET otp_recovery=otp_recovery[1:1]')
    await loginWithBackup(fresh[2])
    await page.getByText('Осталось 0 из 10').waitFor()
    await click('Создать резервные коды')
    await click('Создать новые коды')
    await page.getByText('Новый набор готов').waitFor()
    const latest=await readCodes()
    assert.ok(latest.every(code=>!fresh.includes(code)))
    assert.equal(sql(remaining),'10')
    console.log('OK login with last recovery code permits immediate replacement without a phone')
    console.log('OK recovery code download, rotation, invalidation, login, single use and concurrent redemption')
    await passwordReset(browser,page,credentials,used,original[0],latest[0])
    reject('reset-2fa')
    reject('reset-2fa','missing')
    assert.equal(sql('SELECT count(*) FROM sessions'),'2')
    assert.match(server('reset-2fa','OWNER'),/Все сеансы аккаунта завершены/)
    assert.equal(sql('SELECT count(*) FROM sessions'),'0')
    assert.equal(sql(remaining),'0')
    assert.equal(sql('SELECT otp_secret IS NULL AND otp_step IS NULL FROM app_users'),'t')
    await page.reload()
    await input('username',credentials.login)
    await input('current-password',credentials.password)
    await click('Войти')
    await opened.waitFor()
    console.log('OK HTTPS TOTP enrollment, expiry, login, restored factor, attempt limit and shell reset')
    sql(`INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
      SELECT book,'sample',now(),now(),'UTC','expense','cash','food','usd',-100,'','{}','me'
      FROM books CROSS JOIN generate_series(1,21)`)
    const accept=page.getByRole('checkbox',{name:/со всеми данными/})
    await click('Настройки')
    assert.equal(await page.getByText('Сведения об установке',{exact:true}).count(),0)
    await click('Свойства бюджета')
    await click('Удалить бюджет')
    await input('current-password',credentials.password)
    await click('Подтвердить вход')
    await accept.check()
    assert.equal(sql(recent),'password')
    sql("UPDATE sessions SET verified_until=clock_timestamp()-interval '1 second'")
    await click('Удалить навсегда')
    await input('current-password',credentials.password)
    await click('Подтвердить вход')
    await accept.waitFor()
    assert.ok(!await accept.isChecked())
    assert.equal(sql(verify),expected)
    await click('Отмена')
    await click('Назад к настройкам')
    await page.getByRole('button',{name:/Настроить двухфакторную защиту/}).click()
    const newSecret=await provision()
    await input('otp',totp(newSecret))
    await click('Подключить коды')
    await click('Готово')
    await click('Свойства бюджета')
    await click('Удалить бюджет')
    await page.locator('input[name=otp]').waitFor()
    assert.equal(await page.getByText('Использовать резервный код').count(),0)
    await click('Отмена')
    await click('Назад к настройкам')
    await click('Сведения об установке')
    await page.getByRole('dialog',{name:'Обновление авторизации'}).waitFor()
    assert.equal(await page.getByText('Использовать резервный код').count(),0)
    await input('current-password',credentials.password)
    await input('otp',totp(newSecret,1))
    await click('Подтвердить вход')
    await page.getByText('Пользователи с 2FA').waitFor()
    assert.equal(sql(recent),'app')
    await click('Назад к настройкам')
    const oldBook=sql('SELECT book FROM books')
    await click('Свойства бюджета')
    await click('Удалить бюджет')
    await accept.check()
    await click('Удалить навсегда')
    await page.getByRole('heading',{name:'Мои бюджеты'}).waitFor()
    for(const table of ['books','entries','history','api_keys','book_addresses','book_members'])
      assert.equal(sql('SELECT count(*) FROM '+table),'0',table)
    assert.equal(sql("SELECT count(*) FROM server_setup s JOIN app_users u ON u.id=s.owner_id WHERE u.otp_secret IS NOT NULL AND u.login='owner'"),'1')
    assert.equal(sql(recent),'app')
    await click('Создать бюджет')
    await input('budget','Семья')
    await input('bookId','family-home')
    await input('nickname','Автор')
    await click('Создать и открыть')
    await opened.waitFor()
    assert.notEqual(sql('SELECT book FROM books'),oldBook)
    assert.equal(sql('SELECT count(*) FROM entries'),'0')
    console.log('OK deletion confirmation expires, fresh app verification works, owner can start again after last budget')
    await click('Настройки')
    const php=source=>run('docker',[...compose,'exec','-T','app','php'],true,source)
    expireLimits()
    const checkThemes=async (pg,selector='form')=>{
      const modes=await pg.evaluate(selector=>{
        const root=document.documentElement,previous=root.dataset.theme
        try{
          return ['dark','light'].map(theme=>{
            root.dataset.theme=theme
            const form=[...document.querySelectorAll('dialog[open]')].at(-1)?.querySelector(selector)
            const fits=el=>el.scrollWidth<=el.clientWidth+1
            return form && fits(root) && fits(form.closest('dialog')) && fits(form) && getComputedStyle(form).colorScheme
          })
        }finally{root.dataset.theme=previous}
      },selector)
      assert.deepEqual(modes,['dark','light'])
    }
    await require('./telegram-login.cjs')({browser,page,origin,sql,php,click,checkThemes,server,reject})
    console.log('OK registration policy, passwordless Telegram invitations, TOTP and password recovery')
    sql("UPDATE installation_telegram SET box=NULL,login_box=NULL,chat_box=NULL,chat_name=NULL,bot_id=NULL,registration='invite',version=gen_random_uuid()")
    await require('./telegram.cjs')({page,origin,sql,click,input,checkThemes})
    console.log('OK installation access after password and TOTP, Telegram setup and automatic lock')
    await require('./passkeys.cjs')({browser,origin,sql,reject,run})
  }finally{
    await browser?.close()
    proxy.close()
  }
}
main().finally(()=>{
  run('docker',[...compose,'--profile','prices','down','-v'])
  if(spawnSync('docker',['image','inspect',image]).status===0)
    run('docker',['image','rm',image])
  fs.rmSync(dir,{recursive:true})
}).catch(e=>{console.error(e);process.exitCode=1})
