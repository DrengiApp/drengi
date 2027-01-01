<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\{Cookie,JsonResponse, RedirectResponse, Request, Response};

final class Api
{
    private const WRITE = ['save','void','saveOpenings','add','settings','asset','move','remove','bulk','timeChange','icon','myTimezone','import','convert',
        'addReceipt','changeReceipt','uploadReceipt','restoreReceiptFiles','releaseReceiptFiles','prepareExport','debtChange',
        'preferences','saveTelegramAccess','saveBudgetAi','profile','assignAuthor','invite','revoke','access','resetMemberOtp','renameBook','deleteBook','transferBook','append','createServiceAccount','createApiKey','revokeApiKey','oauthApprove','oauthExtend','resourceChange'];
    // Browser cookies share a host across ports. Keep parallel local installations independent.
    private function cookie(): string
    {
        if (getenv('DRENGI_ORIGIN')) return '__Host-drengi_session';
        $port = getenv('DRENGI_PORT') ?: '43187';
        return $port==='43187' ? 'drengi_session' : 'drengi_session_'.$port;
    }

    private static function host(): string
    {
        return '127.0.0.1:'.(getenv('DRENGI_PORT') ?: '43187');
    }

    public static function origin(): string
    {
        return getenv('DRENGI_ORIGIN') ?: 'http://'.self::host();
    }

    private function validHost(Request $request): bool
    {
        $server = (bool)getenv('DRENGI_ORIGIN');
        return ($server?'https://':'http://').$request->headers->get('host')===$this->origin()
            && (!$server || $request->headers->get('x-forwarded-proto')==='https');
    }

