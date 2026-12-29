<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Database,DebtComparison,DebtLedger,DebtLinks,DebtMessage,DebtProtocol,DebtView,DebtWorker,Problem,SecretBox};
use PHPUnit\Framework\TestCase;

final class DebtLinksTest extends TestCase
{
    private Connection $db;
    private const A='https://drengi.example.com';
    private const B='https://second.drengi.example.com';
    private const WHEN='2025-10-26T01:30:00Z';
    private const REQUEST='11111111-2222-4444-aaaa-555555555555';

    private function book(string $book,callable $action): mixed
    {
        return Database::inBook($this->db,$book,$action,true,$book==='personal'?'me':'u2');
    }

    protected function setUp(): void
    {
        $this->db=Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        foreach (['personal','other'] as $book) {
            $this->book($book,static function(Connection $db) use ($book) {
                $db->executeStatement("INSERT INTO objects(book,id,name,kind,debt,position) VALUES
                    (?,'loan-folder','Папка','folder',true,30),(?,'loan','Личное имя','account',true,31)",[$book,$book]);
                $db->executeStatement("UPDATE objects SET parent='loan-folder' WHERE id='loan'");
                $db->executeStatement("INSERT INTO assets(book,id,code,name,scale,crypto,hidden,position,instrument)
                    SELECT ?,'loan-unit','EUR','евро',2,false,false,50,id FROM instruments WHERE legacy='EUR'",[$book]);
                $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,minor,note,tags)
                    VALUES (?,'private-op','2025-10-26 02:30:00',?,'Europe/Berlin','transfer','loan','loan-unit',?,'Приватная заметка','{}')",
                    [$book,self::WHEN,$book==='personal'?10000:-10000]);
            });
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->db) || $this->db->fetchOne('SELECT current_database()')!=='drengi_test') return;
        foreach (['personal','other'] as $book) {
            $this->book($book,static function(Connection $db) {
                $db->executeStatement("DELETE FROM entries WHERE account='loan'");
                $db->executeStatement("DELETE FROM objects WHERE id IN ('loan','loan-folder')");
                $db->executeStatement("DELETE FROM assets WHERE id IN ('loan-unit','loan-em')");
            });
        }
    }

    private function command(string $book,string $action,array $p=[]): array
    {
        return $this->book($book,static fn(Connection $db)=>(new DebtLinks($db,self::A))->change(
            $p+['action'=>$action,'account'=>'loan','scope'=>'history']));
    }

    private function compare(string $book): array
    {
        return $this->book($book,static function(Connection $db) {
            $links=new DebtLinks($db,self::A);
            $link=$links->row('loan');
            $other=$links->peer($link);
            $r=DebtComparison::compare((new DebtLedger($db,$link))->read(),$other,self::WHEN,true);
            return $r+['link'=>$link['id'],'quote'=>DebtLedger::quote($r,$link['id']),'other'=>$other];
        });
    }

    private function rejected(callable $action): void
    {
        try {
            $action();
            self::fail('Expected rejection');
        } catch (Problem $p) {
            self::assertGreaterThanOrEqual(400,$p->getCode());
        }
    }

    public function testBusyPeerDoesNotConsumeInvitation(): void
    {
        $code=$this->command('personal','invite')['code'];
        Database::inBook(Database::open(),'personal',function() use ($code) {
            try {
                $this->command('other','join',compact('code'));
                self::fail('Expected a busy peer');
            } catch (Problem $e) {
                self::assertSame(409,$e->getCode());
                self::assertStringContainsString('Встречный счёт занят',$e->getMessage());
            }
        },true);
        $this->command('other','join',compact('code'));
        self::assertTrue($this->compare('other')['equal']);
    }

    public function testScopeEqualityStampAndIndependentHistory(): void
    {
        $this->rejected(fn()=>$this->command('personal','invite',['account'=>'bank']));
        $code=$this->command('personal','invite')['code'];
        $this->rejected(fn()=>$this->command('personal','join',['account'=>'friend','code'=>$code]));
        $this->rejected(fn()=>$this->command('other','join',['scope'=>'notes','code'=>str_replace('link1-history-','link1-notes-',$code)]));
        $this->command('other','join',compact('code'));
        $this->rejected(fn()=>$this->command('personal','join',['account'=>'friend','code'=>$code]));
        $this->rejected(fn()=>$this->command('other','invite'));
        $r=$this->compare('personal');
        self::assertTrue($r['equal']);
        $row=$r['other']['rows'][0];
        self::assertSame(['asset','wall','moment','minor'],array_keys($row));
        self::assertSame(self::WHEN,$row['moment']);
        self::assertSame('2025-10-26 02:30:00',$row['wall']);
        self::assertNotSame('loan-unit',$row['asset']);
        $decision=['request'=>self::REQUEST]+array_intersect_key($r,array_flip(['link','through','quote']));
        $this->command('personal','stamp',$decision);
        $this->command('personal','stamp',$decision);
        self::assertCount(1,$this->compare('other')['marks']);
        $this->book('other',fn($db)=>$db->executeStatement("UPDATE entries SET minor=-9900 WHERE account='loan'"));
        $now=$this->compare('personal');
        self::assertFalse($now['equal']);
        self::assertTrue($now['marks'][0]['changed']);
        self::assertSame('10000',$now['marks'][0]['amounts'][0]['minor']);
        $this->rejected(fn()=>$this->command('personal','stamp',['request'=>'11111111-2222-4444-aaaa-555555555556']+$decision));
        $this->command('other','disconnect',['link'=>$this->compare('other')['link']]);
        $this->rejected(fn()=>$this->compare('personal'));
        $this->book('personal',fn($db)=>self::assertSame(1,$db->fetchOne('SELECT count(*) FROM debt_marks')));
        $this->book('other',fn($db)=>self::assertSame(0,$db->fetchOne('SELECT count(*) FROM debt_marks')));
        $code=$this->command('personal','invite',['scope'=>'notes'])['code'];
        $this->command('other','join',['scope'=>'notes','code'=>$code]);
        self::assertSame('Приватная заметка',$this->compare('other')['other']['rows'][0]['note']);
        self::assertTrue($this->compare('other')['marks'][0]['previous']);
        $this->book('other',fn($db)=>$db->executeStatement("UPDATE objects SET hidden=true WHERE id='loan-folder'"));
        $this->rejected(fn()=>$this->compare('personal'));
    }

    public function testZeroConfirmationAndAmountsThatChangedTogether(): void
    {
        $invite=$this->command('personal','invite');
        $this->command('other','join',['code'=>$invite['code']]);
        $v=$this->compare('personal');
        $p=['account'=>'loan','link'=>$invite['id'],'through'=>'2025-01-01T00:00:00Z','from'=>'2025-01-01','to'=>'2025-12-31'];
        $view=$this->book('personal',fn($db)=>(new DebtView($db,self::A,'UTC'))->show($p));
        self::assertTrue($view['equal']);
        $this->command('personal','stamp',$p+['request'=>self::REQUEST,'quote'=>$view['quote']]);
        self::assertSame([],$this->compare('other')['marks'][0]['amounts']);
        foreach (['personal','other'] as $book) {
            $this->book($book,fn($db)=>$db->executeStatement("UPDATE entries SET minor=minor*2 WHERE account='loan'"));
        }
        self::assertTrue($this->compare('personal')['equal']);
        $this->rejected(fn()=>$this->command('personal','stamp',['link'=>$invite['id'],'through'=>self::WHEN,
            'quote'=>$v['quote'],'request'=>'11111111-2222-4444-aaaa-555555555556']));
        self::assertCount(1,$this->compare('personal')['marks']);
    }

    public function testViewExportAndSharedPairsAcrossScales(): void
    {
        $invite=$this->command('personal','invite');
        $other=$this->command('other','join',['code'=>$invite['code']]);
        $this->book('other',static function(Connection $db) {
            $db->executeStatement("INSERT INTO assets(book,id,code,name,scale,crypto,hidden,position)
                VALUES (current_setting('drengi.book'),'loan-em','EM','Эм',5,false,false,51)");
            $db->executeStatement("UPDATE entries SET asset='loan-em',minor=minor*1000 WHERE account='loan'");
        });
        $p=['account'=>'loan','link'=>$invite['id'],'through'=>self::WHEN,'from'=>'2025-10-26','to'=>'2025-10-26'];
        $view=new DebtView($this->db,self::A,'Europe/Berlin');
        $read=fn($f)=>Database::inBook($this->db,'personal',$f);
        $r=$read(fn()=>$view->show($p));
        self::assertFalse($read(fn()=>$view->listing())[0]['equal']);
        self::assertSame(2,$r['total']);
        self::assertSame('peer',$r['rows'][0]['side']);
        self::assertArrayNotHasKey('line',$r['rows'][0]);
        self::assertSame('Приватная заметка',$r['rows'][1]['line']['note']);
        $a=$r['balances'][0]['own']['key'];
        $b=$r['balances'][1]['peer']['key'];
        $join=['pairs'=>[['own'=>$a,'peer'=>$b]]]+$r['mapping']+$p;
        $this->command('personal','currencies',$join);
        $this->rejected(fn()=>$this->command('personal','currencies',$join));
        self::assertFalse($read(fn()=>$view->listing())[0]['equal']);
        $q=['link'=>$other['id']]+$p;
        $their=$this->book('other',fn()=>$view->show($q));
        self::assertSame([],$their['mapping']['pairs']);
        self::assertSame($join['pairs'],$their['mapping']['proposals']);
        $this->command('other','currencies',['pairs'=>[['own'=>$b,'peer'=>$a]]]+$their['mapping']+$q);
        self::assertTrue($read(fn()=>$view->listing())[0]['equal']);
        self::assertTrue($this->compare('other')['equal']);
        $export=$p+['format'=>'csv','snapshot'=>$read(fn()=>$view->show($p))['snapshot']];
        $file=$read(fn()=>$view->download($export,'personal'));
        ob_start();
        $file->sendContent();
        $csv=ob_get_clean();
        self::assertStringContainsString('100.00000',$csv);
        self::assertStringNotContainsString('Приватная',$csv);
        self::assertStringNotContainsString('EUR',$csv);
        $this->book('other',fn($db)=>$db->executeStatement("UPDATE entries SET minor=minor+1 WHERE account='loan'"));
        $this->rejected(fn()=>$read(fn()=>$view->download($export,'personal')));
        $this->command('other','disconnect',['link'=>$other['id']]);
    }

    public function testTwoOriginsCallbackRefreshAndRevocation(): void
    {
        $a=new DebtProtocol($this->db,self::A,new SecretBox(random_bytes(32)));
        $b=new DebtProtocol($this->db,self::B,new SecretBox(random_bytes(32)));
        $code=$this->command('personal','invite')['code'];
        $ticket=substr($code,-64);
        $this->book('other',fn()=>$b->begin('loan',self::A,$ticket,'history'));
        $send=function($url,$key,$p) use ($a,$b) {
            self::assertFalse($this->db->isTransactionActive());
            try {
                return ($url===self::A?$a:$b)->receive('Bearer '.$key,$p);
            } catch (Problem $e) {
                DebtProtocol::failure($url,$e->getCode(),DebtProtocol::error($url,$e));
            }
        };
        $run=function(string $book,?Closure $transport=null) use ($a,$b,$send) {
            $this->book($book,fn($db)=>$db->executeStatement("UPDATE debt_links SET due=now()-interval '1 hour'"));
            $worker=new DebtWorker($this->db,$book==='personal'?$a:$b,$transport??$send);
            self::assertTrue($worker->process());
        };
        $lose=function($url,$key,$p) use ($send) {
            $send($url,$key,$p);
            throw new Problem('Ответ потерялся.',502);
        };
        $run('other',$lose);
        $run('other');
        $run('personal',$lose);
        $run('other'); // A is still verifying the link.
        $this->book('other',fn($db)=>self::assertNull($db->fetchOne('SELECT checked FROM debt_links')));
        $run('personal');
        $run('personal');
        $run('other');
        $r=$this->compare('other');
        self::assertTrue($r['equal']);
        $this->book('other',static function(Connection $db) {
            $summary=json_decode($db->fetchOne('SELECT summary FROM debt_links'),true,8,JSON_THROW_ON_ERROR);
            self::assertSame([],$summary['rows']);
            self::assertTrue((new DebtView($db,self::B,'UTC'))->listing()[0]['equal']);
        });
        self::assertArrayNotHasKey('note',$r['other']['rows'][0]);
        $this->command('other','stamp',['request'=>self::REQUEST]+array_intersect_key($r,array_flip(['link','through','quote'])));
        $run('other');
        $run('personal');
        self::assertSame('peer',$this->compare('personal')['marks'][0]['side']);
        $run('other',static function($url,$key,$p) use ($send) {
            $reply=$send($url,$key,$p);
            self::assertSame('unchanged',$reply['kind']);
            self::assertSame($p['revision'],$reply['revision']);
            return $reply;
        });
        $run('other',fn()=>throw new Problem('Сбой локального чтения.',410));
        self::assertTrue($this->compare('other')['equal']);
        $run('other',fn()=>throw new Problem('Нет связи.',502));
        self::assertTrue($this->compare('other')['equal']);
        $this->command('personal','disconnect',['link'=>$this->compare('personal')['link']]);
        $run('other');
        $this->rejected(fn()=>$this->compare('other'));
    }

    public function testBalanceOnlyNeverExposesHistoryOrUsesDifferentInstants(): void
    {
        $invite=$this->command('personal','invite',['scope'=>'balances']);
        $this->rejected(fn()=>$this->command('other','join',['code'=>$invite['code']]));
        $this->command('other','join',['scope'=>'balances','code'=>$invite['code']]);
        $view=new DebtView($this->db,self::A,'UTC');
        $q=['account'=>'loan','link'=>$invite['id']];
        $data=$this->book('personal',fn()=>$view->show($q));
        self::assertTrue($data['equal']);
        self::assertNull($data['quote']);
        self::assertNull($data['since']);
        self::assertSame([],$data['marks']);
        self::assertArrayNotHasKey('rows',$data);
        $this->rejected(fn()=>$this->book('personal',fn()=>$view->show($q+['through'=>self::WHEN])));
        $this->rejected(fn()=>$this->book('personal',fn()=>$view->peerPage($q,0,10)));
        $this->rejected(fn()=>$this->command('personal','stamp',$q+['request'=>self::REQUEST,'through'=>self::WHEN,
            'quote'=>str_repeat('a',64)]));
        $this->book('personal',static function($db) use ($q) {
            $links=new DebtLinks($db,self::A);
            $link=$links->row($q['account']);
            $then=$links->peer($link,'2025-01-01T00:00:00Z');
            self::assertSame([],$then['assets']);
            self::assertSame([],$then['rows']);
            $mine=(new DebtLedger($db,$link))->read(balanceAt:$then['asOf']);
            self::assertTrue(DebtComparison::compare($mine,$then,$then['asOf'])['equal']);
        });
    }

    public function testForeignInputIsNeverTrusted(): void
    {
        self::assertSame(2,DebtProtocol::version([3,2,1]));
        $this->rejected(fn()=>DebtProtocol::version([1]));
        foreach (['http://drengi.example.com','https://127.0.0.1','https://example.com/private','https://example.org:80'] as $url) {
            self::assertFalse(DebtLinks::publicOrigin($url));
        }
        $data=$this->book('personal',fn($db)=>(new DebtLedger($db,['id'=>'abc','account'=>'loan','scope'=>'notes','mapping'=>'[]']))->read());
        $data['assets']=array_values($data['assets']);
        DebtMessage::snapshot($data,true);
        $this->rejected(fn()=>DebtMessage::snapshot($data,false));
        $amount=array_intersect_key(array_values($data['assets'])[0],array_flip(['key','code','name','scale']))+['minor'=>'100'];
        $data['marks'][]=['at'=>self::WHEN,'through'=>self::WHEN,'previous'=>false,'amounts'=>[$amount]];
        DebtMessage::snapshot($data,true);
        $data['marks'][0]['amounts'][]=$amount;
        $this->rejected(fn()=>DebtMessage::snapshot($data,true));
        $data['marks'][0]['amounts']=[];
        $data['marks'][0]['through']='2025-10-26T01:30:01Z';
        $this->rejected(fn()=>DebtMessage::snapshot($data,true));
        $data['marks']=[];
        $data['rows'][0]['author']='someone';
        $this->rejected(fn()=>DebtMessage::snapshot($data,true));
    }
}
