<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\{JsonResponse,RedirectResponse,Request,Response};

/** Authorization code + PKCE for one MCP resource. The browser never receives an access token. */
final readonly class OAuth
{
    private const METHODS = ['none','client_secret_basic','client_secret_post'];

    public function __construct(private string $origin) {}

    public function serve(Request $request, string $endpoint, string $budget): Response
    {
        try {
            if ($endpoint==='resource') {
                return new JsonResponse(['resource'=>$this->origin.'/mcp/'.$budget,
                    'authorization_servers'=>[$this->origin],'bearer_methods_supported'=>['header'],'scopes_supported'=>['mcp']]);
            }
            if ($endpoint==='metadata') {
                return new JsonResponse(['issuer'=>$this->origin,'authorization_endpoint'=>$this->origin.'/oauth/authorize',
                    'token_endpoint'=>$this->origin.'/oauth/token','registration_endpoint'=>$this->origin.'/oauth/register',
                    'revocation_endpoint'=>$this->origin.'/oauth/revoke','response_types_supported'=>['code'],
                    'grant_types_supported'=>['authorization_code','refresh_token'],'code_challenge_methods_supported'=>['S256'],
                    'scopes_supported'=>['mcp','offline_access'],'authorization_response_iss_parameter_supported'=>true,
                    'token_endpoint_auth_methods_supported'=>self::METHODS,'revocation_endpoint_auth_methods_supported'=>self::METHODS]);
            }
            $query = $request->server->get('QUERY_STRING','');
            if ($endpoint==='authorize') return $this->authorize(self::parameters($query));
            Problem::check($query==='' && strlen($request->getContent())<=16384,'invalid_request',400);
            if ($endpoint==='register') {
                Problem::check($request->getContentTypeFormat()==='json','invalid_request',400);
                $client = json_decode($request->getContent(),true,8,JSON_THROW_ON_ERROR);
                Problem::check(is_array($client),'invalid_client_metadata',400);
                return $this->register($client);
            }
            Problem::check($request->getContentTypeFormat()==='form','invalid_request',400);
            $p = self::parameters($request->getContent());
            $client = $this->authenticate($p,$request->headers->get('Authorization'));
            if ($endpoint==='revoke') {
                Problem::check(!empty($p['token']),'invalid_request',400);
                Database::open()->executeStatement('SELECT oauth_revoke(?,?)',[$client,hash('sha256',$p['token'])]);
                return new Response('');
            }
            return $this->exchange($client,$p);
        } catch (Problem $e) {
            $status = $e->getCode();
            return new JsonResponse(['error'=>$status>=500?'server_error':$e->getMessage()],$status,
                $status===401?['WWW-Authenticate'=>'Basic realm="Drengi"']:[]);
        } catch (\JsonException) {
            return new JsonResponse(['error'=>'invalid_client_metadata'],400);
        } catch (\Throwable $e) {
            error_log('Drengi OAuth: '.$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
            return new JsonResponse(['error'=>'server_error'],500);
        }
    }

    // PHP's form decoder collapses duplicate fields and rewrites parameter names.
    private static function parameters(string $raw): array
    {
        $params = [];
        foreach (explode('&',$raw) as $pair) {
            if ($pair==='') continue;
            [$key,$value] = array_map('urldecode',explode('=',$pair,2)+[1=>'']);
            Problem::check($key!=='' && !isset($params[$key]) && !str_contains($value,"\0")
                && mb_check_encoding($value,'UTF-8'),'invalid_request',400);
            $params[$key] = $value;
        }
        return $params;
    }

    private static function scope(mixed $value): bool
    {
        $list = is_string($value)?explode(' ',$value):[];
        Problem::check(in_array('mcp',$list,true) && !array_diff($list,['mcp','offline_access']),'invalid_scope',400);
        return in_array('offline_access',$list,true);
    }

    private static function validRedirect(mixed $url): bool
    {
        if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL) || str_contains($url,'\\')) return false;
        $uri = parse_url($url);
        if (isset($uri['user']) || isset($uri['fragment']) || empty($uri['host'])) return false;
        if ($uri['scheme']!=='https' && !($uri['scheme']==='http'
            && in_array($uri['host'],['127.0.0.1','[::1]','localhost'],true))) return false;
        return !array_intersect(['code','error','state','iss'],array_keys(self::parameters($uri['query']??'')));
    }

    private function box(string $purpose): SecretBox
    {
        return new SecretBox(Installation::secretKey('oauth:'.$purpose.':'.$this->origin));
    }

    private function register(array $p): JsonResponse
    {
        $uris = $p['redirect_uris']??null;
        Problem::check(is_array($uris) && array_is_list($uris) && count($uris)>=1 && count($uris)<=5
            && array_all($uris,self::validRedirect(...)) && strlen(implode('',$uris))<=1500,'invalid_redirect_uri',400);
        $method = $p['token_endpoint_auth_method']??'client_secret_basic';
        $grants = $p['grant_types']??['authorization_code'];
        Problem::check(in_array($method,self::METHODS,true) && ($p['response_types']??['code'])===['code']
            && is_array($grants) && array_is_list($grants) && in_array('authorization_code',$grants,true)
            && array_all($grants,static fn($g)=>in_array($g,['authorization_code','refresh_token'],true)),
            'invalid_client_metadata',400);
        try {
            $name = Budgets::name($p['client_name']??'MCP');
        } catch (Problem) {
            throw new Problem('invalid_client_metadata',400);
        }
        $refresh = in_array('refresh_token',$grants,true);
        $scope = $p['scope']??($refresh?'mcp offline_access':'mcp');
        Problem::check(!self::scope($scope) || $refresh,'invalid_client_metadata',400);
        $secret = $method==='none'?null:bin2hex(random_bytes(32));
        $digest = $secret===null?null:hash('sha256',$secret);
        // No unbounded database of unauthenticated registrations or remote metadata fetches.
        $id = rtrim(strtr($this->box('client')->seal(compact('uris','name','method','refresh','digest')),'+/','-_'),'=');
        return new JsonResponse(['client_id'=>$id,'client_id_issued_at'=>time(),'client_name'=>$name,
            'redirect_uris'=>$uris,'token_endpoint_auth_method'=>$method,'response_types'=>['code'],
            'grant_types'=>$grants,'scope'=>$scope]+($secret===null?[]:['client_secret'=>$secret,'client_secret_expires_at'=>0]),201);
    }

    private function client(string $id, int $status): array
    {
        Problem::check((bool)preg_match('/^[a-zA-Z0-9_-]{64,4096}$/D',$id),'invalid_client',$status);
        try {
            return $this->box('client')->read(strtr($id,'-_','+/'));
        } catch (Problem) {
            throw new Problem('invalid_client',$status);
        }
    }

    private function authenticate(array $p, ?string $authorization): string
    {
        $id = $p['client_id']??'';
        $secret = $p['client_secret']??null;
        $method = $secret===null?'none':'client_secret_post';
        if ($authorization!==null) {
            $basic = preg_match('/^Basic +(\S+)$/iD',$authorization,$m)?base64_decode($m[1],true):false;
            Problem::check(is_string($basic) && str_contains($basic,':') && $secret===null,'invalid_client',401);
            [$name,$secret] = array_map('urldecode',explode(':',$basic,2));
            Problem::check($id==='' || $id===$name,'invalid_client',401);
            $id = $name;
            $method = 'client_secret_basic';
        }
        $client = $this->client($id,401);
        Problem::check($method===$client['method'] && ($secret===null || hash_equals($client['digest'],hash('sha256',$secret))),
            'invalid_client',401);
        return hash('sha256',$id);
    }

    private function budget(string $resource): string
    {
        $prefix = $this->origin.'/mcp/';
        Problem::check(str_starts_with($resource,$prefix)
            && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',substr($resource,strlen($prefix))),'invalid_target',400);
        return substr($resource,strlen($prefix));
    }

    private function authorize(array $p): RedirectResponse
    {
        $id = $p['client_id']??'';
        $client = $this->client($id,400);
        $redirect = $p['redirect_uri']??'';
        $challenge = $p['code_challenge']??'';
        $state = $p['state']??null;
        Problem::check(in_array($redirect,$client['uris'],true) && ($p['response_type']??'')==='code'
            && ($p['code_challenge_method']??'')==='S256' && preg_match('/^[a-zA-Z0-9_-]{43}$/D',$challenge)
            && strlen($state??'')<=2048 && !isset($p['client_secret']),'invalid_request',400);
        $resource = $p['resource']??'';
        $book = $this->budget($resource);
        $offline = self::scope($p['scope']??'mcp');
        Problem::check(!$offline || $client['refresh'],'invalid_scope',400);
        $ticket = $this->box('consent')->seal(compact('book','resource','redirect','challenge','state','offline')+[
            'name'=>$client['name'],'refresh'=>$client['refresh'],'client'=>hash('sha256',$id),'expires'=>time()+600]);
        // The app removes the fragment before loading the session with a same-origin POST.
        return new RedirectResponse('/#oauth='.rawurlencode($ticket),303);
    }

    private function exchange(string $client, array $p): JsonResponse
    {
        $grant = $p['grant_type']??'';
        Problem::check(in_array($grant,['authorization_code','refresh_token'],true),'unsupported_grant_type',400);
        $target = $p['resource']??'';
        $this->budget($target);
        $offline = self::scope($p['scope']??'mcp');
        if ($grant==='authorization_code') {
            $ticket = $p['code']??'';
            $redirect = $p['redirect_uri']??'';
            $verifier = $p['code_verifier']??'';
            Problem::check($redirect!=='' && preg_match('/^[a-zA-Z0-9._~-]{43,128}$/D',$verifier),'invalid_grant',400);
            $proof = rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
        } else {
            $ticket = $p['refresh_token']??'';
            $redirect = $proof = null;
        }
        Problem::check($ticket!=='','invalid_request',400);
        $access = 'dga_'.bin2hex(random_bytes(32));
        $refresh = 'dgr_'.bin2hex(random_bytes(32));
        // Autocommit also commits revocation on reuse before we return invalid_grant.
        $result = Database::open()->fetchAssociative('SELECT * FROM oauth_exchange(?,?,?,?,?,?,?,?)',
            [$client,$target,hash('sha256',$ticket),$redirect,$proof,$offline?'true':'false',
                hash('sha256',$access),hash('sha256',$refresh)]);
        Problem::check((bool)$result,'invalid_grant',400);
        return new JsonResponse(['token_type'=>'Bearer','access_token'=>$access,'expires_in'=>$result['ttl'],
            'scope'=>$result['offline']?'mcp offline_access':'mcp']+($result['offline']?['refresh_token'=>$refresh]:[]),
            200,['Pragma'=>'no-cache']);
    }

    public function consent(mixed $ticket): array
    {
        $error = 'Запрос на подключение недействителен или устарел. Начни подключение заново.';
        Problem::check(is_string($ticket) && strlen($ticket)<=16384,$error,400);
        try {
            $data = $this->box('consent')->read($ticket);
        } catch (Problem) {
            throw new Problem($error,400);
        }
        Problem::check($data['expires']>time(),$error,400);
        return $data;
    }

    private function callback(array $data, array $result): string
    {
        $url = $data['redirect'];
        return $url.(str_contains($url,'?')?'&':'?')
            .http_build_query($result+['iss'=>$this->origin,'state'=>$data['state']],'','&',PHP_QUERY_RFC3986);
    }

    public function preview(array $data, array $viewer): array
    {
        return ['client'=>$data['name'],'redirect'=>$data['redirect'],'offline'=>$data['offline'],'refresh'=>$data['refresh'],
            'deny'=>$this->callback($data,['error'=>'access_denied']),'budget'=>$viewer['title'],'profile'=>$viewer['name'],
            'context'=>['member'=>$viewer['member'],'access'=>$viewer['access_id'],'generation'=>$viewer['generation']]];
    }

    public function approve(Connection $db, array $p, array $viewer): array
    {
        $data = $p['oauth'];
        $owner = $viewer['member'];
        // A consent page opened before the upgrade can still submit the old checkbox.
        $duration = array_key_exists('duration',$p) ? $p['duration'] :
            ($data['offline'] || ($p['renew']??false)===true ? '30d' : 'once');
        Problem::check($duration==='once' ? !$data['offline'] :
            $data['refresh'] && in_array($duration,['30d','180d','until_revoked'],true),'Проверь срок доступа.');
        $db->executeStatement('DELETE FROM api_keys WHERE member=? AND id IN (
            SELECT key_id FROM oauth_grants WHERE expires<=clock_timestamp())',[$owner]);
        Problem::check(in_array($p['catalogWrites']??[],[[],['create']],true),'Проверь права справочников.');
        $key = (new ApiKeys($db))->issue([
            'owner'=>$owner,'name'=>'OAuth · '.mb_substr($data['name'],0,58).' · '.bin2hex(random_bytes(4)),
            'scope'=>$p['scope']??'identity','writes'=>$p['writes']??[],'catalogWrites'=>$p['catalogWrites']??[],
        ],$viewer);
        $code = bin2hex(random_bytes(32));
        $inserted = $db->executeStatement('INSERT INTO oauth_grants
            (key_id,consent,client,resource,redirect_uri,challenge,duration,code_digest)
            VALUES(?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
            [$key['id'],hash('sha256',base64_decode($p['ticket'],true)),$data['client'],$data['resource'],$data['redirect'],
                $data['challenge'],$duration,hash('sha256',$code)]);
        Problem::check($inserted===1,'Этот запрос уже подтверждён. Начни подключение заново.',409);
        return ['redirect'=>$this->callback($data,['code'=>$code])];
    }
}
