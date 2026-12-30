const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')

module.exports=async function({browser,origin,sql,reject,run}){
  const page=await browser.newPage({ignoreHTTPSErrors:true,colorScheme:'light',viewport:{width:320,height:740}})
  page.setDefaultTimeout(6000)
  const cdp=await page.context().newCDPSession(page)
  await cdp.send('WebAuthn.enable')
  const options={protocol:'ctap2',ctap2Version:'ctap2_1',transport:'internal',hasResidentKey:true,
    hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true}
  const addDevice=async()=>(await cdp.send('WebAuthn.addVirtualAuthenticator',{options})).authenticatorId
  const device=await addDevice()
  const button=name=>page.getByRole('button',{name,exact:true})
  const click=name=>button(name).click()
  const api=async(action,data={},status=200)=>{
    const result=await page.evaluate(async({action,data})=>{
      const response=await fetch('/api/'+action,{method:'POST',headers:{'X-Drengi':'1','Content-Type':'application/json'},body:JSON.stringify(data)})
      return {status:response.status,body:await response.json()}
    },{action,data})
    assert.equal(result.status,status,action+' '+(result.body.error||''))
    return result.body
  }
  const fits=async()=>{
    for(const width of [320,1280]){
      await page.setViewportSize({width,height:740})
      for(const scheme of ['light','dark']){
        const fits=await page.evaluate(scheme=>{
          const root=document.documentElement
          root.dataset.theme=scheme
          return [root,...document.querySelectorAll('dialog[open]')].every(el=>el.scrollWidth<=el.clientWidth+1)
        },scheme)
        assert.ok(fits,'Overflow in '+scheme+' at '+width)
      }
    }
    await page.setViewportSize({width:320,height:740})
  }
  const finish=async(label)=>{
    const done=page.waitForResponse(r=>r.url()===origin+'/api/passkeyFinish')
    await click(label)
    const response=await done
    assert.equal(response.status(),200,'Failed '+label)
    if(label==='Войти с ключом'||label==='Создать аккаунт и бюджет')await button('Настройки').waitFor()
    return api('session')
  }
  sql("DELETE FROM login_limits; UPDATE installation_telegram SET registration='open',passkeys='signup',version=gen_random_uuid(); UPDATE installation_rights SET create_mode='all'")
  await page.goto(origin)
  await click('Создать аккаунт с ключом')
  await page.locator('#budget-profile').fill('Автор')
  await fits()
  const created=await finish('Создать аккаунт и бюджет')
  const {id:identity}=created.user
  assert.equal(created.user.login,null)
  assert.equal(created.user.passkey,true)
  assert.equal(created.books.length,1)
  await button('Настройки').waitFor()
  await click('Настройки')
  await page.getByRole('button',{name:/Логин и пароль.*Добавить/}).click()
  await page.locator('#username').fill('key-user')
  await page.locator('#new-password').fill(randomUUID())
  await click('Сохранить логин и пароль')
  await button('Подтвердить ключом').waitFor()
  assert.doesNotMatch(await page.getByRole('dialog',{name:'Обновление авторизации'}).innerText(),/Telegram/)
  await click('Отмена')
  await click('Назад к настройкам')
  await click('Ключи доступа')
  await button('Отозвать ключ «Первый ключ»').waitFor()
  const showId=page.getByText('Мой ID Дренег',{exact:true})
  const accountId=page.getByText(identity,{exact:true})
  assert.equal(await accountId.isVisible(),false)
  await showId.click()
  await accountId.waitFor()
  await fits()
  await showId.click()
  await page.context().clearCookies()
  // Chrome's automatic presence simulation also selects the discoverable credential in autofill.
  await page.goto(origin)
  await button('Настройки').waitFor()
  assert.equal((await api('session')).user.id,identity)
  await page.context().clearCookies()
  // Test the explicit chooser independently, as on a browser with no conditional mediation.
  await page.addInitScript(()=>{PublicKeyCredential.isConditionalMediationAvailable=async()=>false})
  await page.goto(origin)
  await button('Войти с ключом').waitFor()
  assert.equal(await page.locator('#username').getAttribute('autocomplete'),'username webauthn')
  // A dismissed chooser leaves the password form and the explicit retry available.
  await page.evaluate(()=>{
    const get=navigator.credentials.get.bind(navigator.credentials)
    navigator.credentials.get=()=>{
      navigator.credentials.get=get
      return Promise.reject(new DOMException('Cancelled','NotAllowedError'))
    }
  })
  await click('Войти с ключом')
  await page.getByText('Не удалось использовать ключ.',{exact:false}).waitFor()
  assert.equal((await api('session')).user,null)
  await page.locator('#auth-signIn').waitFor()
  const login=await finish('Войти с ключом')
  assert.equal(login.user.id,identity)
  const verified="SELECT coalesce(verified_by,'-') FROM sessions WHERE user_id='"+identity+"' AND public_id="
  assert.equal(sql(verified+"'"+login.user.sessionId+"'"),'-')
  await click('Настройки')
  await click('Ключи доступа')
  await click('Отозвать ключ «Первый ключ»')
  await click('Отозвать ключ')
  await button('Подтвердить ключом').waitFor()
  await fits()
  const confirmed=await finish('Подтвердить ключом')
  assert.notEqual(confirmed.user.sessionId,login.user.sessionId)
  assert.equal(sql(verified+"'"+login.user.sessionId+"'"),'')
  assert.equal(sql("SELECT verified_by,extract(epoch FROM verified_until-clock_timestamp()) BETWEEN 590 AND 600 FROM sessions WHERE public_id='"+confirmed.user.sessionId+"'"),'passkey|t')
  await page.getByText('Это последний способ входа.',{exact:false}).waitFor()
  await button('Отмена').click()
  const first=(await api('passkeyList',{identity})).keys[0]
  assert.ok(first.used)
  const deadline=()=>sql("SELECT verified_until FROM sessions WHERE public_id='"+confirmed.user.sessionId+"'")
  const until=deadline()
  // A second authenticator must work independently. The last usable sign-in method cannot be revoked.
  await cdp.send('WebAuthn.removeVirtualAuthenticator',{authenticatorId:device})
  await addDevice()
  await page.locator('[name=passkey-name]').fill('Запасной')
  await finish('Добавить ключ')
  await button('Отозвать ключ «Запасной»').waitFor()
  const highlighted=page.getByRole('region',{name:'Мои ключи'}).locator('.identity.added')
  assert.deepEqual(await highlighted.locator('strong').allTextContents(),['Запасной'])
  assert.equal(await highlighted.evaluate(el=>getComputedStyle(el).outlineStyle),'solid')
  await fits()
  assert.equal(await page.getByText('Ключ добавлен',{exact:true}).count(),0)
  await click('Назад к настройкам')
  await click('Ключи доступа')
  await button('Отозвать ключ «Запасной»').waitFor()
  assert.equal(await highlighted.count(),0)
  assert.equal(until,deadline())
  await click('Отозвать ключ «Первый ключ»')
  await click('Отозвать ключ')
  await page.getByText('Ключ отозван.',{exact:false}).waitFor()
  const after=await api('passkeyList',{identity})
  assert.deepEqual(after.keys.map(k=>k.name),['Запасной'])
  assert.equal(sql("SELECT count(*),count(verified_by) FROM sessions WHERE user_id='"+identity+"'"),'1|0')
  await api('passkeyRevoke',{identity,id:first.id},403)
  const request=async(intent='reauth')=>{
    const data={intent,...(intent==='reauth'?{identity}:{})}
    const options=await api('passkeyStart',data)
    const credential=await page.evaluate(async options=>(await navigator.credentials.get({
      publicKey:PublicKeyCredential.parseRequestOptionsFromJSON(options)})).toJSON(),options)
    return {...data,challenge:options.challenge,credential}
  }
  const replay=await request()
  const tampered=structuredClone(replay)
  tampered.credential.response.signature='AAAA'
  await api('passkeyFinish',tampered,403)
  await api('passkeyFinish',replay,410)
  const expired=await request()
  sql("UPDATE passkey_attempts SET expires=now()-interval '1 second'")
  await api('passkeyFinish',expired,410)
  const stale=await request()
  const proof=await request()
  const session=await api('passkeyFinish',proof)
  await api('passkeyFinish',proof,410)
  await api('passkeyFinish',stale,410)
  sql("UPDATE sessions SET verified_until=now()-interval '1 second' WHERE public_id='"+session.user.sessionId+"'")
  assert.equal((await api('passkeyStart',{identity,intent:'add'},403)).step,'reauth')
  await api('logout',{identity})
  const pending=await request('login')
  sql("UPDATE installation_telegram SET passkeys='off',version=gen_random_uuid()")
  await api('passkeyFinish',pending,403)
  await api('passkeyStart',{intent:'login'},403)
  await page.goto(origin)
  await page.locator('#auth-signIn').waitFor()
  assert.equal(await button('Войти с ключом').count(),0)
  assert.equal(await button('Создать аккаунт с ключом').count(),0)
  sql("UPDATE installation_telegram SET passkeys='login',version=gen_random_uuid()")
  await api('passkeyStart',{intent:'signup'},403)
  assert.equal((await api('passkeyFinish',await request('login'))).user.id,identity)
  // Full account ID only, no resetting an existing login, no password on the command line.
  reject('reset-passkeys',identity)
  reject('reset-passkeys',identity.slice(0,8))
  const password=randomUUID(),account='k'+randomUUID()
  run('bin/drengi',['server','reset-passkeys',identity,'owner'],false,password+'\n'+password+'\n')
  assert.equal((await api('passkeyList',{identity})).keys.length,1)
  run('bin/drengi',['server','reset-passkeys',identity,account],true,password+'\n'+password+'\n')
  assert.equal((await api('session')).user,null)
  await api('passkeyFinish',await request('login'),403)
  const restored=await api('signIn',{login:account,password})
  assert.equal(restored.user.id,identity)
  assert.equal(restored.user.passkey,false)
  assert.equal(restored.books[0].book,created.books[0].book)
  await page.goto(origin)
  await click('Настройки')
  await click('Ключи доступа')
  await page.getByText('Пока нет ключей доступа.').waitFor()
  assert.equal(await page.locator('[name=passkey-name]').getAttribute('placeholder'),'Телефон')
  assert.equal(await showId.count(),0)
  assert.equal(await button('Обновить список ключей').count(),0)
  assert.equal(await page.getByRole('region',{name:'Мои ключи'}).innerText(),'Пока нет ключей доступа.')
  await fits()
  await page.close()
  console.log('OK HTTPS passkey signup, login, separate verification, rotation, expiry, revocation and console recovery')
}
