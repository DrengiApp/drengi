const assert=require('node:assert/strict')
const {randomUUID}=require('node:crypto')
const {readFileSync}=require('node:fs')
const totp=require('./totp.cjs')

// Only the disposable HTTPS server. Replace both Telegram network calls with signed fixture data.
module.exports=async({browser,page,origin,sql,php,click})=>{
  const api=async(pg,action,data={},expected=200)=>{
    const response=await pg.evaluate(async ({action,data})=>{
      const r=await fetch('/api/'+action,{method:'POST',headers:{'Content-Type':'application/json','X-Drengi':'1'},body:JSON.stringify(data)})
      return {status:r.status,data:await r.json()}
    },{action,data})
    assert.equal(response.status,expected,action)
    return response.data
  }
  const guest=await browser.newPage({ignoreHTTPSErrors:true,viewport:{width:320,height:780}})
  guest.setDefaultTimeout(7500)
  const button=name=>guest.getByRole('button',{name,exact:true})
  const press=name=>button(name).click()
  const input=(name,value)=>guest.locator('input[name="'+name+'"]').fill(value)
  const fits=async()=>assert.ok(await guest.evaluate(()=>document.documentElement.scrollWidth<=innerWidth &&
    [...document.querySelectorAll('.panel,dialog[open]')].every(e=>e.scrollWidth<=e.clientWidth+1)))
  const cookies=async pg=>Object.fromEntries((await pg.context().cookies()).map(c=>[c.name,c.value]))
  const script=readFileSync(__dirname+'/TelegramFixture.php','utf8')+String.raw`
    require 'vendor/autoload.php';
    $db=Drengi\Database::open();
    $accounts=new Drengi\Accounts($db,hash('sha256',$data['session']));
    $settings=new Drengi\TelegramSettings($db,Drengi\Installation::secretKey('telegram'),
        static fn()=>['id'=>100,'is_bot'=>true,'username'=>'TestBot','first_name'=>'Demo']);
    if (!isset($data['exchange'])) {
        $settings->handle('telegramSave',['version'=>$settings->handle('telegramSettings',[])['version'],
            'token'=>'100:'.bin2hex(random_bytes(20)),'clientSecret'=>bin2hex(random_bytes(24)),
            'login'=>true,'chat'=>false,'botId'=>'100']);
    } else {
        $flow=new Drengi\TelegramLogin($db,$accounts,new Drengi\Budgets($db),
            ...$settings->client(getenv('DRENGI_ORIGIN'),TelegramFixture::transport('100',$data['sub'])));
        echo json_encode($flow->exchange($data['exchange'],$data['verifier']));
    }`
  const fixture=data=>php(script.replace("require 'vendor/autoload.php';",
    "$data=json_decode(base64_decode('"+Buffer.from(JSON.stringify(data)).toString('base64')+"'),true);require 'vendor/autoload.php';"))
  await guest.goto(origin)
  await api(guest,'signup',{login:'guest',password:randomUUID()},403)
  await api(guest,'telegramStart',{intent:'login'},403)
  fixture({session:(await cookies(page))['__Host-drengi_session']})
  await click('Регистрация пользователей')
  await page.getByLabel('Свободная через Telegram').check()
  await click('Сохранить')
  await page.getByText('Режим регистрации сохранён').waitFor()
  await click('Назад к настройкам')
  await api(guest,'signup',{login:'guest',password:randomUUID()},403)
  await guest.route('https://oauth.telegram.org/**',async route=>{
    const params=new URL(route.request().url()).searchParams
    assert.equal(params.get('scope'),'openid profile')
    assert.equal(params.get('code_challenge_method'),'S256')
    assert.equal(params.get('redirect_uri'),origin+'/auth/telegram')
    const url=origin+'/auth/telegram?code=test-code&state='+params.get('state')
    await route.fulfill({status:302,headers:{location:url}})
  })
  let sub='100'
  await guest.route(origin+'/api/telegramExchange',async route=>{
    const jar=await cookies(guest)
    const exchange=route.request().postDataJSON()
    const result=fixture({sub,session:jar['__Host-drengi_session']||'',verifier:jar['__Host-drengi_session_telegram'],exchange})
    await route.fulfill({json:JSON.parse(result)})
  })
  await guest.goto(origin)
  await press('Продолжить через Telegram')
  await button('Создать аккаунт').waitFor()
  assert.equal(guest.url(),origin+'/')
  await fits()
  await press('Светлая тема')
  await fits()
  await press('Создать аккаунт')
  const backup=await guest.locator('#telegram-backup').textContent()
  const [,login,password]=backup.match(/Логин · (user-[a-f0-9]+)\nПароль · ([a-f0-9]{32})/)
  await fits()
  const file=guest.waitForEvent('download')
  await press('Скачать .txt')
  const download=await file
  assert.ok(readFileSync(await download.path(),'utf8').trim()===backup)
  await download.delete()
  await press('Готово')
  await button('Создать бюджет').waitFor()
  const {user,books}=await api(guest,'session')
  assert.ok(user.telegram && !user.installationOwner && !books.length && user.login===login)
  assert.ok(!await guest.evaluate(secret=>JSON.stringify([localStorage,sessionStorage,document.body.innerText,location.href]).includes(secret),password))
  const identity=user.id
  await api(guest,'logout',{identity})
  await guest.goto(origin+'/.well-known/change-password')
  await press('Продолжить через Telegram')
  const credentials=guest.getByRole('dialog',{name:'Логин и пароль'})
  assert.ok(await credentials.locator('[autocomplete=username]').inputValue()===login)
  await press('Закрыть')
  const draft=await api(guest,'otpSetup',{identity,currentPassword:password})
  const {recoveryCodes}=await api(guest,'otpEnable',{identity,otp:totp(draft.secret,-1)})
  await api(guest,'logout',{identity})
  await guest.goto('about:blank')
  await guest.goto(origin+'/#journal')
  await press('Продолжить через Telegram')
  await guest.locator('input[name="otp"]').waitFor()
  assert.equal((await api(guest,'session')).user,null)
  await input('otp',totp(draft.secret))
  await press('Войти')
  await button('Создать бюджет').waitFor()
  assert.equal(guest.url(),origin+'/#journal')
  assert.equal((await api(guest,'otpDisable',{identity},403)).step,'reauth')
  await api(guest,'logout',{identity})
  await guest.goto('about:blank')
  await guest.goto(origin)
  await press('Восстановить пароль через Telegram и код приложения')
  const changed=randomUUID()
  await input('password',changed)
  assert.equal(await guest.locator('#auth-telegram-recover [autocomplete=new-password]').getAttribute('passwordrules'),'minlength: 15; maxlength: 256;')
  assert.equal(await button('Использовать резервный код').count(),0)
  await input('otp',totp(draft.secret,1))
  await press('Сменить пароль')
  await guest.getByText('Пароль изменён').waitFor()
  await api(guest,'logout',{identity})
  await api(guest,'signIn',{login,password},401)
  const session=await api(guest,'signIn',{login,password:changed,otp:recoveryCodes[0]})
  assert.equal(session.user.id,identity)
  await api(guest,'logout',{identity})
  const {book,viewer}=await api(page,'catalog',{book:'family-home'})
  const invitation=await api(page,'invite',{book:book.book,member:viewer.member,access:viewer.access_id,
    generation:book.generation,profile:'Участник'})
  await guest.goto('about:blank')
  await guest.goto(origin+'/#invite='+invitation.token)
  await press('Присоединиться через Telegram')
  await press('Использовать резервный код')
  await input('recovery-code',recoveryCodes[1])
  await fits()
  await press('Войти и присоединиться')
  await button('Мои бюджеты · Семья').waitFor()
  await api(guest,'inviteInfo',{token:invitation.token},410)
  assert.equal((await api(guest,'session')).user.recoveryLeft,8)
  await api(guest,'logout',{identity})
  await click('Регистрация пользователей')
  await page.getByLabel('Свободная любым доступным способом').check()
  await click('Сохранить')
  await page.getByText('Режим регистрации сохранён').waitFor()
  await click('Назад к настройкам')
  await guest.goto(origin)
  await press('Зарегистрироваться с паролем')
  await input('username','guest')
  const ownPassword=randomUUID()
  await input('new-password',ownPassword)
  await press('Создать аккаунт')
  await button('Создать бюджет').waitFor()
  assert.equal((await api(guest,'session')).user.login,'guest')
  sub='101'
  await press('Настройки')
  await press('Вход через Telegram')
  await press('Подключить Telegram')
  await input('password',ownPassword)
  assert.equal(await guest.locator('#auth-telegram-link [autocomplete=username]').inputValue(),'guest')
  await guest.getByRole('checkbox',{name:/Разрешить вход/}).check()
  await fits()
  await press('Подключить Telegram')
  await guest.getByText('Telegram подключён').waitFor()
  await press('Готово')
  await button('Создать бюджет').waitFor()
  assert.ok((await api(guest,'session')).user.telegram)
  await press('Настройки')
  await press('Вход через Telegram')
  await input('current-password',ownPassword)
  await press('Отключить Telegram')
  await guest.getByText('Telegram отключён').first().waitFor()
  assert.equal((await api(guest,'session')).user.telegram,false)
  await guest.close()
  assert.equal(sql('SELECT count(*) FROM telegram_attempts'),'0')
}
