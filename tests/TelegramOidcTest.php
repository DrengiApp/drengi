<?php
declare(strict_types=1);

use Drengi\{Problem,TelegramOidc};
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TelegramFixture.php';

final class TelegramOidcTest extends TestCase
{
    private const REDIRECT = 'https://drengi.example.com/auth/telegram';
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    public function testAuthorizationCodeAndPkce(): void
    {
        $secret = bin2hex(random_bytes(24));
        $transport = TelegramFixture::transport('100','1234123412341234123','Ира');
        $http = static function (string $url, array $options) use ($secret,$transport) {
            if ($url==='https://oauth.telegram.org/token') {
                self::assertSame('',$options[CURLOPT_ENCODING]??null);
                self::assertSame(['Authorization: Basic '.base64_encode('100:'.$secret)],$options[CURLOPT_HTTPHEADER]);
                parse_str($options[CURLOPT_POSTFIELDS],$params);
                self::assertSame(['grant_type'=>'authorization_code','code'=>'a&b+c','redirect_uri'=>self::REDIRECT,
                    'client_id'=>'100','code_verifier'=>self::VERIFIER],$params);
            } else {
                self::assertSame([CURLOPT_ENCODING=>''],$options);
            }
            return $transport($url);
        };
        $oidc = new TelegramOidc('100',$secret,self::REDIRECT,$http);
        $url = $oidc->url('one-time',self::VERIFIER);
        self::assertStringStartsWith('https://oauth.telegram.org/auth?',$url);
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        self::assertSame(['client_id'=>'100','redirect_uri'=>self::REDIRECT,'response_type'=>'code',
            'scope'=>'openid profile','state'=>'one-time','code_challenge_method'=>'S256',
            'code_challenge'=>'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'],$query);
        self::assertSame(['sub'=>'1234123412341234123','name'=>'Ира','firstName'=>'Ира','username'=>'','chatId'=>9876543210],$oidc->exchange('a&b+c',self::VERIFIER));
    }

    private function provider(string $jwt, ?array $keys=null): TelegramOidc
    {
        return new TelegramOidc('100','fixture',self::REDIRECT,static fn(string $url)=>[200,json_encode(
            str_ends_with($url,'/token') ? ['id_token'=>$jwt] : ['keys'=>$keys??[TelegramFixture::jwk()]])]);
    }

    public function testSuggestedBudgetName(): void
    {
        foreach ([
            [['name'=>"Ира\u{a0}Нова"],'Ира'],
            [['name'=>'Анна Мария Нова','given_name'=>" Анна \u{202e}Мария "],'Анна Мария'],
            [['name'=>'Ира Нова','given_name'=>[]],'Ира'],
        ] as [$claims,$expected]) {
            $profile = $this->provider(TelegramFixture::token($claims))->exchange('code',self::VERIFIER);
            self::assertSame($expected,$profile['firstName']);
            self::assertSame($claims['name'],$profile['name']);
        }
    }

    public function testOnlySubjectIdentifiesTheAccount(): void
    {
        $claims = ['name'=>"\n\u{202e}",'preferred_username'=>'example','id'=>123,'phone_number'=>'ignored'];
        $oidc = $this->provider(TelegramFixture::token($claims));
        self::assertSame(['sub'=>'test-sub','name'=>'','firstName'=>'','username'=>'example','chatId'=>123],$oidc->exchange('code',self::VERIFIER));
        foreach (['bad/name',"example\n",'@bad',['name']] as $username) {
            $token = TelegramFixture::token(['name'=>" И\u{202e}ра ",'preferred_username'=>$username,'picture'=>'ignored']);
            self::assertSame(['sub'=>'test-sub','name'=>'Ира','firstName'=>'Ира','username'=>'','chatId'=>null],
                $this->provider($token)->exchange('code',self::VERIFIER));
        }
        foreach ([null,-2,0,'123e4',true,1.5,'10000000000000000'] as $id) {
            $result = $this->provider(TelegramFixture::token(['sub'=>'123','id'=>$id]))->exchange('code',self::VERIFIER);
            self::assertNull($result['chatId']);
        }
        self::assertSame('', $this->provider(TelegramFixture::token([]))->exchange('code',self::VERIFIER)['name']);
    }

    private function refused(TelegramOidc $oidc, int $status=403): void
    {
        try {
            $oidc->exchange('code',self::VERIFIER);
            self::fail('Недействительный ответ принят.');
        } catch (Problem $e) {
            self::assertSame($status,$e->getCode());
            self::assertStringNotContainsString('fixture',$e->getMessage());
        }
    }

    public function testRejectsWrongSignatureKeyAlgorithmOrClaims(): void
    {
        $jwt = TelegramFixture::token([]);
        $this->refused($this->provider(substr($jwt,0,-12).'AAAAAAAAAAAA'));
        $this->refused($this->provider(TelegramFixture::token([],'RS256','unknown')));
        $this->refused($this->provider(TelegramFixture::token([],'RS384'),[['alg'=>'RS384']+TelegramFixture::jwk()]));
        foreach ([
            ['iss'=>'https://drengi.example.com'],['aud'=>'101'],['azp'=>'101'],['exp'=>time()-1],['exp'=>null],
            ['iat'=>time()+60,'nbf'=>time()-1],['iat'=>time()-601],['iat'=>null],['sub'=>null],['sub'=>123],
            ['sub'=>''],['sub'=>str_repeat('x',256)],['sub'=>"a\0b"],
        ] as $claims) {
            $this->refused($this->provider(TelegramFixture::token($claims)));
        }
    }

    public function testRejectsRedirectsLargeAndInvalidResponses(): void
    {
        foreach ([[302,'fixture'],[500,'fixture'],[200,'fixture'],[200,str_repeat(' ',65536).'{}']] as $reply) {
            $this->refused(new TelegramOidc('100','fixture',self::REDIRECT,static fn()=>$reply),502);
        }
    }
}
