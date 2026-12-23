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
const env={...process.env,XDG_DATA_HOME:dir,DRENGI_INSTANCE:instance,DRENGI_RATES:'off',DRENGI_HOME:home}
const host='drengi.test', origin='https://'+host
const port=43191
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
    const req=http.request({hostname:'127.0.0.1',port,path,method:'POST',headers:{
      host,origin,'X-Forwarded-Proto':'https','X-Drengi':'1','Content-Type':'application/json',...headers
    }},res=>{
      res.resume()
      if(![status].flat().includes(res.statusCode))reject(new Error(path+' expected '+status+', got '+res.statusCode))
      else resolve(res.statusCode)
    })
    req.on('error',reject)
    req.end(JSON.stringify(data))
  })
}
async function main(){
  reject('install','http://'+host)
  reject('install',origin,'70000')
  assert.equal(run('bin/drengi',['version']).trim(),version)
  const initial=code(server('install',origin,String(port)))
  assert.equal(run('docker',[...compose,'exec','-T','app','php','bin/console','--version']).trim(),'Drengi '+version)
  assert.equal(fs.existsSync(home+'/Drengi.html'),false)
  reject('install','https://other.test')
  assert.equal(sql('SELECT count(*) FROM app_users'),'0')
  await post('/session',{},404)
  await post('/api/session',{},403,{origin:'https://other.test'})
  await post('/api/session',{},403,{host:'other.test'})
  await post('/api/session',{},403,{'X-Forwarded-Proto':'http'})
  await post('/api/v1',{},403,{host:'other.test'})
  await post('/api/v1',{},403,{'X-Forwarded-Proto':'http'})
  for(let i=0;i<5;i++)await post('/api/setup',{code:'wrong'},403)
  await post('/api/setup',{code:initial},403)
  const expired=code(server('code'))
  sql("UPDATE server_setup SET expires=now()-interval '1 minute'")
  await post('/api/setup',{code:expired},403)
  const valid=code(server('code'))
  await post('/api/setup',{code:expired},403)
  const credentials={login:'owner',password:randomUUID()}
  await post('/api/setup',{...credentials,code:valid,name:'Home',profile:'Test',firstAccount:'Cash',timezone:'invalid'},422)
  await post('/api/setup',{...credentials,code:valid,name:'Home',profile:'Test',firstAccount:'Cash',bookLogin:'a/b'},422)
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
    const page=await browser.newPage({ignoreHTTPSErrors:true,viewport:{width:375,height:810}})
    page.setDefaultTimeout(8000)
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
    await input('username',credentials.login)
    await input('new-password',credentials.password)
    await click('Настроить бюджет')
    await input('budget','Семья')
    await input('bookLogin','family-home')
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
    assert.equal(new URL(page.url()).searchParams.get('book'),'family-home')
    assert.ok((await page.locator('.local-info').textContent()).includes(' · '+version))
    const cookie=(await page.context().cookies()).find(c=>c.name==='__Host-drengi_session')
    assert.ok(cookie?.secure && cookie.httpOnly && cookie.path==='/' && cookie.sameSite==='Strict')
    const verify="SELECT u.login,u.theme,o.name,m.timezone,m.admin,a.code,c.name FROM server_setup s JOIN app_users u ON u.id=s.owner_id JOIN book_members m ON m.user_id=u.id JOIN objects o ON o.book=m.book AND o.id=m.member JOIN assets a ON a.book=m.book AND a.main JOIN objects c ON c.book=m.book AND c.kind='account' WHERE s.digest IS NULL AND NOT u.launcher"
    const expected='owner|light|Автор|Europe/Berlin|t|USD|Кошелёк'
    assert.equal(sql(verify),expected)
    await click('Настройки')
    await click('API-ключи')
    await page.getByText('Адреса API',{exact:true}).click()
    const endpoint=origin+'/api/v1/budgets/family-home'
    await page.getByText(endpoint,{exact:true}).waitFor()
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
    await page.getByRole('heading',{name:'Ключ создан'}).waitFor()
    const result=await page.evaluate(async ()=>{
      const token=document.querySelector('code.api-value').textContent
      const options={credentials:'omit',redirect:'error',headers:{Authorization:'Bearer '+token}}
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
      const tx=await change(data.actions.createTransaction,{lines:[{type:'income',sourceId:'income',assetId:'usd',
        tagIds:[tag.id],accountId:'cash',amount:'1.20',occurredAt:'2025-10-26T02:30:00+02:00'}]},201)
      const updated=await change(tx.actions.update,{expectedVersion:tx.version,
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
      return [root.links.budget,root.role,root.key.scope,data.id,data.login,data.name,data.member.name,data.key.name,data.timezone,
        renamed.name,updated.lines[0].tagIds[0]===tag.id,tx.lines[0].occurredAt,updated.lines[0].occurredAt,
        updated.lines[0].minor,Object.keys(updated.actions),deleted,kept.name,moved.lines[0].tagIds[0]===target.id,spec]
    })
    assert.deepEqual(result,[endpoint,'admin','ledger',sql('SELECT book FROM books'),'family-home','Семья','Автор','Проверка HTTPS','Europe/Berlin',
      'Поездка',true,'2025-10-26T00:30:00Z','2025-10-26T01:30:00Z','120',['update'],'delete','Отпуск',true,
      JSON.parse(fs.readFileSync('contracts/openapi.json','utf8'))])
    await click('Готово')
    await page.getByText('Проверка HTTPS',{exact:true}).waitFor()
    await page.getByRole('region',{name:'API-ключи'}).locator('time').waitFor()
    await page.keyboard.press('Escape')
    console.log('OK HTTPS discovery, bundled OpenAPI, Bearer writes and DST without cookies or redirects')
    await post('/api/setup',{code:valid},410)
    reject('code')
    await click('Настройки')
    await click('Одноразовые коды')
    const provision=async()=>{
      await input('current-password',credentials.password)
      await click('Показать QR-код')
      assert.ok(await page.locator('img.qr').evaluate(async img=>{
        await img.decode()
        return img.width>=220 && img.height===img.width
      }),'QR must be large enough to scan')
      await page.getByText('Ввести ключ вручную').click()
      return page.locator('details.manual code').innerText()
    }
    const expiredKey=await provision()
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
    assert.equal(await page.locator('img.qr,details.manual').count(),0)
    assert.equal(sql('SELECT otp_draft IS NULL AND otp_until IS NULL FROM sessions'),'t')
    assert.ok(!sql('SELECT otp_secret FROM app_users').includes(secret))
    await page.keyboard.press('Escape')
    await click('Закрыть доступ')
    await click('Закрыть доступ')
    await page.getByRole('heading',{name:'Вход в Дреньги'}).waitFor()
    assert.equal((await page.context().cookies()).length,0)
    console.log('OK first login, settings, Secure cookie, single owner and sign out')
    server('stop')
    server('install',origin)
    fs.writeFileSync(home+'/server.updating','')
    reject('start')
    reject('install',origin)
    server('update')
    await page.reload()
    await input('username',credentials.login)
    await input('current-password',credentials.password)
    await click('Войти')
    await page.locator('input[name="otp"]').waitFor()
    assert.equal((await page.context().cookies()).length,0)
    const used=totp(secret,1)
    await input('otp',used)
    await click('Войти')
    await opened.waitFor()
    assert.equal(sql(verify),expected)
    const [file]=fs.readdirSync(home+'/backups').filter(f=>f.endsWith('.tar'))
    const archive=home+'/backups/'+file
    assert.equal(fs.statSync(archive).mode&0o077,0)
    run('tar',['-xf',archive,'-C',dir])
    for(const key of ['login','init','server'])assert.ok(fs.readFileSync(dir+'/'+key).equals(fs.readFileSync(home+'/'+key)))
    run('docker',[...postgres,'createdb','restore_test'])
    run('docker',[...postgres,'pg_restore','--exit-on-error','-d','restore_test'],true,fs.readFileSync(dir+'/ledger.dump'))
    assert.equal(sql(verify,'restore_test'),expected)
    assert.equal(sql("SELECT resolve_book('family-home')=book FROM books",'restore_test'),'t')
    const saved="SELECT count(*) FROM history h JOIN api_keys k ON h.api_key_id=k.id WHERE k.writes=ARRAY['create','update'] AND k.catalog_writes=ARRAY['create','update','delete']"
    assert.equal(sql(saved),'9')
    assert.equal(sql(saved,'restore_test'),'9')
    assert.equal(sql('SELECT count(*) FROM sessions','restore_test'),'0')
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
    sql("UPDATE login_limits SET until_at=now()-interval '1 minute'")
    await click('Настройки')
    await click('Одноразовые коды')
    await page.getByText('Осталось 10 из 10').waitFor()
    assert.equal(await recoveryList.count(),0)
    await click('Заменить резервные коды')
    await input('current-password','wrong')
    await click('Использовать резервный код')
    await input('otp',original[0])
    await click('Создать новые коды')
    await page.getByRole('alert').filter({hasText:'Неверный текущий пароль'}).waitFor()
    assert.equal(sql(remaining),'10')
    await input('current-password',credentials.password)
    await input('otp',original[0])
    await click('Создать новые коды')
    await page.getByText('Новый набор готов').waitFor()
    const fresh=await readCodes()
    assert.ok(fresh.every(code=>!original.includes(code)))
    await post('/api/signIn',{...credentials,otp:original[1]},422)
    await post('/api/signIn',{...credentials,password:'wrong',otp:fresh[0]},401)
    assert.equal(sql(remaining),'10')
    await click('Готово')
    await page.keyboard.press('Escape')
    await click('Закрыть доступ')
    await click('Закрыть доступ')
    await input('username',credentials.login)
    await input('current-password',credentials.password)
    await click('Войти')
    await click('Использовать резервный код')
    await input('otp',fresh[0].toLowerCase().replaceAll('-',' '))
    await click('Войти')
    await opened.waitFor()
    await click('Настройки')
    await click('Одноразовые коды')
    await page.getByText('Осталось 9 из 10').waitFor()
    await post('/api/signIn',{...credentials,otp:fresh[0]},422)
    const race=await Promise.all([0,1].map(()=>post('/api/signIn',{...credentials,otp:fresh[1]},[200,422])))
    assert.deepEqual(race.sort(),[200,422])
    assert.equal(sql(remaining),'8')
    console.log('OK recovery code download, rotation, invalidation, login, single use and concurrent redemption')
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
