<?php
declare(strict_types=1);

use Drengi\{AiClient,Problem,TelegramIntent,TelegramSearch};
use PHPUnit\Framework\TestCase;

final class TelegramIntentTest extends TestCase
{
    private const CHOICES = ['account'=>['private-id'=>'Наличные'],'asset'=>['eur'=>'EUR'],
        'category'=>['food'=>'Продукты'],'source'=>['pay'=>'Зарплата']];

    private function parse(array $patch, string $finish='stop', string $text='Посмотри', array $choices=self::CHOICES,
        array $draft=['kind'=>'expense','when'=>'2026-03-04 18:20:35']): array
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
        return TelegramIntent::suggest($client,$text,$choices,$draft,'2026-03-05 10:00:00');
    }

    public function testAcceptOnlyFieldsOfOneForm(): void
    {
        self::assertSame(['kind'=>'income','account'=>'private-id','ref'=>'pay','amount'=>'35.2'],
            $this->parse(['kind'=>'income','account'=>1,'ref'=>1,'amount'=>'35.2']));
        self::assertSame(['asset'=>'eur'],$this->parse(['kind'=>'keep','asset'=>1,'assetText'=>'евро'],text:'Евро с карты'));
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

    public function testKeepUnmentionedFieldsOfTheDraft(): void
    {
        self::assertSame(['when'=>'2026-03-04 09:40:00'],$this->parse(['kind'=>'keep','time'=>'09:40:00']));
        self::assertSame(['when'=>'2026-03-01 18:20:35'],$this->parse(['kind'=>'keep','date'=>'2026-03-01']));
        foreach ([null,'евро','1,70'] as $quote) {
            self::assertSame(['amount'=>'1.70'],$this->parse(
                ['kind'=>'keep','amount'=>'1.70','asset'=>1,'assetText'=>$quote],text:'1,70 с Revolut'));
        }
        self::assertSame(['toAsset'=>'eur'],$this->parse(['kind'=>'keep','toAsset'=>1,'toAssetText'=>'€'],text:'Получил 5 €'));
        self::assertSame(['asset'=>''],$this->parse(['kind'=>'keep','asset'=>0],text:'Другая валюта'));
    }

    public function testRecipientCorrectionDoesNotMirrorTheNewAmountOntoTheDebit(): void
    {
        $draft = ['kind'=>'transfer','amount'=>'100','asset'=>'USD','received'=>'100','toAsset'=>'USD'];
        $echo = ['kind'=>'keep','amount'=>'89.10','received'=>'89.10','asset'=>1,'assetText'=>'евро','toAsset'=>1,'toAssetText'=>'евро'];
        self::assertSame(['received'=>'89.10','toAsset'=>'eur'],
            $this->parse($echo,text:'Валюта получателя евро, пришло 89,10',draft:$draft));
        self::assertSame(['amount'=>'89.10','received'=>'89.10','asset'=>'eur','toAsset'=>'eur'],
            $this->parse($echo,text:'Списали 89,10 евро и зачислили 89,10 евро',draft:$draft));
    }

    public function testGenericCardRequiresAChoiceEvenIfTheModelPicksOne(): void
    {
        $choices = ['account'=>['cash'=>'Наличные','one'=>'Банк › Карта для покупок','two'=>'Банк › Карта для зарплаты']]+self::CHOICES;
        $parse = fn($number,$text)=>$this->parse(['kind'=>'keep','account'=>$number],text:$text,choices:$choices);
        foreach ([1,2,3] as $guess) {
            self::assertSame(['account'=>''],$parse($guess,'Кофе с карты четыре евро'));
        }
        self::assertSame(['account'=>''],$parse(2,'На карту банка'));
        self::assertSame(['account'=>'one'],$parse(2,'Кофе с карты для покупок'));
        self::assertSame(['account'=>'two'],$parse(3,'Платил с зарплатной карты'));
    }

    public function testIncomeHasOneReceivingAccount(): void
    {
        self::assertSame(['kind'=>'income','account'=>'private-id'],$this->parse(['kind'=>'income','toAccount'=>1]));
        self::assertSame(['kind'=>'income','account'=>''],$this->parse(['kind'=>'income','account'=>0,'toAccount'=>1]));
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

    public function testLongPickerUsesOnlyTheQueryAndSearchesBeyondThePromptLimit(): void
    {
        $client = new AiClient(['token'=>'fixture']+AiClient::DEFAULTS,
            static function ($url,$token,$body) {
                self::assertSame('picker_search',$body['response_format']['json_schema']['name']);
                $input = json_decode($body['messages'][1]['content'],true);
                self::assertSame(['kind','words'],array_keys($input));
                $groups = match ($input['words']) {
                    ['Лев','Лия']=>[['Лев'],['Лия','Лиа']],
                    ['Кэш. Иры']=>[['нал Ирины']],
                };
                return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(compact('groups'))]]]];
            });
        $options = array_fill(1,64,str_repeat('я',50));
        self::assertTrue(TelegramSearch::fitsPrompt($options));
        self::assertFalse(TelegramSearch::fitsPrompt($options+['extra'=>'x']));
        $options[1] .= 'я';
        self::assertFalse(TelegramSearch::fitsPrompt($options));
        $options[10] = 'Мои счета / Нал Иры';
        $options[11] .= str_repeat('я',50);
        $found = TelegramSearch::assist($client,'счёт',['Кэш. Иры'],$options);
        self::assertSame(['10'],$found['ids']);
        $tags = array_fill(1,300,'Другие')+['lev'=>'Семья / Лев','lia'=>'Семья / Лиа'];
        $found = TelegramSearch::assist($client,'теги',['Лев и Лия'],$tags);
        self::assertSame(['lev','lia'],$found['unique']);
        self::assertSame([],TelegramSearch::find($tags+['duplicate'=>'Поездка / Лиа'],[['Лиа']])['unique']);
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
