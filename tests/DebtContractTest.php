<?php
declare(strict_types=1);

use Drengi\{Database,DebtComparison,DebtMessage,DebtProtocol,Problem,SecretBox};
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

/** The downloadable examples are also live inputs to the protocol client and the balance engine. */
final class DebtContractTest extends TestCase
{
    private object $spec;
    private object $cases;
    private Validator $validator;
    private SecretBox $keys;

    protected function setUp(): void
    {
        $read=static fn($name)=>json_decode(file_get_contents(__DIR__.'/../contracts/settlements-v2'.$name.'.json'),false,32,JSON_THROW_ON_ERROR);
        $this->spec=$read('.schema');
        $this->cases=$read('');
        $this->validator=new Validator();
        $this->keys=new SecretBox(random_bytes(32));
    }

    private function read(object $reply,?string $revision=null,?object $step=null): array
    {
        $from=$reply->origin;
        $a=$from==='https://drengi.example.com';
        $to=$a?'https://peer.drengi.example.com':'https://drengi.example.com';
        $tokens=$this->cases->tokens;
        $client=new DebtProtocol(Database::open(),$to,$this->keys);
        $link=['state'=>'active','origin'=>$from,'scope'=>$reply->scope,'protocol'=>2,
            'box'=>$this->keys->seal(['out'=>$a?$tokens->GA:$tokens->GB]),'revision'=>$revision,'cached'=>$revision!==null];
        return $client->exchange($link,static function($origin,$token,$body) use ($step,$tokens,$reply) {
            if ($step) {
                self::assertSame($reply->origin,$origin);
                self::assertSame($tokens->{$step->token},$token);
                self::assertEquals((array)$step->request,$body);
            }
            return DebtMessage::decode(json_encode($reply,JSON_THROW_ON_ERROR));
        });
    }

    public function testTransportChecksOriginBeforeOpeningAConnection(): void
    {
        $client=new DebtProtocol(Database::open(),'https://drengi.example.com',$this->keys);
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('Проверь адрес другой установки.');
        $client->exchange(['state'=>'active','origin'=>'http://peer.drengi.example.com','scope'=>'history',
            'box'=>$this->keys->seal(['out'=>$this->cases->tokens->GB]),'cached'=>false]);
    }

    public function testPublicDialogue(): void
    {
        $tokens=$this->cases->tokens;
        self::assertSame('https://drengi.example.com/#debt=link1-history-'.$tokens->T,$this->cases->invitation);
        $cache=[];
        foreach ($this->cases->dialogue as $step) {
            $name=$step->id;
            $request=$step->request;
            $reply=$step->response;
            self::assertTrue($this->validator->validate($request,$this->spec)->isValid(),$name);
            if (!is_object($reply)) {
                self::assertSame('keep_snapshot',$step->expect);
                continue;
            }
            self::assertTrue($this->validator->validate($reply,$this->spec)->isValid(),$name);
            $a=$reply->origin==='https://drengi.example.com';
            self::assertSame($request->action==='join'?'T':($a?'GA':'GB'),$step->token,$name);
            if ($step->status!==200) {
                try {
                    if ($reply->error==='unsupported_version') {
                        DebtProtocol::version($request->versions);
                        self::fail('Expected incompatible versions');
                    }
                    DebtProtocol::failure($reply->origin,$step->status,(array)$reply);
                } catch (Problem $e) {
                    if ($reply->error==='unsupported_version') self::assertEquals((array)$reply,DebtProtocol::error($reply->origin,$e));
                    self::assertSame($step->status,$e->getCode(),$name);
                    self::assertSame($reply->retryable,$e->fields['retryable'],$name);
                    self::assertSame($step->expect==='erase_peer_copy',$e->getCode()===410,$name);
                    continue;
                }
            }
            if ($request->action==='read') {
                $saved=$cache[$reply->origin]??null;
                self::assertSame($saved,$request->revision??null,$name);
                $result=$this->read($reply,$saved,$step);
                self::assertSame($step->expect==='reuse_snapshot',$result['data']===null,$name);
                $cache[$reply->origin]=$result['revision'];
                continue;
            }
            $join=$request->action==='join';
            $client=new DebtProtocol(Database::open(),$request->origin,$this->keys);
            $keys=$join?['ticket'=>$tokens->T,'grant'=>$tokens->GB]:['out'=>$tokens->GB,'grant'=>$tokens->GA];
            $link=['state'=>$join?'join':'verify','origin'=>$reply->origin,'box'=>$this->keys->seal($keys),'scope'=>'history'];
            $result=$client->exchange($link,static function($origin,$token,$body) use ($step,$tokens) {
                self::assertSame($step->response->origin,$origin);
                self::assertSame($tokens->{$step->token},$token);
                self::assertEquals((array)$step->request,$body);
                return (array)$step->response;
            });
            self::assertSame($join,isset($result['wait']));
        }
    }

    public function testBalancesInBothDirections(): void
    {
        $data=[];
        foreach ($this->cases->samples as $name=>$reply) {
            self::assertTrue($this->validator->validate($reply,$this->spec)->isValid(),$name);
            $data[$name]=$this->read($reply)['data'];
        }
        foreach ($this->cases->comparisons as $case) {
            foreach ([[$case->a,$case->b],[$case->b,$case->a]] as [$a,$b]) {
                $r=DebtComparison::compare($data[$a],$data[$b],$case->through,true);
                self::assertSame($case->equal,$r['equal'],"$a vs $b");
                self::assertSame($case->since,$r['since'],"$a vs $b");
                self::assertSame($case->changed,$r['marks'][0]['changed']??null,"$a vs $b");
            }
        }
    }

    public function testRejectInvalidSnapshotsAndUnsafeRevocation(): void
    {
        foreach ($this->cases->invalidReplies as $case) {
            self::assertSame($case->schemaValid,$this->validator->validate($case->response,$this->spec)->isValid(),$case->id);
            try {
                $this->read($case->response);
                self::fail($case->id);
            } catch (Problem $e) {
                self::assertSame($case->field,$e->fields['field']);
                self::assertSame($case->error,$e->fields['error']);
                self::assertStringNotContainsString('Private',$e->getMessage());
            }
        }
        $origin='https://peer.drengi.example.com';
        $gone=['origin'=>$origin,'error'=>'link_gone','retryable'=>false];
        foreach ([[],['origin'=>'https://drengi.example.com']+$gone,['retryable'=>true]+$gone,['extra'=>1]+$gone] as $reply) {
            try {
                DebtProtocol::failure($origin,410,$reply);
            } catch (Problem $e) {
                self::assertSame(502,$e->getCode());
            }
        }
    }
}
