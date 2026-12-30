<?php
declare(strict_types=1);

namespace Drengi;

use Firebase\JWT\{JWK,JWT};

final readonly class TelegramOidc
{
    private const ISSUER = 'https://oauth.telegram.org';
    private const LIMIT = 65536;
    private const INVALID = 'Не удалось подтвердить вход через Telegram. Начни вход заново.';
    private const UNAVAILABLE = 'Не удалось связаться с Telegram. Повтори попытку позже.';

    public function __construct(private string $clientId, #[\SensitiveParameter] private string $secret,
        private string $redirectUri, private \Closure $http=self::send(...)) {}

    public function url(string $state, #[\SensitiveParameter] string $verifier): string
    {
        return self::ISSUER.'/auth?'.http_build_query([
            'client_id'=>$this->clientId,'redirect_uri'=>$this->redirectUri,'response_type'=>'code',
            'scope'=>'openid profile','state'=>$state,'code_challenge_method'=>'S256',
            'code_challenge'=>JWT::urlsafeB64Encode(hash('sha256',$verifier,true)),
        ],'','&',PHP_QUERY_RFC3986);
    }

    private static function send(string $url, #[\SensitiveParameter] array $options): array
    {
        $curl = curl_init($url);
        $body = '';
        curl_setopt_array($curl,$options+[
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,
            CURLOPT_MAXFILESIZE=>self::LIMIT,
            // Bound chunked responses even when the server omits Content-Length.
            CURLOPT_WRITEFUNCTION=>static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body)+strlen($chunk)>self::LIMIT) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($curl)) throw new Problem(self::UNAVAILABLE,502);
        return [curl_getinfo($curl,CURLINFO_RESPONSE_CODE),$body];
    }

    private function request(string $path, #[\SensitiveParameter] array $options=[]): array
    {
        // Telegram can send gzip even without an Accept-Encoding header. Limit the decoded JSON in send().
        [$status,$body] = ($this->http)(self::ISSUER.$path,$options+[CURLOPT_ENCODING=>'']);
        Problem::check(!in_array($status,[400,401,403],true),self::INVALID,403);
        Problem::check($status===200 && is_string($body) && strlen($body)<=self::LIMIT,self::UNAVAILABLE,502);
        $data = json_decode($body,true,16);
        Problem::check(is_array($data),self::UNAVAILABLE,502);
        return $data;
    }

    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        Problem::check($code!=='' && strlen($code)<=4096,self::INVALID,403);
        $tokens = $this->request('/token',[
            CURLOPT_HTTPHEADER=>['Authorization: Basic '.base64_encode($this->clientId.':'.$this->secret)],
            CURLOPT_POSTFIELDS=>http_build_query(['grant_type'=>'authorization_code','code'=>$code,
                'redirect_uri'=>$this->redirectUri,'client_id'=>$this->clientId,'code_verifier'=>$verifier]),
        ]);
        $jwt = $tokens['id_token']??null;
        Problem::check(is_string($jwt) && $jwt!=='' && strlen($jwt)<=16384,self::INVALID,403);
        $keys = $this->request('/.well-known/jwks.json')['keys']??null;
        Problem::check(is_array($keys) && array_is_list($keys),self::UNAVAILABLE,502);
        // Telegram also publishes keys for optional signing algorithms. Only accept its default.
        $keys = array_filter($keys,static fn($k)=>($k['kty']??null)==='RSA' && ($k['alg']??null)==='RS256'
            && is_string($k['kid']??null) && $k['kid']!=='' && ($k['use']??'sig')==='sig'
            && (!isset($k['key_ops']) || (is_array($k['key_ops']) && in_array('verify',$k['key_ops'],true))));
        try {
            $claims = JWT::decode($jwt,JWK::parseKeySet(compact('keys')));
        } catch (\UnexpectedValueException|\DomainException|\InvalidArgumentException|\TypeError|\ValueError) {
            throw new Problem(self::INVALID,403);
        }
        $now = time();
        Problem::check(($claims->iss??null)===self::ISSUER && ($claims->aud??null)===$this->clientId
            && ($claims->azp??$this->clientId)===$this->clientId
            && is_int($claims->exp??null) && $claims->exp>$now
            && is_int($claims->iat??null) && $claims->iat<=$now && $claims->iat>=$now-600
            && is_string($claims->sub??null) && preg_match('/^[!-~]{1,255}$/D',$claims->sub)===1,self::INVALID,403);

        $clean = static fn($v)=>is_string($v) ? trim(mb_substr(preg_replace('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u','',$v),0,80)) : '';
        $name = $clean($claims->name??null);
        $firstName = $clean($claims->given_name??null);
        if (!preg_match('/\S/u',$firstName)) $firstName = preg_split('/\s+/u',$name,2,PREG_SPLIT_NO_EMPTY)[0]??'';
        $username = $claims->preferred_username??null;
        if (!is_string($username) || !preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$username)) $username = '';
        $id = $claims->id??null;
        $chat = (is_int($id) || is_string($id)) && preg_match('/^[1-9]\d{0,15}$/D',(string)$id) && $id<=4503599627370495;
        return ['sub'=>$claims->sub,'name'=>$name,'firstName'=>$firstName,'username'=>$username,'chatId'=>$chat ? (int)$id : null];
    }
}
