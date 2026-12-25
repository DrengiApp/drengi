<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{ApiTransaction,Clock,Database,Editor,Problem,Reports,TimeEdit,TimeFilter};
use PHPUnit\Framework\TestCase;

final class TimeEditTest extends TestCase
{
    private Connection $db;
    private Reports $read;
    private Editor $editor;

    protected function setUp(): void
    {
        $this->db=Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
        $this->read=new Reports($this->db,'Europe/Sofia');
        $this->editor=new Editor($this->db,'Europe/Sofia',session:'fixture');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function entry(string $op,string $wall,string $offset='+03:00',string $account='bank'): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,original,wall,moment,zone,kind,account,asset,ref,minor,note,tags,author)
            VALUES('personal',?,gen_random_uuid(),?,?,'archive','expense',?,'eur','food',-180,'Кофе','{t1}','u2')",
            [$op,$wall,$wall.$offset,$account]);
    }

    private function preview(array $q): array
    {
        return (new TimeEdit($this->db,'Europe/Sofia','fixture'))->preview($q);
    }

    private static function request(): string
    {
        return '418670ae-08d7-484a-9c2c-'.bin2hex(random_bytes(6));
    }

    private function apply(array $plan,?string $request=null): array
    {
        return $this->editor->run('timeChange',['plan'=>$plan,'request'=>$request??self::request()]);
    }

    private function blocked(array $plan,string $code): void
    {
        $version=$this->read->version();
        try {
            $this->apply($plan);
            self::fail('Неожиданно разрешена правка');
        } catch (Problem $e) {
            self::assertSame(409,$e->getCode(),$e->getMessage());
            self::assertSame($code,$e->fields['code']);
        }
        self::assertSame($version,$this->read->version());
    }

    private function freeze(string $account,?string $through): void
    {
        $this->editor->run('settings',compact('account','through')+['reason'=>'Тест сверки',
            'request'=>self::request(),'revision'=>$this->read->version()]);
    }

    private function single(string $id,array $action): array
    {
        return ['rules'=>[['id'=>$id,'expectedVersion'=>(string)$this->read->version($id)]+$action]];
    }

    private function confirm(array $plan): array
    {
        return $plan+['previewToken'=>$this->preview($plan)['previewToken']];
    }

    public function testApiOffsetConfirmsArchiveClockEvenWhenTheInstantMatches(): void
    {
        $this->entry('coffee','2017-01-15 01:00:00','+01:00');
        $old=$this->read->lines('coffee')[0];
        $this->editor->run('save',['op'=>'coffee','request'=>self::request(),'version'=>$this->read->version('coffee'),
            'lines'=>[['id'=>$old['id'],'occurredAt'=>'2017-01-15T01:00:00+01:00']]],
            prepareLines:new ApiTransaction($this->db,'Europe/Sofia'));
        $new=$this->read->lines('coffee')[0];
        self::assertSame($old['original'],$new['original']);
        self::assertSame($old['moment'],$new['moment']);
        self::assertSame('+01:00',$new['zone']);
        self::assertSame(['wall'=>'2017-01-15T01:00:00','recordedZone'=>null,'recordedOffset'=>'+01:00',
            'calculatedOffset'=>false],TimeFilter::details($new));
    }

    public function testResolvingJustTheArchiveMarkerKeepsTheOriginalLinkAndUndoRestoresIt(): void
    {
        $this->entry('coffee','2017-01-15 06:00:15','+01:00');
        $filter=['from'=>'2017-01-15','to'=>'2017-01-15','recordedZone'=>'archive'];
        $op=$this->read->operation('coffee');
        $op['lines'][0]['note']='Новый комментарий';
        $this->editor->run('save',$op+['request'=>self::request()]);
        $before=$this->read->lines('coffee');
        self::assertSame(1,$this->read->journal($filter)['total']);
        $q=['rules'=>[['filter'=>$filter,'mode'=>'keepWall','targetZone'=>'Europe/Podgorica','targetOffset'=>'+01:00']]];
        $p=$this->preview($q);
        self::assertSame(1,$p['counts']['change']);
        $line=$p['items'][0]['lines'][0];
        self::assertSame('2017-01-15T07:00:15+02:00',$line['before']['localTime']);
        self::assertTrue($line['before']['calculatedOffset']);
        self::assertFalse($line['after']['calculatedOffset']);
        $saved=$this->apply($q+['previewToken'=>$p['previewToken']]);
        self::assertSame(0,$this->read->journal($filter)['total']);
        self::assertSame([array_replace($before[0],['zone'=>'Europe/Podgorica'])],$this->read->lines('coffee'));
        self::assertTrue($this->read->history([])['changes'][0]['timeEdit']);
        $undo=$this->confirm(['undoVersion'=>(string)$saved['version']]);
        $this->apply($undo);
        self::assertSame($before,$this->read->lines('coffee'));
        self::assertSame(1,$this->read->journal($filter)['total']);
        self::assertSame(1,$this->preview(['undoVersion'=>(string)$saved['version']])['counts']['conflict']);
    }

    public function testDstOffsetAndAmbiguities(): void
    {
        $this->entry('winter','2017-01-15 06:00:15');
        $this->entry('summer','2017-07-15 06:00:15');
        $this->entry('spring','2017-03-26 02:15:00');
        $this->entry('fall','2017-10-29 02:15:00');
        $rule=['mode'=>'keepWall','targetZone'=>'Europe/Podgorica'];
        $q=['rules'=>[['filter'=>['from'=>'2017-01-01','to'=>'2017-12-31','account'=>'bank']]+$rule]];
        $p=$this->preview($q);
        self::assertSame(['change'=>2,'same'=>0,'locked'=>0,'conflict'=>2],$p['counts']);
        $rows=array_column($p['items'],null,'id');
        self::assertSame('2017-01-15T05:00:15Z',$rows['winter']['lines'][0]['after']['occurredAt']);
        self::assertSame('2017-07-15T04:00:15Z',$rows['summer']['lines'][0]['after']['occurredAt']);
        self::assertSame(['+02:00','+01:00'],$rows['fall']['offsets']);
        self::assertNull($rows['spring']['lines'][0]['after']);
        $this->blocked($q+['previewToken'=>$p['previewToken']],'time_conflict');
        $this->apply($q+['previewToken'=>$p['previewToken'],'excludeBlocked'=>true]);
        self::assertSame('archive',$this->read->lines('spring')[0]['zone']);
        $withOffset=$rule+['targetOffset'=>'+01:00'];
        self::assertSame(1,$this->preview($this->single('spring',$withOffset))['counts']['conflict']);
        self::assertSame(1,$this->preview($this->single('summer',$withOffset))['counts']['conflict']);
        $this->apply($this->confirm($this->single('fall',$withOffset)));
        self::assertSame('2017-10-29T01:15:00Z',Clock::utc($this->read->lines('fall')[0]['moment']));
        $this->apply($this->confirm($this->single('spring',['mode'=>'set','wall'=>'2017-03-26T04:15:30','targetOffset'=>'+05:45'])));
        $exact=$this->read->lines('spring')[0];
        self::assertSame('+05:45',$exact['zone']);
        self::assertSame('2017-03-25T22:30:30Z',Clock::utc($exact['moment']));
        self::assertSame(0,$this->read->journal(['from'=>'2017-03-25','to'=>'2017-03-26','recordedZone'=>'archive'])['total']);
    }

    public function testRulesUseOriginalClocksAndTheConfirmedGroupOnly(): void
    {
        $this->entry('a','2017-12-31 23:59:59','+02:00');
        $this->entry('b','2018-01-01 00:00:00','+02:00');
        $rule=static fn($start,$end)=>['filter'=>['timeBasis'=>'wall','fromAt'=>$start,'beforeAt'=>$end],
            'mode'=>'shift','shiftSeconds'=>1,'targetZone'=>'Europe/Sofia'];
        $a=$rule('2017-12-31T23:59:59','2018-01-01T00:00:00');
        $b=$rule('2018-01-01T00:00:00','2018-01-01T00:00:01');
        self::assertSame(1,$this->preview(['rules'=>[$a,$a]])['counts']['conflict']);
        $q=['rules'=>[$a,$b]];
        $page=$this->preview($q+['limit'=>1]);
        self::assertSame(1,$page['nextOffset']);
        self::assertSame(['year'=>1,'month'=>1,'day'=>1],$page['crossings']);
        $confirmed=$q+['previewToken'=>$page['previewToken']];
        $this->entry('new','2017-12-31 23:59:59','+02:00');
        $this->entry('other-period','2012-01-01 01:00:00');
        $second=$this->preview($confirmed+['offset'=>1,'limit'=>1]);
        self::assertSame(2,$second['total']);
        self::assertSame('a',$second['items'][0]['id']);
        $this->blocked(['rules'=>[$a]]+$confirmed,'preview_changed');
        $request=self::request();
        $saved=$this->apply($confirmed,$request);
        self::assertTrue($this->apply($confirmed,$request)['replayed']);
        self::assertSame('2018-01-01 00:00:00',$this->read->lines('a')[0]['wall']);
        self::assertSame('2018-01-01 00:00:01',$this->read->lines('b')[0]['wall']);
        self::assertSame('archive',$this->read->lines('new')[0]['zone']);
        $undo=$this->confirm(['undoVersion'=>(string)$saved['version']]);
        $this->apply($this->confirm($this->single('b',['mode'=>'keepInstant','targetZone'=>'UTC'])));
        $this->blocked($undo,'preview_changed');
        $changed=$this->confirm(['undoVersion'=>(string)$saved['version']]);
        $this->blocked($changed,'time_conflict');
        $this->apply($changed+['excludeIds'=>['b']]);
        self::assertSame('archive',$this->read->lines('a')[0]['zone']);
        self::assertSame('UTC',$this->read->lines('b')[0]['zone']);
    }

    public function testFreezeCoversOldAndNewTimeAnyLegAndUndoIncludingZoneOnly(): void
    {
        $leg=['when'=>'2018-01-15 07:00:00','kind'=>'transfer','asset'=>'eur'];
        $op=$this->editor->run('save',['request'=>self::request(),'lines'=>[
            ['account'=>'bank','minor'=>'-500']+$leg,['account'=>'cash','minor'=>'500']+$leg,
            ['kind'=>'expense','ref'=>'fee','account'=>'reserve','minor'=>'-1']+$leg,
        ]])['op'];
        $filter=['account'=>'bank','from'=>'2018-01-15','to'=>'2018-01-15'];
        $q=['rules'=>[['filter'=>$filter,'mode'=>'keepInstant','targetZone'=>'UTC']]];
        $ready=$this->confirm($q);
        $before=$this->read->lines($op);
        $this->freeze('reserve','2018-01-15T05:00:00Z');
        $this->blocked($ready,'preview_changed');
        $this->blocked($this->confirm($q),'account_reconciled');
        $this->freeze('reserve',null);
        $this->freeze('cash','2018-01-15T04:59:59Z');
        $shift=$this->single($op,['mode'=>'shift','shiftSeconds'=>-1,'targetZone'=>'UTC']);
        $this->blocked($this->confirm($shift),'account_reconciled');
        self::assertSame($before,$this->read->lines($op));
        $saved=$this->apply($this->confirm($q));
        self::assertSame(['UTC','UTC','UTC'],array_column($this->read->lines($op),'zone'));
        $undo=['undoVersion'=>(string)$saved['version']];
        $this->freeze('bank','2018-01-15T05:00:00Z');
        $this->blocked($this->confirm($undo),'account_reconciled');
        $this->freeze('bank',null);
        $this->apply($this->confirm($undo));
        self::assertSame($before,$this->read->lines($op));
    }

    public function testPartOfASplitAndOpeningBalancesAreNeverChanged(): void
    {
        $this->entry('split','2017-01-15 06:00:15');
        $this->entry('split','2017-01-15 06:00:16');
        $rule=['mode'=>'keepInstant','targetZone'=>'UTC'];
        $q=['rules'=>[['filter'=>['timeBasis'=>'wall','fromAt'=>'2017-01-15T06:00:15','beforeAt'=>'2017-01-15T06:00:16']]+$rule]];
        self::assertSame(1,$this->preview($q)['counts']['conflict']);
        self::assertSame([],$this->preview($this->single('o0',$rule))['items'][0]['lines']);
        $this->blocked($this->confirm($this->single('o0',$rule)),'time_conflict');
        $this->blocked($this->confirm($this->single('missing',$rule)),'time_conflict');
        $this->apply($this->confirm($this->single('split',$rule)));
        self::assertSame(['2017-01-15 03:00:15','2017-01-15 03:00:16'],array_column($this->read->lines('split'),'wall'));
    }

    public function testLargeHistoryThroughLastPageAndUndo(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,ref,minor,note,tags,author)
            SELECT 'personal','travel'||n,stamp,stamp AT TIME ZONE 'UTC','archive','expense','bank','eur','food',-10,'','{}','me'
            FROM (SELECT n,timestamp '2015-03-01 10:00:00'+n*interval '1 second' AS stamp FROM generate_series(1,30000) n) t");
        $filter=['from'=>'2015-03-01','to'=>'2015-03-01','recordedZone'=>'archive','account'=>'bank'];
        $q=['rules'=>[['filter'=>$filter,'mode'=>'keepInstant','targetZone'=>'Europe/Podgorica']]];
        $before=$this->read->journal($filter);
        self::assertSame(30000,$before['total']);
        $confirmed=$this->confirm($q);
        self::assertCount(60,$this->preview($confirmed+['offset'=>29940])['items']);
        $saved=$this->apply($confirmed);
        self::assertSame(0,$this->read->journal($filter)['total']);
        self::assertSame($before['totals'],$this->read->journal(['recordedZone'=>'Europe/Podgorica']+$filter)['totals']);
        $this->apply($this->confirm(['undoVersion'=>(string)$saved['version']]));
        self::assertSame($before,$this->read->journal($filter));
        self::assertSame(2,$this->read->history(['timeOnly'=>true])['changeCount']);
    }
}