    private static function json(array $data, int $status=200, array $headers=[]): JsonResponse
    {
        $json = json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG);
        return JsonResponse::fromJsonString($json,$status,$headers);
    }

    public function iconPng(Request $request, string $token): Response
    {
        if (!$this->validHost($request)) return new Response('',403);
        $png = Database::open()->fetchOne('SELECT public.icon_png(?)',[$token]);
        $bytes = $png ? base64_decode($png,true) : false;
        if (!$bytes || !str_starts_with($bytes,"\x89PNG\r\n\x1a\n")) return new Response('',404);
        return new Response($bytes,200,[
            'Content-Type'=>'image/png','Access-Control-Allow-Origin'=>'*','X-Robots-Tag'=>'noindex',
        ]);
    }

    public function mcp(Request $request, string $budget): Response
    {
        if (!$this->validHost($request) || $request->headers->get('origin',$this->origin())!==$this->origin()) {
            return new Response('',403);
        }
        return Mcp::serve($request,$this->origin(),$budget);
    }

    public function oauth(Request $request, string $endpoint, string $budget=''): Response
    {
        if (!$this->validHost($request)) return new Response('',403);
        return (new OAuth($this->origin()))->serve($request,$endpoint,$budget);
    }

    public function v1(Request $request, string $resource, string $budget='', ?string $id=null): Response
    {
        try {
            if (!$this->validHost($request)) throw new Problem('Запрос отклонён.',403,['code'=>'invalid_host']);
            Problem::check($resource!=='missing','Ресурс не найден.',404);
            $method = $request->getRealMethod();
            $methods = ApiV1::writes($resource);
            $allowed = [...(in_array($resource,['void','timePreview','timeChange','receipts'],true)?[]:['GET','HEAD']),...array_keys($methods)];
            Problem::check(in_array($method,$allowed,true),'Метод недоступен для этого ресурса.',405);
            $write = $methods[$method]??null;
            if ($resource==='openapi') {
                return JsonResponse::fromJsonString(file_get_contents(dirname(__DIR__).'/contracts/openapi.json'));
            }
            $db = Database::open();
            $keys = new ApiKeys($db);
            $result = Database::inBook($db,$budget,function (Connection $db) use ($request,$resource,$id,$write,$keys) {
                $identity = $keys->authenticate($request->headers->get('Authorization',''));
                $api = new ApiV1($db,$this->origin(),$identity);
                return $write===null ? $api->read($resource,$id,$request->query->all()) : $api->write($resource,$id,$request);
            },$write!==null && $resource!=='timePreview');
            if ($write==='transactions:create' || $write==='catalog:create') {
                $links = $result['links'];
                return self::json($result,201,['Location'=>$links['resource']??$links['transaction']??$links['receipt']??$links['self']]);
            }
            if (isset($result['actions']['delete'])) return self::json($result,200,['ETag'=>$result['actions']['delete']['ifMatch']]);
            return self::json($result);
        } catch (Problem $e) {
            $status = $e->getCode();
            $code = self::problemCode($e,isset($write));
            $headers = match ($status) {
                401=>['WWW-Authenticate'=>'Bearer'],405=>['Allow'=>implode(', ',$allowed)],default=>[],
            };
            $error = ['code'=>$code,'message'=>$e->getMessage()];
            if ($resource==='icon' && $code==='catalog_in_use') {
                $error += array_intersect_key($e->fields,['accountIds'=>true,'folderIds'=>true]);
            }
            return self::json(compact('error'),$status,$headers);
        } catch (\Throwable $e) {
            error_log('Drengi API: '.$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
            return self::json(['error'=>['code'=>'internal_error','message'=>'Не удалось получить данные.']],500);
        } finally {
            if (isset($keys)) $keys->recordUse();
        }
    }

    public static function problemCode(Problem $e, bool $write): string
    {
        return $e->fields['code'] ?? match ($e->getCode()) {
            401=>'invalid_token',403=>'insufficient_scope',404=>'not_found',405=>'method_not_allowed',
            409=>$write?'write_conflict':'snapshot_changed',415=>'unsupported_media_type',default=>'invalid_parameter',
        };
    }

    public function changePassword(Request $request): Response
    {
        if (!$this->validHost($request)) return new Response('',403);
        return new RedirectResponse('/#change-password',302);
    }

    public function login(Request $request): Response
    {
        if (getenv('DRENGI_ORIGIN')) return new Response('',404);
        // The private launcher posts its credential to loopback, never in a URL.
        $key = @file_get_contents('/run/secrets/login');
        if (!is_string($key) || strlen($key)!==64 || $request->headers->get('host') !== $this->host()
            || !in_array($request->headers->get('origin'), [null,'null'], true)
            || !hash_equals(hash_hmac('sha256', 'local-browser', $key),
                $request->request->getString('ticket'))) {
            return new Response('Не удалось открыть книгу. Воспользуйся личным файлом входа.', 403);
        }
        $db = Database::open();
        $accounts = new Accounts($db,$this->digest($request));
        $launcher = $db->transactional(function () use ($db,$accounts) {
            $user = $db->fetchAssociative('SELECT id,otp_secret IS NOT NULL AS otp FROM app_users WHERE launcher FOR SHARE');
            if ($user && !$user['otp']) $accounts->start($user['id']);
            return $user;
        });
        if (!$launcher) return new Response('',403);
        return $accounts->cookie(new RedirectResponse('/',303),$this->cookie());
    }

    private function digest(Request $request): string
    {
        return hash('sha256', $request->cookies->getString($this->cookie()));
    }

    private function confirmationKey(Request $request, string $purpose): string
    {
        $key = @file_get_contents('/run/secrets/login');
        Problem::check(is_string($key) && strlen($key)===64,'Не удалось подтвердить сеанс.',403);
        return hash_hmac('sha256',$purpose.':'.$this->digest($request),$key);
    }

    public function telegram(Request $request): Response
    {
        if (!$this->validHost($request)) return new Response('',403);
        // Load the app first. Only the subsequent same-origin POST sees Strict cookies.
        return new Response(file_get_contents(dirname(__DIR__).'/public/build/index.html'));
    }

    private function telegramLogin(Request $request, string $action, #[\SensitiveParameter] array $p,
        Connection $db, Accounts $accounts, Budgets $budgets): Response
    {
        [$client,$version] = (new TelegramSettings($db,Installation::secretKey('telegram')))->client($this->origin());
        $telegram = new TelegramLogin($db,$accounts,$budgets,$client,$version);
        $cookie = $this->cookie().'_telegram';
        $secure = (bool)getenv('DRENGI_ORIGIN');
        $start = $action==='telegramStart';
        $verifier = $start ? bin2hex(random_bytes(32)) : $request->cookies->getString($cookie);
        $out = match ($action) {
            'telegramStart'=>$telegram->begin($p,$verifier),
            'telegramExchange'=>$telegram->exchange($p,$verifier),
            'telegramComplete'=>$telegram->complete($p,$verifier),
        };
        $response = $accounts->cookie(new JsonResponse($out),$this->cookie());
        if ($start || $action==='telegramComplete') {
            $response->headers->setCookie(Cookie::create($cookie,$start?$verifier:null,$start?time()+600:1,
                $secure?'/':'/api',null,$secure,true,false,'strict'));
        }
        return $response;
    }

    // The browser downloads directly to disk and can resume with Range. The URL alone grants no access.
    public function download(Request $request, string $budget, string $id): Response
    {
        try {
            Problem::check($this->validHost($request) && !$request->headers->has('Authorization')
                && $request->headers->get('origin',$this->origin())===$this->origin()
                && in_array($request->headers->get('Sec-Fetch-Site','none'),['none','same-origin'],true),'Запрос отклонён.',403);
            $db = Database::open();
            (new Accounts($db,$this->digest($request)))->current([]);
            return Database::inBook($db,$budget,static function (Connection $db) use ($id) {
                $viewer = (new Budgets($db))->viewer([]);
                Problem::check($viewer['admin'],'Только для администратора бюджета.',403);
                return (new BookExports($db))->download($id);
            });
        } catch (Problem $failure) {
            return new Response($failure->getMessage(),$failure->getCode(),['Content-Type'=>'text/plain; charset=UTF-8']);
        }
    }

    public function debtPeer(Request $request): Response
    {
        if (!getenv('DRENGI_ORIGIN') || !$this->validHost($request) || $request->headers->has('Origin')
            || $request->getContentTypeFormat()!=='json' || strlen($request->getContent())>2048) return new Response('',403);
        try {
            $peer=new DebtProtocol(Database::open(),$this->origin());
            $reply=self::json($peer->receive($request->headers->get('Authorization',''),
                DebtMessage::decode($request->getContent())));
            Problem::check(strlen($reply->getContent())<=DebtProtocol::LIMIT,'Выписка больше 16 МиБ.',413);
            return $reply;
        } catch (Problem $e) {
            return self::json(DebtProtocol::error($this->origin(),$e),$e->getCode());
        } catch (\TypeError|\JsonException|\ValueError) {
            return self::json(['origin'=>$this->origin(),'error'=>'invalid_message','retryable'=>false],400);
        } catch (\Throwable) {
            return self::json(['origin'=>$this->origin(),'error'=>'unavailable','retryable'=>true],503);
        }
    }

    public function call(Request $request, string $action): Response
    {
        if ($action==='resource-callback') {
            if (!getenv('DRENGI_ORIGIN') || !$this->validHost($request) || $request->headers->has('Origin')
                || $request->headers->has('Cookie') || $request->getContentTypeFormat()!=='json'
                || strlen($request->getContent())>65536) return new Response('',403);
            try {
                ResourcePolicy::required()->callback(Database::open(),$request);
                return new Response('',204);
            } catch (Problem $e) {
                return new Response('',$e->getCode());
            } catch (\Throwable) {
                return new Response('',503);
            }
        }
        // Keep files, errors and the version fields of individual records unchanged.
        $response = $this->browser($request,$action);
        $response->headers->set('X-Drengi-Version',trim(file_get_contents(dirname(__DIR__).'/VERSION')));
        return $response;
    }

    private function browser(Request $request, string $action): Response
    {
        try {
            $upload = in_array($action,['import','convert','append','uploadReceipt','restoreReceiptFiles'],true);
            $server = (bool)getenv('DRENGI_ORIGIN');
            Problem::check($this->validHost($request) && $request->headers->get('origin')===$this->origin() &&
                !preg_match('/^Bearer\b/i',$request->headers->get('Authorization','')) &&
                $request->getContentTypeFormat()===($upload?'form':'json') &&
                $request->headers->get('X-Drengi')==='1' &&
                $request->headers->get('Sec-Fetch-Site','same-origin')==='same-origin','Запрос отклонён.',403);
            if ($action==='passkeyStart' || $action==='passkeyFinish') {
                Problem::check(strlen($request->getContent())<=65536,'Слишком большой ответ ключа доступа.',413);
            }
            $db = Database::open();
            $key = $this->digest($request);
            $p = $upload ? $request->request->all() : json_decode($request->getContent(),true,32,JSON_THROW_ON_ERROR);
            Problem::check(is_array($p));
            // The host proxy overwrites X-Real-IP. Never trust client-supplied forwarding chains.
            $ip = ($server && filter_var($request->headers->get('x-real-ip'),FILTER_VALIDATE_IP))
                ? $request->headers->get('x-real-ip') : ($request->getClientIp()??'local');
            $accounts = new Accounts($db,$key,$ip);
            $budgets = new Budgets($db);
            if ($action==='inviteInfo') {
                return new JsonResponse(InstallationInvites::matches($p['token']??null)
                    ? (new InstallationInvites($db))->preview(InstallationInvites::digest($p['token']))
                    : $budgets->preview($p));
            }
            if (in_array($action,['telegramStart','telegramExchange','telegramComplete'],true)) {
                Problem::check(!$server || !(new Installation($db))->pending(),'Сначала настрой установку.',403);
                return $this->telegramLogin($request,$action,$p,$db,$accounts,$budgets);
            }
            if (in_array($action,['passkeyStart','passkeyFinish','passkeyList','passkeyRevoke'],true)) {
                Problem::check($server && !(new Installation($db))->pending(),'Для ключей доступа нужен настроенный HTTPS-сервер.',403);
                $keys = new Passkeys($db,$accounts,$budgets,$this->origin());
                $cookie = $this->cookie().'_passkey';
                $binding = $request->cookies->getString($cookie);
                if ($action==='passkeyStart') {
                    if (!preg_match('/^[a-f0-9]{64}$/D',$binding)) $binding = bin2hex(random_bytes(32));
                    $response = new JsonResponse($keys->begin($p,$binding));
                    $response->headers->setCookie(Cookie::create($cookie,$binding,time()+360,'/',null,true,true,false,'strict'));
                    return $response;
                }
                $out = $action==='passkeyFinish' ? $keys->finish($p,$binding) : $keys->manage($action,$p);
                return $accounts->cookie(new JsonResponse($out),$this->cookie());
            }
            $user = $accounts->current($p,in_array($action,['session','signIn','register','signup','setup'],true));
            $policy = ResourcePolicy::installed();
            $telegramRequired = $policy?->requiresTelegram() ?? false;
            $installationInvitePassword = $telegramRequired && $policy->allowsInstallationInvitePassword();
            if ($action==='session') {
                $out = $user ? $accounts->overview() : ['user'=>null,'books'=>[]];
                if ($telegramRequired) $out['telegramRequired'] = true;
                if ($installationInvitePassword) $out['installationInvitePassword'] = true;
                if ($server && !$user && (new Installation($db))->pending()) {
                    $out += ['setup'=>true,'zones'=>\DateTimeZone::listIdentifiers()];
                }
                $out += $db->fetchAssociative('SELECT registration,login_box IS NOT NULL AS "telegramLogin",chat_name IS NOT NULL AS "telegramChat",
                    first_book AS "firstBook",passkeys FROM login_options');
                $out['passkeys'] = $server ? Passkeys::mode($out['passkeys']) : 'off';
                return new JsonResponse($out);
            }
            if ($telegramRequired && ($action==='signup' || $action==='register')) {
                Problem::check($installationInvitePassword && $action==='signup' && InstallationInvites::matches($p['token']??null),
                    'Для этой регистрации нужен Telegram.',403);
            }
            if ($action==='signup') {
                Problem::check(!$user && (!$server || !(new Installation($db))->pending()),'Регистрация недоступна.',403);
                $accounts->limit(null);
                $db->transactional(function () use ($db,$accounts,$budgets,$p) {
                    $digest = null;
                    if (array_key_exists('token',$p)) {
                        $digest = InstallationInvites::digest($p['token']);
                        (new InstallationInvites($db))->preview($digest);
                    } else {
                        Problem::check($db->fetchOne('SELECT registration FROM login_options')==='open',
                            'Свободная регистрация с паролем закрыта.',403);
                    }
                    $accounts->credentials($p,null,$digest);
                    if ($digest===null && isset($p['firstBook'])) $budgets->firstBook($p['firstBook']);
                });
                return $accounts->cookie(new JsonResponse($accounts->overview()),$this->cookie());
            }
            if ($action==='telegramUnlink') {
                Problem::check(isset($p['identity']) && $user['telegram'],'Telegram не подключён.',409);
                Problem::check($user['login']!==null,'Сначала задай логин и пароль для входа без Telegram.',403);
                $accounts->limit($user);
                $accounts->withPasswordVerification(fn()=>$accounts->setTelegram(null,$p));
                return $accounts->cookie(new JsonResponse($accounts->overview()),$this->cookie());
            }
            if ($action==='setup') {
                Problem::check($server && !$user,'Первичная настройка недоступна.',410);
                $out = (new Installation($db))->finish($p,$accounts,$budgets);
                return $accounts->cookie(new JsonResponse($out),$this->cookie());
            }
            if ($action==='signIn' || $action==='register') {
                if ($user && $action==='register') {
                    $budgets->preview($p); // A different tab may have already used this link.
                    throw new Problem('В этом браузере уже выполнен вход. Выбери «Уже есть аккаунт».',409);
                }
                $accounts->limit($action==='signIn' ? ['login'=>$p['login']??null] : null);
                if ($action==='signIn') {
                    $accounts->withPasswordVerification(fn()=>$accounts->signIn($p,$user));
                    $out = $accounts->overview();
                } else {
                    $out = $budgets->join($p,$accounts,fn()=>$accounts->credentials($p,null));
                }
                return $accounts->cookie(new JsonResponse($out),$this->cookie());
            }
            $otp = in_array($action,['otpSetup','otpEnable','otpDisable','otpRegenerate'],true);
            if ($otp || in_array($action,['credentials','maskAmounts','moveBook','join','createBook','logout','resetMemberOtp','reauthenticate','deleteBook'],true)) {
                Problem::check(isset($p['identity']),'Обнови страницу перед изменением аккаунта.',409);
            }
            if ($otp || $action==='reauthenticate') {
                Problem::check($user['login']!==null || ($otp && ($user['telegram'] || $user['passkey'])),'Сначала задай логин и пароль в настройках аккаунта.',403);
                if (in_array($action,['otpSetup','otpEnable','reauthenticate'],true)) $accounts->limit($user);
                $out = $accounts->withPasswordVerification(fn()=>$otp ? $accounts->changeOtp($action,$p,$user['masked']) : $accounts->reauthenticate($p));
                return $accounts->cookie(new JsonResponse($out),$this->cookie());
            }
            if (in_array($action,['installationStats','installationRights','saveInstallationRights','registrationSave','resourceAdmin',
                'installationUsers','installationUnlinkTelegram',
                'installationInvites','createInstallationInvite','revokeInstallationInvite',
                'telegramSettings','telegramCheck','telegramSave','telegramRemove','installationAi','saveInstallationAi'],true)) {
                return new JsonResponse((new Installation($db))->manage($action,$p,$accounts));
            }
            if ($action==='credentials') {
                if ($user['login']!==null || $user['telegram'] || $user['passkey']) $accounts->limit($user);
                $accounts->withPasswordVerification(fn()=>$accounts->credentials($p,$user));
                return $accounts->cookie(new JsonResponse($accounts->overview()),$this->cookie());
            }
            if ($action==='maskAmounts') {
                $accounts->maskAmounts($p,$user);
                return new JsonResponse(['ok'=>true]);
            }
            if ($action==='moveBook') {
                $accounts->moveBook($p,$user);
                return new JsonResponse(['ok'=>true]);
            }
            if ($action==='join') return new JsonResponse($budgets->join($p,$accounts));
            if ($action==='createBook') return new JsonResponse($budgets->create($p));
            if ($action==='sessions' || $action==='revokeSession') {
                Problem::check(isset($p['identity']),'Обнови страницу перед управлением сеансами.',409);
                return new JsonResponse((new Sessions($db,$key))->manage($action,$p));
            }
            if ($action === 'logout') {
                $db->executeStatement('DELETE FROM sessions WHERE digest=?', [$key]);
                $res = new JsonResponse(['ok'=>true]);
                $res->headers->clearCookie($this->cookie(),$server?'/':'/api',null,$server,true,'strict');
                return $res;
            }
            if ($action==='oauthPreview' || $action==='oauthApprove') {
                $p['oauth'] = (new OAuth($this->origin()))->consent($p['ticket']??null);
                $p['book'] = $p['oauth']['book'];
            }
            $book = $p['book']??null;
            Problem::check(is_string($book) && $book!=='' && strlen($book)<=128 && !str_contains($book,"\0"),'Недоступный бюджет.',403);
            $out = Database::inBook($db,$book,
                fn() => $this->execute($db,$budgets,$accounts,$action,$p,$request), in_array($action,self::WRITE,true));
            if ($out instanceof \Closure) $out = $out(); // Network I/O after the book transaction commits.
            return $out instanceof Response ? $out : new JsonResponse($out);
        } catch (Problem $e) {
            return new JsonResponse(['error'=>$e->getMessage()] + $e->fields,$e->getCode());
        } catch (\TypeError|\ValueError|\JsonException $e) {
            return new JsonResponse(['error'=>'Некорректный формат данных.'],400);
        } catch (\Throwable $e) {
            error_log('Drengi: '.$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
            return new JsonResponse(['error'=>'Не удалось получить результат. Обнови данные или повтори этот же запрос.'],500);
        }
    }

    private function execute(Connection $db, Budgets $budgets, Accounts $accounts, string $action, array $p, Request $request): array|Response|\Closure
    {
        // The old action still checks access for tabs opened before the update.
        $sync = $action==='syncState' || $action==='ratesVersion';
        $summary = ($sync || $action==='catalog') && ($p['resources']??false)===true;
        $viewer = $budgets->viewer($p,$sync);
        if ($action==='oauthPreview') return (new OAuth($this->origin()))->preview($p['oauth'],$viewer);
        $requireContext = $sync || $summary || in_array($action,self::WRITE,true)
            || in_array($action,['export','exportTable','receiptFile','exportReceiptFiles','resourceInfo'],true);
        if ((isset($p['generation']) || $requireContext)
            && ($p['generation']??null)!==$viewer['generation']) {
            throw new Problem('Данные бюджета заменены. Перезагрузи страницу.',409,['replaced'=>true]);
        }
        if ($action==='operation' && isset($p['stamp'])) {
            Problem::check(is_string($p['op']??null) && OperationLinks::stamp($viewer['generation'],$p['op'])===$p['stamp'],
                'Старая ссылка больше не действует. Проверь адрес операции.',409);
        }
        unset($viewer['generation']);
        if ($requireContext) {
            Problem::check(isset($p['access'],$p['member']),'Открой бюджет заново.',409);
        }
        if ($sync || $summary || $action==='resourceInfo' || $action==='resourceChange') {
            Problem::check(isset($p['identity']),'Открой бюджет заново.',409);
        }
        $extra = [];
        if ($summary && ($policy=ResourcePolicy::installed())) {
            $extra['resources'] = $policy->book($db,$viewer,['summary'=>true],false);
        }
        if ($sync) {
            $out = array_intersect_key($viewer,array_flip(['revision','receiptCount','admin','name','icon','title','bookId']));
            if (($p['links']??false)===true) $out['links'] = (new DebtView($db,$this->origin(),$p['zone']??'UTC'))->listing();
            return $out+$extra;
        }
        if ($action==='resourceInfo' || $action==='resourceChange') {
            return ResourcePolicy::required()->book($db,$viewer,$p,$action==='resourceChange');
        }
        if ($action==='transferBook') {
            Problem::check($viewer['admin'],'Только для администратора бюджета.',403);
            Problem::check(isset($p['identity']),'Открой бюджет заново.',409);
            $policy = ResourcePolicy::required();
            $step = $p['action']??null;
            Problem::check(in_array($step,['offer','accept','cancel','decline'],true));
            if ($step==='offer' || $step==='accept') $accounts->requireRecent($p,allowPassword:true);
            $policy->transfer($db,$viewer,$p);
            return ['ok'=>true];
        }
        if (in_array($action,['invite','revoke','createServiceAccount','assignAuthor','resetMemberOtp','renameBook','deleteBook',
            'export','import','convert','budgetAi','saveBudgetAi','receiptBatches','exportReceiptFiles','restoreReceiptFiles',
            'prepareExport','exportStatus','storedReceipts','releaseReceiptFiles'],true)
            || ($action==='settings' && (array_key_exists('feeCategory',$p) || array_key_exists('exceptionTags',$p)))) {
            Problem::check($viewer['admin'],'Только для администратора бюджета.',403);
        }
        if (in_array($action,['restoreReceiptFiles','debtChange','assignAuthor','invite','renameBook','createServiceAccount'],true)) {
            ResourcePolicy::installed()?->writable($db);
        }
        $personal = $viewer['timezone']??$viewer['default_timezone'];
        $zone = $p['zone'] ?? (!$personal || $personal==='device' ? 'UTC' : $personal);
        if ($action==='append') {
            $secret = $this->confirmationKey($request,'archive');
            return (new TransactionImport($db,$zone,$viewer,$secret))->run($request->files->get('file'),$p);
        }
        if (in_array($action,['import','export','convert'],true)) {
            $archive = new BookArchive($db,$zone);
            if ($action==='export') {
                $operations = ($p['transactions']??false)===true;
                $originals = ($p['originals']??true)===true;
                Problem::check($operations || !$originals || (new ReceiptFiles($db))->fits(),
                    'Оригиналы не помещаются в один файл. Скачай бюджет и части архива чеков отдельно.',409);
                $data = $archive->export($operations,$originals);
                $suffix = $operations ? '-operations' : '';
            } else {
                $secret = $this->confirmationKey($request,'archive');
                $data = $archive->import($request->files->get('file'),$p,$secret,$action==='convert');
                if (is_array($data)) return $data;
                $suffix = '-import';
            }
            $day = (new \DateTimeImmutable('now',Clock::zone($zone)))->format('Y-m-d');
            $name = "Drengi-{$viewer['bookId']}$suffix-$day.drengi";
            return new Response($data,200,['Content-Type'=>'application/zip',
                'Content-Disposition'=>'attachment; filename="'.$name.'"']);
        }
        if ($action==='debtList' || $action==='debtView' || ($action==='exportTable' && ($p['view']??null)==='peer')) {
            $view=new DebtView($db,$this->origin(),$zone);
            return match ($action) {
                'debtList'=>['links'=>$view->listing()],
                'debtView'=>$view->show($p),
                'exportTable'=>$view->download($p,$viewer['bookId']),
            };
        }
        if ($action==='exportTable') return (new TableExport($db,$zone,$p))->download($viewer['bookId']);
        $r = new Reports($db,$zone);
        $receipts = new Receipts($db,$zone,$viewer['member'],$viewer['name']);
        $media = new ReceiptFiles($db);
        if ($action==='receiptFile') return $media->download($p['id']??'');
        if ($action==='exportReceiptFiles') return $media->export($p['token']??'',$p['period']??null);
        if ($action==='uploadReceipt') {
            if (isset($p['version'])) {
                Problem::check(ctype_digit($p['version']),'Проверь версию расхода.');
                $p['version'] = (int)$p['version'];
            }
            if (isset($p['purchase'])) $p['purchase'] = json_decode($p['purchase'],true,16,JSON_THROW_ON_ERROR);
        }
        $session=in_array($action,['timePreview','timeChange'],true)
            ? $this->confirmationKey($request,'time:'.$viewer['access_id']) : $this->digest($request);
        $edit = fn(string $command,array $data) =>
            (new Editor($db,$zone,$viewer['member'],$viewer['name'],$session))->run($command,$data);
        if ($action==='debtChange') {
            Problem::check($viewer['admin'] || !in_array($p['action']??null,['invite','join'],true),
                'Связать счета может администратор бюджета.',403);
            if (($p['action']??'')==='join' && isset($p['newName'])) {
                $created=$edit('add',['kind'=>'account','name'=>$p['newName'],'debt'=>true,'request'=>$p['request']??null]);
                $p['account']=$created['op'];
            }
            return (new DebtLinks($db,$this->origin()))->change($p)+['account'=>$p['account']];
        }
        // Keep both settings under one request ID in the same transaction as the name/ID change.
        if ($action==='renameBook') {
            $settings=[];
            if (array_key_exists('feeCategory',$p)) $settings=['feeCategory'=>$p['feeCategory'],'previous'=>$p['previousFee']??null];
            if (array_key_exists('exceptionTags',$p)) {
                $settings+=['exceptionTags'=>$p['exceptionTags'],'previousExceptionTags'=>$p['previousExceptionTags']??null];
            }
            if ($settings) $edit('settings',$settings+['request'=>$p['request']??null]);
        }
        if (in_array($action,['createApiKey','saveBudgetAi','oauthApprove','oauthExtend'],true)) {
            Problem::check(isset($p['identity']),'Обнови страницу перед изменением настроек ключа.',409);
            $accounts->requireRecent($p,allowPassword:true);
        }
        $result = match ($action) {
            'catalog' => $r->catalog()+['viewer'=>$viewer,
                'iconTokens'=>$db->fetchAllKeyValue('SELECT id,public_id FROM icons'),
                'receiptCount'=>$receipts->count()]+$extra,
            'receipts' => $receipts->listing($p),
            'receipt' => $receipts->show($p['id']??''),
            'fiscalReceipt' => $receipts->fiscal($p['id']??''),
            'previewReceipt' => $receipts->preview($p['data']),
            'receiptRule' => $receipts->rule($p),
            'addReceipt' => $receipts->add($p),
            'uploadReceipt' => $receipts->add($p,$request->files->all('pages')),
            'receiptBatches' => ['batches'=>array_values($media->batches()),'fits'=>$media->fits(),
                'transfer'=>(new BookExports($db))->status(),
                'missing'=>$db->fetchOne('SELECT count(*) FROM receipt_files WHERE NOT previous AND payload IS NULL')],
            'prepareExport' => ['transfer'=>(new BookExports($db))->request($p['replace']??null)],
            'exportStatus' => ['transfer'=>(new BookExports($db))->status()],
            'restoreReceiptFiles' => $media->restore($request->files->get('file')),
            'storedReceipts' => ['batches'=>array_values($media->batches(null,$p['period']))],
            'releaseReceiptFiles' => $media->release($p['token'],$p['period'],($p['confirmed']??false)===true),
            'changeReceipt' => $receipts->change($p),
            'people' => $budgets->people($viewer['admin'],$viewer['admin'] && $accounts->canConfirm($p)),
            'resetMemberOtp' => $budgets->resetMemberOtp($p,$accounts),
            'peopleTotals' => $budgets->peopleTotals(),
            'resourceUsage' => ['items'=>ResourcePolicy::installed()?->usage($db)??[]],
            'createServiceAccount' => $budgets->createServiceAccount($p),
            'apiKeys' => (new ApiKeys($db))->listing($p['owner']??$viewer['member'],$viewer) + [
                'root'=>$this->origin().ApiV1::PATHS['root'],
                'mcp'=>$this->origin().'/mcp/'.rawurlencode($viewer['bookId']),
                'endpoint'=>$this->origin().str_replace('{budget}',rawurlencode($viewer['bookId']),ApiV1::PATHS['budget'])],
            'createApiKey' => (new ApiKeys($db))->issue($p,$viewer),
            'oauthApprove' => (new OAuth($this->origin()))->approve($db,$p,$viewer),
            'oauthExtend' => (new ApiKeys($db))->extend($p),
            'revokeApiKey' => (new ApiKeys($db))->revoke($p),
            'profile' => $budgets->profile($p,$viewer),
            'assignAuthor' => $budgets->assignAuthor($p,$viewer),
            'preferences' => $budgets->preferences($p),
            'budgetAi','saveBudgetAi' => (new AiSettings($db,Installation::secretKey('ai')))->manage(false,$action==='saveBudgetAi',$p),
            'telegramAccess','saveTelegramAccess' => ['chat'=>(new TelegramAccess($db))->settings(
                $accounts,$viewer,$p,$action==='saveTelegramAccess')],
            'invite' => $budgets->invite($p),
            'revoke' => $budgets->revoke($p),
            'access' => $budgets->access($p,$viewer),
            'renameBook' => $budgets->rename($p),
            'deleteBook' => $budgets->deleteBook($p,$accounts,$this->confirmationKey($request,'deleteBook')),
            'myTimezone' => $this->myTimezone($db,$p,$viewer['timezone']),
            'journal' => $r->journal($p),
            'balances' => isset($p['through']) ? ['balances'=>$r->atCutoff($p['through']),
                'receipts'=>isset($p['account']) ? $receipts->atCutoff($p['account'],$p['through']) : []] :
                ['balances'=>($p['target']??'')===''
                    ? Reports::balances($db,$p['day']??'',$zone)
                    : iterator_to_array($r->balanceRows($p['day']??'',null,$p['target']),false),
                    'snapshot'=>$r->priceSnapshot(),
                    'emptyJournal'=>$db->fetchOne("SELECT NOT EXISTS(SELECT FROM entries WHERE book=current_setting('drengi.book') AND kind<>'opening')")]
                // Tabs opened before server-side conversion never sent a target.
                + (array_key_exists('target',$p) ? [] : ['quotes'=>Rates::at($db,$p['day']??'',$zone)]),
            'balanceValue' => $r->balanceValue($p),
            'quotes' => ['quotes'=>Rates::at($db,$p['day']??'',$zone),
                'used'=>isset($p['asset'])?$r->assetUsed($p['asset']):null,
                'rules'=>isset($p['asset'])?(new RateRules($db))->list($p['asset']):[]],
            'previewRates' => (new RateRules($db))->preview($p['asset']??'',$p['csv']??''),
            'rateHistory' => ['points'=>Rates::history($db,$zone,$p)],
            'statement' => $r->statement($p,preview:true),
            'reconcile' => ['receipts'=>isset($p['through']) ? $receipts->atCutoff($p['account']??'',$p['through']) : []],
            'openings' => $r->openings($p['account']??''),
            'report' => $r->report($p)+['snapshot'=>$r->priceSnapshot()],
            'history' => $r->history($p),
            'removalCheck' => CatalogTree::removal($db,$p),
            'linkTarget' => (new OperationLinks($db,$zone))->preview($p['note']??null,$p['op']??''),
            'operation' => $r->operation($p['op']??'',($p['includeHistory']??true)!==false,($p['locate']??false)===true)
                +($db->fetchAssociative('SELECT id AS receipt, NOT completed AS "receiptPending" FROM receipts WHERE op=?',[$p['op']])?:['receipt'=>null]),
            'bulkPreview' => (new BulkEdit($db,$zone,$this->digest($request),$viewer['member']))->preview($p),
            'timePreview' => (new TimeEdit($db,$zone,$session,$viewer['member']))->preview($p['plan']??null),
            'save','void','saveOpenings','add','settings','asset','move','remove','bulk','timeChange','icon' => $edit($action,$p),
            default => throw new Problem('Команда не найдена.',404),
        };
        return $result + ['revision'=>$r->version()];
    }

    private function myTimezone(Connection $db, array $p, ?string $current): array
    {
        Problem::check(array_key_exists('timezone',$p),'Выбери часовой пояс.');
        $next = Clock::preference($p['timezone'],device:true);
        if ($next!==$current) {
            Problem::check(($p['previous']??null)===$current,'Твой часовой пояс уже изменился. Обнови страницу.',409);
            $db->executeStatement("UPDATE book_members SET timezone=?
                WHERE book=current_setting('drengi.book') AND member=current_setting('drengi.member')",[$next]);
        }
        return ['timezone'=>$next];
    }
}
