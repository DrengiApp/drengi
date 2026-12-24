<?php
declare(strict_types=1);

use Drengi\{AiClient,Problem,TelegramIntent};
use PHPUnit\Framework\TestCase;

final class TelegramIntentTest extends TestCase
{
    private const CHOICES = ['account'=>['private-id'=>'Наличные'],'asset'=>['eur'=>'EUR'],
        'category'=>['food'=>'Продукты'],'source'=>['pay'=>'Зарплата']];

    private function parse(array $patch, string $finish='stop'): array
    {
        $client = new AiClient(['token'=>'fixture']+AiClient::DEFAULTS,
            static function ($url,$token,$body) use ($patch,$finish) {
                self::assertSame('https://api.openai.com/v1/chat/completions',$url);
                self::assertSame('fixture',$token);
                self::assertSame('gpt-6-luna',$body['model']);
                self::assertSame('none',$body['reasoning_effort']);
                $schema = $body['response_format']['json_schema'];
                self::assertTrue($schema['strict']);
                self::assertFalse($body['store']);
                self::assertStringNotContainsString('private-id',json_encode($body['messages']));
                $values = $patch+array_fill_keys($schema['schema']['required'],null);
                return ['choices'=>[['finish_reason'=>$finish,'message'=>['content'=>json_encode($values)]]]];
            });
        return TelegramIntent::suggest($client,'Посмотри',self::CHOICES,['kind'=>'expense'],'2026-03-05 10:00:00');
    }

    public function testAcceptOnlyFieldsOfOneForm(): void
    {
        self::assertSame(['kind'=>'income','account'=>'private-id','ref'=>'pay','amount'=>'35.2'],
            $this->parse(['kind'=>'income','account'=>1,'ref'=>1,'amount'=>'35.2']));
        self::assertSame(['asset'=>'eur'],$this->parse(['kind'=>'keep','asset'=>1]));
        self::assertSame(['account'=>''],$this->parse(['kind'=>'keep','account'=>0]));
        foreach ([['apply'=>true],['account'=>-1],['asset'=>'1'],['ref'=>2],['amount'=>2.3],
            ['note'=>"\u{202e}"],['kind'=>'multiple'],['kind'=>'unclear'],['kind'=>'confirm'],['kind'=>'keep']] as $bad) {
            try {
                $this->parse($bad+['kind'=>'expense']);
                self::fail('Unexpected model output accepted');
            } catch (Problem $e) { self::assertSame(422,$e->getCode()); }
        }
        $this->expectException(Problem::class);
        $this->parse(['kind'=>'expense','amount'=>'12'],'length');
    }

    public function testGeneratedNoteStartsWithACapitalAndPreservesNames(): void
    {
        foreach (['  ёлка и подарки  '=>'Ёлка и подарки','«кофе» в IKEA'=>'«Кофе» в IKEA',
            'iPhone на замену'=>'iPhone на замену',''=>''] as $raw=>$expected) {
            self::assertSame(['note'=>$expected],$this->parse(['kind'=>'keep','note'=>$raw]));
        }
    }

    public function testOtherModelsAndProvidersReceiveNoReasoningOption(): void
    {
        foreach ([['base'=>'https://drengi.example.com/v1'],['model'=>'gpt-5.4-mini']] as $custom) {
            $client = new AiClient($custom+['token'=>'fixture']+AiClient::DEFAULTS,
                static function ($url,$token,$body) {
                    self::assertArrayNotHasKey('reasoning_effort',$body);
                    return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>'{"kind":"expense"}']]]];
                });
            self::assertSame(['kind'=>'expense'],$client->extract('test',[],[]));
        }
    }

    public function testCustomEndpointAndVoiceUpload(): void
    {
        $base = 'https://drengi.example.com:8443/models/v1/';
        $client = new AiClient(['token'=>'fixture','base'=>$base,'voice'=>'voice-model'],
            static function ($url,$token,$body) use ($base) {
                self::assertSame($base.'audio/transcriptions',$url);
                self::assertSame('voice-model',$body['model']);
                self::assertSame('voice.ogg',$body['file']->postname);
                self::assertStringContainsString('Наличные. EUR.',$body['prompt']);
                self::assertStringNotContainsString('private-id',$body['prompt']);
                self::assertStringNotContainsString('Зарплата',$body['prompt']);
                return ['text'=>' тест '];
            });
        self::assertSame('тест',TelegramIntent::transcribe($client,'OggS'.str_repeat('x',10),self::CHOICES));
        foreach (['http://drengi.example.com','https://127.0.0.1','https://[::1]','https://localhost',
            $base.'../x',$base.'?key=test','https://user:pass@drengi.example.com','https://drengi.example.com:65536'] as $url) {
            try {
                AiClient::base($url);
                self::fail('Invalid URL accepted');
            } catch (Problem $e) { self::assertSame(422,$e->getCode()); }
        }
        $this->expectException(Problem::class);
        $client->transcribe('invalid');
    }
}
