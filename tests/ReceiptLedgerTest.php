<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Budgets,Database,Editor,ImportDuplicates,Problem,ReceiptWorker,Receipts,Reports,TransactionFile};
use PHPUnit\Framework\TestCase;

final class ReceiptLedgerTest extends TestCase
{
    private Connection $db;
    private Reports $read;
    private Receipts $inbox;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
        $this->read = new Reports($this->db,'Europe/Berlin');
        $this->inbox = new Receipts($this->db,'Europe/Berlin','me','Покупатель');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function id(): string
    {
        return $this->db->fetchOne('SELECT gen_random_uuid()');
    }

    private function add(int $number=1, array $extra=[], string $fallback=''): array
    {
        $source = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic='.str_pad((string)$number,32,'0',STR_PAD_LEFT)
            .'&crtd=2026-03-0'.$number.'T10:20:30+01:00&prc=5';
        return $this->inbox->add($extra+['request'=>$this->id(),'source'=>$source,'account'=>'bank'],[],$fallback);
    }

    private function process(string $id, array $extra=[]): array
    {
        $worker = new ReceiptWorker($this->db,static fn($qr)=>$extra+[
            'issuerTaxNumber'=>'00000000','iic'=>$qr['query']['iic'],'totalPrice'=>5,'seller'=>['name'=>'Demo'],
            'paymentMethod'=>[['typeCode'=>'CARD','amount'=>5]],
            'items'=>[['name'=>'Banane','priceAfterVat'=>3,'quantity'=>1.7,'unit'=>'kg'],
                ['name'=>'Kefir','priceAfterVat'=>2],['name'=>'Gift','priceAfterVat'=>0]]]);
        self::assertTrue($worker->process());
        $review = $this->inbox->show($id);
        self::assertFalse($review['receipt']['pending'],$review['receipt']['issue']);
        return $review;
    }

    private function confirm(array $row): array
    {
        $data = $row['data'];
        $data['items'][0] += ['ref'=>'food','template'=>'Бананы, ___ кг'];
        $data['items'][1] += ['ref'=>'hobby','template'=>'Кефир','skip'=>true];
        $data['items'][2] += ['ref'=>'hobby','template'=>'Подарок'];
        return ['action'=>'confirm','id'=>$row['id'],'version'=>$row['revision'],'data'=>$data];
    }

    public function testAmountWithReceiptIsSavedBeforeRecognitionAndNeverPostedTwice(): void
    {
        $line = ['kind'=>'expense','when'=>'2026-03-01 10:20:30','minor'=>'-500','account'=>'bank','asset'=>'eur'];
        $params = ['request'=>$this->id(),'purchase'=>compact('line')];
        $row = $this->add(1,$params)['receipt'];
        self::assertSame('-500',$this->read->lines($row['op'])[0]['minor']);
        self::assertTrue($this->add(1,$params)['duplicate']);
        self::assertSame($row['op'],$this->process($row['id'])['receipt']['op']);
        try {
            $this->add(1,['purchase'=>compact('line')]);
            self::fail('Повторная загрузка QR создала расход.');
        } catch (Problem $failure) {
            self::assertSame(409,$failure->getCode());
        }
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM history'));
    }

    public function testApiQrQueueAndExpenseUseOneDebitAndStableWriteResults(): void
    {
        $api = new Drengi\ApiV1($this->db,Drengi\Api::origin(),[
            'id'=>$this->id(),'member'=>'me','profile'=>'Demo','scope'=>'ledger','writes'=>['create','update'],
            'catalogWrites'=>[],'timezone'=>'Europe/Berlin','bookId'=>'personal','generation'=>$this->id(),
        ]);
        $source = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic='.str_repeat('a',32)
            .'&crtd=2026-03-01T10:20:30+01:00&prc=5';
        $upload = ['source'=>$source,'accountId'=>'bank','assetId'=>'eur'];
        $request = $this->id();
        $saved = $api->mcpWrite('receipts',null,$request,$upload);
        $id = $saved['receiptId'];
        self::assertTrue($api->read('receipt',$id,[])['pending']);
        self::assertArrayNotHasKey('transactionId',$saved);
        $row = $this->process($id)['receipt'];
        $status = $api->read('receipt',$id,[]);
        self::assertSame([false,false,3,'',$row['op']],array_map(fn($k)=>$status[$k],
            ['pending','completed','itemCount','issue','transactionId']));
        self::assertSame(['-500'],array_column($this->read->lines($row['op']),'minor'));
        self::assertSame($id,$api->read('transaction',$row['op'],[])['receiptId']);
        self::assertTrue($api->mcpWrite('receipts',null,$request,$upload)['replayed']);
        self::assertArrayNotHasKey('transactionId',$api->read('request',$request,[]));
        $this->inbox->change(['action'=>'confirm']+$this->confirm($row));
        self::assertTrue($api->read('receipt',$id,[])['completed']);

        $purchase = ['lines'=>[['type'=>'expense','accountId'=>'bank','assetId'=>'eur','amount'=>'-5',
            'occurredAt'=>'2026-03-02T10:20:30+01:00']],'receipt'=>['source'=>str_replace(
                [str_repeat('a',32),'03-01'],[str_repeat('b',32),'03-02'],$source)]];
        $request = $this->id();
        $saved = $api->mcpWrite('transactions',null,$request,$purchase);
        $row = $this->process($saved['receiptId'])['receipt'];
        self::assertSame($saved['transactionId'],$row['op']);
        self::assertSame((string)$row['op_version'],$saved['version']);
        self::assertSame('',$row['issue']);
        self::assertSame(['-500'],array_column($this->read->lines($row['op']),'minor'));
        $this->inbox->change(['action'=>'delete','id'=>$row['id'],'version'=>$row['revision']]);
        self::assertSame(array_replace($saved,['replayed'=>true]),$api->mcpWrite('transactions',null,$request,$purchase));
        self::assertSame($row['id'],$api->read('request',$request,[])['receiptId']);
        self::assertSame(0,$this->inbox->count());
        self::assertSame(2,$this->db->fetchOne("SELECT count(*) FROM history WHERE action='create'"));
    }

    public function testOneDebitUntilAllItemsAreReviewedAndRulesApplyNextTime(): void
    {
        $id = $this->add()['receipt']['id'];
        self::assertSame($id,$this->add()['receipt']['id']);
        $row = $this->process($id)['receipt'];
        self::assertSame('',$row['issue']);
        self::assertSame(1,$this->inbox->count());
        $op = $row['op'];
        $before = $this->read->lines($op);
        self::assertSame(['-500'],array_column($before,'minor'));
        self::assertSame('uncategorized',$before[0]['ref']);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM receipt_rules'));
        $p = $this->confirm($row);
        self::assertSame(['300','200','0'],$this->inbox->preview($p['data'])['amounts']);
        $draft = $this->inbox->change(['action'=>'draft']+$p)['receipt'];
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM receipt_rules'));
        $p['version'] = $draft['revision'];
        $done = $this->inbox->change($p)['receipt'];
        self::assertSame('0',$done['data']['items'][2]['minor']);
        self::assertSame($op,$this->inbox->change($p)['receipt']['op']);
        $p['data']['items'][0]['ref'] = 'hobby';
        try {
            $this->inbox->change($p);
            self::fail('Другая версия не может быть повтором подтверждения.');
        } catch (Problem $failure) {
            self::assertSame(409,$failure->getCode());
        }
        self::assertSame(0,$this->inbox->count());
        self::assertSame(2,$this->db->fetchOne('SELECT count(*) FROM history WHERE op=?',[$op]));
        $lines = $this->read->lines($op);
        self::assertSame(['-300','-200'],array_column($lines,'minor'));
        self::assertSame(['Бананы, 1,7 кг','Кефир'],array_column($lines,'note'));

        $file = new TransactionFile();
        $file->first = $file->last = strtotime($before[0]['moment']);
        $duplicates = new ImportDuplicates($this->db,$file,'UTC','UTC');
        self::assertNotNull($duplicates->check($before,'1',null,null));
        $next = $this->process($this->add(2,['account'=>''],'cash')['receipt']['id'])['receipt'];
        self::assertSame('bank',$next['data']['account']);
        self::assertSame('Бананы, ___ кг',$next['data']['items'][0]['template']);
        self::assertArrayNotHasKey('ref',$next['data']['items'][1]);
        self::assertSame('hobby',$next['data']['items'][2]['ref']);
        self::assertFalse($next['completed']);
        $this->db->fetchOne("SELECT set_config('drengi.book','other',true)");
        self::assertSame(0,$this->inbox->count());
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM receipt_rules'));
    }

    public function testOriginalUnitMatchesAfterTranslationAndChangingTheDisplayUnit(): void
    {
        $read = fn($n,$unit)=>$this->process($this->add($n)['receipt']['id'],['items'=>[
            ['name'=>'Tea 100g','unit'=>$unit,'priceAfterVat'=>5,'quantity'=>$n],
        ]])['receipt'];
        $row = $read(1,'KOM');
        self::assertSame('шт',$row['data']['items'][0]['unit']);
        self::assertSame('KOM',$this->inbox->fiscal($row['id'])['document']['items'][0]['unit']);
        $data = $row['data'];
        $data['items'][0] = ['ref'=>'food','template'=>'Чай 100 г(, ___ уп.)','unit'=>'уп.','sourceUnit'=>'kg']+$data['items'][0];
        $draft = $this->inbox->change(['action'=>'draft','id'=>$row['id'],'version'=>$row['revision'],'data'=>$data])['receipt'];
        self::assertSame('KOM',$draft['data']['items'][0]['sourceUnit']);
        $done = $this->inbox->change(['action'=>'confirm','id'=>$row['id'],'version'=>$draft['revision'],'data'=>$draft['data']]);
        self::assertSame('Чай 100 г',$done['receipt']['data']['items'][0]['note']);
        $next = $read(2,'KOM')['data']['items'][0];
        self::assertSame('уп.',$next['unit']);
        self::assertSame('food',$next['ref']);
        self::assertSame('Чай 100 г(, ___ уп.)',$next['template']);
        self::assertSame('food',$read(3,'шт')['data']['items'][0]['ref']);
        self::assertArrayNotHasKey('ref',$read(4,'kg')['data']['items'][0]);

        $oldKey = Drengi\ReceiptDocument::key($row['data']['issuer'],['name'=>'Tea 100g','unit'=>'KOM'],true);
        $this->db->executeStatement("UPDATE receipt_rules SET id=?,unit='KOM'",[$oldKey]);
        self::assertSame('food',$read(5,'KOM')['data']['items'][0]['ref']);
    }

    public function testRepeatedPiecesGiftAndWeightAreReviewedAndPostedOncePerProduct(): void
    {
        $id = $this->add()['receipt']['id'];
        $bag = ['name'=>'Bag','quantity'=>1,'unit'=>'KOM','priceAfterVat'=>'0.10'];
        $bar = ['name'=>'Chocolate 90g','quantity'=>1,'unit'=>'KOM','code'=>'012'];
        $meat = ['name'=>'Mince','unit'=>'kg'];
        $raw = ['items'=>[$bag,$bar+['priceAfterVat'=>1],$meat+['quantity'=>'1,2','priceAfterVat'=>'2.28'],
            $bar+['priceAfterVat'=>0],$bag,$meat+['quantity'=>'0.8','priceAfterVat'=>'1.52']]];
        $row = $this->process($id,$raw)['receipt'];
        self::assertSame('',$row['issue']);
        $data = $row['data'];
        self::assertSame(3,$data['fiscalItems']);
        self::assertSame(['Bag','Chocolate 90g','Mince'],array_column($data['items'],'name'));
        self::assertSame(['2','2','2'],array_column($data['items'],'quantity'));
        self::assertSame(['0.2','1','3.8'],array_column($data['items'],'amount'));
        self::assertSame([[1,5],[2,4],[3,6]],array_column($data['items'],'sourceLines'));
        self::assertSame(['20','100','380'],$this->inbox->preview($data)['amounts']);
        self::assertSame(['-500'],array_column($this->read->lines($row['op']),'minor'));
        $printed = $this->inbox->fiscal($id)['document']['items'];
        self::assertSame(['0.1','1','2.28','0','0.1','1.52'],array_column($printed,'amount'));
        self::assertSame(['1','1','1.2','1','1','0.8'],array_column($printed,'quantity'));

        foreach (['Пакет(, ___ шт)','Шоколад 90 г(, ___ шт)','Фарш, ___ кг'] as $i=>$template) {
            $data['items'][$i] += ['ref'=>'food','template'=>$template];
        }
        $data['items'][0]['sourceLines'] = [3,4];
        $draft = $this->inbox->change(['action'=>'draft','id'=>$id,'version'=>$row['revision'],'data'=>$data])['receipt'];
        self::assertSame([1,5],$draft['data']['items'][0]['sourceLines']);
        $done = $this->inbox->change(['action'=>'confirm','id'=>$id,'version'=>$draft['revision'],'data'=>$draft['data']])['receipt'];
        self::assertSame($row['op'],$done['op']);
        $lines = $this->read->lines($done['op']);
        self::assertSame(['-20','-100','-380'],array_column($lines,'minor'));
        self::assertSame(['Пакет, 2 шт','Шоколад 90 г, 2 шт','Фарш, 2 кг'],array_column($lines,'note'));
        self::assertSame($printed,$this->inbox->fiscal($id)['document']['items']);
        $next = $this->process($this->add(2)['receipt']['id'],$raw)['receipt'];
        self::assertSame(array_column($data['items'],'template'),array_column($next['data']['items'],'template'));
    }

    public function testChangingOneOfTwoMatchingLinesDoesNotOverwriteTheRule(): void
    {
        $row = $this->process($this->add()['receipt']['id'])['receipt'];
        $this->inbox->change($this->confirm($row));
        $key = ['issuer'=>$row['data']['issuer'],'name'=>' BANANE ','unit'=>'kg'];
        $rule = ['ref'=>'food','template'=>'Бананы, ___ кг'];
        self::assertSame($rule,$this->inbox->rule($key));
        self::assertNull($this->inbox->rule(['unit'=>'шт']+$key)['ref']);
        self::assertNull($this->inbox->rule(['issuer'=>'other']+$key)['ref']);
        $row = $this->process($this->add(2)['receipt']['id'],['items'=>[
            ['name'=>'Banane','code'=>'01','priceAfterVat'=>3,'quantity'=>1.7,'unit'=>'kg'],
            ['name'=>'Banane','code'=>'02','priceAfterVat'=>2,'quantity'=>1.2,'unit'=>'kg'],
        ]])['receipt'];
        self::assertCount(2,$row['data']['items']);
        $p = ['action'=>'confirm','id'=>$row['id'],'version'=>$row['revision'],'data'=>$row['data']];
        $p['data']['items'][1]['ref'] = 'hobby';
        try {
            $this->inbox->change($p);
            self::fail('Conflicting rules must not be stored');
        } catch (Problem $e) {
            self::assertStringContainsString('Не запоминать',$e->getMessage());
        }
        self::assertCount(1,$this->read->operation($row['op'])['lines']);
        $p['data']['items'][1]['skip'] = true;
        $this->inbox->change($p);
        self::assertSame(['food','hobby'],array_column($this->read->operation($row['op'])['lines'],'ref'));
        self::assertSame($rule,$this->inbox->rule($key));
        $this->db->executeStatement("UPDATE objects SET hidden=true WHERE id='food'");
        self::assertNull($this->inbox->rule($key)['ref']);
    }

    public function testExistingExpenseAndReviewByAnotherMember(): void
    {
        $line = ['kind'=>'expense','when'=>'2026-03-01 10:20:30','minor'=>'-500','account'=>'bank',
            'asset'=>'eur','tags'=>['t1'],'note'=>'Закупка'];
        $original = (new Editor($this->db,'Europe/Berlin'))->run('save',['request'=>$this->id(),'lines'=>[$line]]);
        $id = $this->add()['receipt']['id'];
        $review = $this->process($id);
        self::assertNull($review['receipt']['op']);
        self::assertSame($original['op'],$review['matches'][0]['op']);
        $row = $this->inbox->change(['id'=>$id,'version'=>$review['receipt']['revision'],'action'=>'link',
            'op'=>$original['op'],'opVersion'=>$original['version']])['receipt'];
        $convert = function () use ($original) {
            $op=$this->read->operation($original['op'],false);
            foreach ($op['lines'] as &$item) {
                $item=['kind'=>'income','ref'=>null,'minor'=>substr($item['minor'],1)]+$item;
            }
            return (new Editor($this->db,'Europe/Berlin'))->run('save',['request'=>$this->id()]+$op);
        };
        try {
            $convert();
            self::fail('Смена вида прервала разбор чека.');
        } catch (Problem $e) {
            self::assertStringContainsString('разбор чека',$e->getMessage());
        }
        $this->db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        $other = new Receipts($this->db,'UTC','u2','Участник');
        self::assertSame([],$other->listing(['mine'=>true])['rows']);
        $result = $other->change($this->confirm($row))['receipt'];
        $lines = $this->read->lines($original['op']);
        self::assertSame(['me','me'],array_column($lines,'author'));
        self::assertSame([['t1'],['t1']],array_column($lines,'tags'));
        self::assertStringContainsString('Закупка',$lines[0]['note']);
        self::assertSame('u2',$this->db->fetchOne('SELECT actor_id FROM history ORDER BY version DESC LIMIT 1'));
        self::assertSame($original['op'],$convert()['op']);
        self::assertSame($original['op'],$other->show($id)['receipt']['op']);
        $lines = $this->read->lines($original['op']);
        self::assertSame(['income','income'],array_column($lines,'kind'));
        self::assertSame(['me','me'],array_column($lines,'author'));
        $other->change(['action'=>'delete','id'=>$id,'version'=>$result['revision']]);
        self::assertSame($lines,$this->read->lines($original['op']));
    }

    public function testAttachedImportDoesNotRequireTheOriginalAuthorToHaveAnAccount(): void
    {
        $this->db->executeStatement("INSERT INTO objects(book,id,kind,name) VALUES('personal','legacy','author','Из архива')");
        foreach ([null,'legacy'] as $i=>$author) {
            $op = ['op'=>'imported'.$i,'version'=>0];
            $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
                VALUES('personal',?,'2026-03-01 10:20:30','2026-03-01T10:20:30+01:00','archive',
                    'expense','bank','food','eur',-500,'','{}',?)",[$op['op'],$author]);
            $row = $this->process($this->add($i+1,$op)['receipt']['id'])['receipt'];
            self::assertSame('',$row['issue']);
            self::assertSame($author??'me',$row['buyer']);
            $this->inbox->change($this->confirm($row));
            self::assertSame([$author,$author],array_column($this->read->lines($op['op']),'author'));
        }
        self::assertNull($this->db->fetchOne("SELECT preferences->'receiptAccounts' FROM book_members"));
    }

    public function testReconciliationIsNeverOverriddenAndMixedTenderWaits(): void
    {
        $this->db->executeStatement("UPDATE objects SET through='2026-03-01 10:00:00Z' WHERE id='bank'");
        $row = $this->process($this->add()['receipt']['id'])['receipt'];
        self::assertNull($row['op']);
        self::assertStringContainsString('Период закрыт',$row['issue']);
        self::assertStringContainsString('Период закрыт',$this->inbox->listing([])['rows'][0]['issue']);
        try {
            $this->inbox->change($this->confirm($row));
            self::fail('Сверка должна защищать счёт');
        } catch (Problem $error) {
            self::assertSame('account_reconciled',$error->fields['code']);
        }
        self::assertSame(0,$this->read->version());
        $this->db->executeStatement("UPDATE objects SET through=NULL WHERE id='bank'");
        self::assertSame('',$this->inbox->show($row['id'])['receipt']['issue']);
        self::assertTrue($this->inbox->change($this->confirm($row))['receipt']['completed']);
        $mixed = $this->process($this->add(2)['receipt']['id'],['paymentMethod'=>[
            ['typeCode'=>'BANKNOTE','amount'=>2],['typeCode'=>'OTHER','amount'=>0],['typeCode'=>'CARD','amount'=>3]]])['receipt'];
        self::assertNull($mixed['op']);
        self::assertStringContainsString('Несколько способов',$mixed['issue']);
        (new Budgets($this->db))->preferences(['values'=>['receiptAuto'=>false]]);
        self::assertNull($this->process($this->add(3)['receipt']['id'])['receipt']['op']);
        $input = $this->confirm($mixed);
        $input['data']['payments'] = [];
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('Разбор оплаты с нескольких счетов пока недоступен.');
        $this->inbox->change($input);
    }

    public function testZeroCardPaymentDoesNotSelectOrTeachTheCardAccount(): void
    {
        $cash = ['paymentMethod'=>[['typeCode'=>'CARD','amount'=>0],['typeCode'=>'BANKNOTE','amount'=>5]]];
        $row = $this->process($this->add(1,['account'=>'cash'])['receipt']['id'],$cash)['receipt'];
        self::assertSame(['CASH'],array_column($row['data']['payments'],'method'));
        self::assertSame(['CARD','CASH'],array_column($this->inbox->fiscal($row['id'])['document']['payments'],'method'));
        self::assertSame(['-500'],array_column($this->read->lines($row['op']),'minor'));
        $done = $this->inbox->change($this->confirm($row))['receipt'];
        self::assertSame($row['op'],$done['op']);
        self::assertSame(['-300','-200'],array_column($this->read->lines($row['op']),'minor'));

        $next = $this->process($this->add(2,['account'=>''],'bank')['receipt']['id'],$cash)['receipt'];
        self::assertSame('cash',$next['data']['account']);
        $card = $this->process($this->add(3,['account'=>''],'bank')['receipt']['id'])['receipt'];
        self::assertSame('bank',$card['data']['account']);
    }

    public function testOldDraftWithAZeroPaymentCanBeConfirmedWithoutRecognition(): void
    {
        $id = $this->add()['receipt']['id'];
        $row = $this->process($id)['receipt'];
        $draft = $this->inbox->change(['action'=>'draft']+$this->confirm($row))['receipt'];
        $this->db->executeStatement("UPDATE receipts SET data=jsonb_set(data,'{payments}',?::jsonb) WHERE id=?",
            [json_encode([['method'=>'CARD','amount'=>'5'],['method'=>'CASH','amount'=>'0,00']]),$id]);
        $saved = $this->inbox->show($id)['receipt'];
        self::assertSame($draft['revision'],$saved['revision']);
        self::assertSame(['CARD'],array_column($saved['data']['payments'],'method'));
        $done = $this->inbox->change(['action'=>'confirm','id'=>$id,'version'=>$saved['revision'],'data'=>$saved['data']])['receipt'];
        self::assertTrue($done['completed']);
        self::assertSame($row['op'],$done['op']);
        self::assertSame(['Бананы, 1,7 кг','Кефир'],array_column($this->read->lines($row['op']),'note'));
        self::assertSame(0,$this->inbox->count());
    }

    public function testOnlyObsoleteMixedPaymentWarningsDisappearFromTheQueue(): void
    {
        $id = $this->add()['receipt']['id'];
        $row = $this->process($id,['paymentMethod'=>[['typeCode'=>'BANKNOTE','amount'=>5],['typeCode'=>'CARD']]])['receipt'];
        self::assertNull($row['op']);
        self::assertStringContainsString('Несколько способов',$this->inbox->listing([])['rows'][0]['issue']);
        $this->db->executeStatement("UPDATE receipts SET data=jsonb_set(data,'{payments,1,amount}',to_jsonb('0.00'::text)) WHERE id=?",[$id]);
        self::assertSame('',$this->inbox->listing([])['rows'][0]['issue']);
        $saved = $this->inbox->show($id)['receipt'];
        self::assertSame('',$saved['issue']);
        self::assertNull($saved['op']);
        self::assertTrue($this->inbox->change($this->confirm($saved))['receipt']['completed']);
    }

    public function testReconciliationShowsOnlyPendingReceiptsAlreadyInTheBalance(): void
    {
        $row = $this->process($this->add()['receipt']['id'])['receipt'];
        $cutoff = '2026-03-01T09:20:30Z';
        self::assertSame([],$this->inbox->atCutoff('cash',$cutoff));
        self::assertSame([],$this->inbox->atCutoff('bank','2026-03-01T09:20:29Z'));
        self::assertSame([$row['id']],array_column($this->inbox->atCutoff('bank',$cutoff),'id'));
        $this->db->executeStatement("UPDATE objects SET through=? WHERE id='bank'",[$cutoff]);
        self::assertStringContainsString('Период закрыт',$this->inbox->listing([])['rows'][0]['issue']);
        $this->db->executeStatement("UPDATE objects SET through=NULL WHERE id='bank'");
        $this->inbox->change($this->confirm($row));
        self::assertSame([],$this->inbox->atCutoff('bank',$cutoff));
    }

    public function testActualBankDebitAndFreeReceipts(): void
    {
        $line = ['kind'=>'expense','when'=>'2025-03-01 10:20:30','minor'=>'-3071','account'=>'bank','asset'=>'eur'];
        $old = (new Editor($this->db,'Europe/Berlin'))->run('save',['request'=>$this->id(),'lines'=>[$line]]);
        $row = $this->inbox->add(['source'=>'Счёт в левах','request'=>$this->id()]+$old)['receipt'];
        $items = array_map(fn($amount)=>['name'=>'Товар '.$amount,'amount'=>$amount,'ref'=>'food'],['10','20','30']);
        $data = ['currency'=>'BGN','total'=>'60','items'=>$items]+$row['data'];
        $preview = $this->inbox->preview($data);
        self::assertSame(['512','1024','1535'],$preview['amounts']);
        self::assertSame($old['op'],$preview['matches'][0]['op']);
        $done = $this->inbox->change(['id'=>$row['id'],'version'=>$row['revision'],'action'=>'confirm','data'=>$data])['receipt'];
        self::assertSame($old['op'],$done['op']);
        self::assertSame(['-512','-1024','-1535'],array_column($this->read->lines($old['op']),'minor'));
        self::assertSame(['10','20','30'],array_column($done['data']['items'],'amount'));
        self::assertSame('BGN',$done['data']['currency']);

        $count = $this->db->fetchOne('SELECT count(*) FROM entries');
        $row = $this->inbox->add(['source'=>'Подарок','request'=>$this->id()])['receipt'];
        $data = ['currency'=>'EUR','asset'=>'eur','total'=>'0','items'=>[
            ['name'=>'Пробник','amount'=>'0','ref'=>'hobby'],
        ]]+$row['data'];
        $free = $this->inbox->change(['id'=>$row['id'],'version'=>$row['revision'],'action'=>'confirm','data'=>$data])['receipt'];
        self::assertTrue($free['completed']);
        self::assertNull($free['op']);
        self::assertSame('0',$free['data']['items'][0]['minor']);
        self::assertSame($count,$this->db->fetchOne('SELECT count(*) FROM entries'));
    }

    public function testLargeReceiptBecomesOneOperationWithoutCombiningEqualLines(): void
    {
        $row = $this->inbox->add(['source'=>'Большая покупка','request'=>$this->id()])['receipt'];
        $data = ['seller'=>'Рынок','currency'=>'EUR','asset'=>'eur','account'=>'cash','total'=>'10',
            'items'=>array_fill(0,1000,['name'=>'Товар','amount'=>'0.01','ref'=>'food'])]+$row['data'];
        $done = $this->inbox->change(['id'=>$row['id'],'version'=>$row['revision'],'action'=>'confirm','data'=>$data])['receipt'];
        self::assertCount(1000,$this->read->operation($done['op'])['lines']);
        self::assertSame('-1000',$this->db->fetchOne('SELECT sum(minor)::text FROM entries WHERE op=?',[$done['op']]));
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM receipt_rules'));
    }

    public function testQrOffsetDisambiguatesTwoPurchasesInTheRepeatedHour(): void
    {
        foreach (['+02:00','+01:00'] as $i=>$offset) {
            $time = '2026-10-25T02:30:00'.$offset;
            $source = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic='.str_repeat((string)$i,32).'&crtd='.$time.'&prc=5';
            $id = $this->inbox->add(['source'=>$source,'request'=>$this->id(),'account'=>'bank'])['receipt']['id'];
            $row = $this->process($id)['receipt'];
            self::assertSame($i,$row['data']['fold']);
            self::assertNotNull($row['op'],$row['issue']);
            $this->inbox->change($this->confirm($row));
            foreach ($this->read->lines($row['op']) as $line) self::assertSame(strtotime($time),strtotime($line['moment']));
        }
    }

    public function testTemporaryOutageKeepsQrDetailsAndPostsOnceEvenAfterRecovery(): void
    {
        $id = $this->add()['receipt']['id'];
        $worker = new ReceiptWorker($this->db,static fn()=>throw new Problem('Сервис недоступен.',502));
        for ($i=1;$i<=3;$i++) {
            $this->db->executeStatement('UPDATE receipts SET due=now() WHERE id=?',[$id]);
            self::assertTrue($worker->process());
            $row = $this->inbox->show($id)['receipt'];
            self::assertSame($i<3,$row['pending']);
            self::assertSame('5',$row['data']['total']);
        }
        self::assertStringContainsString('QR',$row['issue']);
        self::assertSame('-500',$this->read->lines($row['op'])[0]['minor']);
        $this->inbox->change(['id'=>$id,'version'=>$row['revision'],'action'=>'retry']);
        $retry = $this->process($id)['receipt'];
        self::assertSame($row['op'],$retry['op']);
        self::assertCount(3,$retry['data']['items']);
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM history'));
    }

    public function testFailedRecognitionDoesNotDebitAnOldDraft(): void
    {
        $row = $this->inbox->add(['source'=>'Список без QR','request'=>$this->id()])['receipt'];
        $data = ['currency'=>'EUR','asset'=>'eur','account'=>'cash','total'=>'10','items'=>[
            ['name'=>'Молоко','amount'=>'10','ref'=>'hobby'],
        ]]+$row['data'];
        $draft = $this->inbox->change(['id'=>$row['id'],'version'=>$row['revision'],'action'=>'draft','data'=>$data])['receipt'];
        $this->inbox->change(['id'=>$row['id'],'version'=>$draft['revision'],'action'=>'retry']);
        $after = $this->process($row['id'])['receipt'];
        self::assertNull($after['op']);
        self::assertSame($draft['data'],$after['data']);
    }

    public function testStaleResponseCannotRecreateDeletedReceipt(): void
    {
        $receipt = $this->add()['receipt'];
        $worker = new ReceiptWorker($this->db,function ($qr) use ($receipt) {
            $this->inbox->change(['id'=>$receipt['id'],'version'=>1,'action'=>'delete']);
            return ['issuerTaxNumber'=>'00000000','iic'=>$qr['query']['iic'],'totalPrice'=>5];
        });
        self::assertTrue($worker->process());
        self::assertSame(0,$this->inbox->count());
        self::assertSame(0,$this->read->version());
    }

    public function testQrPhotosAreRemovedOnlyAfterACompleteFiscalResponse(): void
    {
        $image = static fn(int $i,int $size=640)=>(new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer($size)))
            ->writeString('https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic='.str_pad((string)$i,32,'0',STR_PAD_LEFT)
                .'&crtd=2026-03-0'.$i.'T10:20:30+01:00&prc=5');
        $photo = fn(...$files)=>$this->inbox->add(['request'=>$this->id(),'account'=>'bank'],$files)['receipt']['id'];
        $id = $photo($image(1));
        $review = $this->process($id)['receipt'];
        self::assertSame('',$review['issue']);
        self::assertNotNull($review['op']);
        self::assertSame([],$review['files']);
        self::assertTrue($review['evidence']);
        $printed = $this->inbox->fiscal($id)['document'];
        self::assertSame('Banane',$printed['items'][0]['name']);
        self::assertSame('3',$printed['items'][0]['amount']);
        $draft = $this->confirm($review);
        $draft['action'] = 'draft';
        $draft['data']['items'][0]['amount'] = '10';
        $this->inbox->change($draft);
        self::assertSame($printed,$this->inbox->fiscal($id)['document']);
        self::assertSame($id,$this->add()['receipt']['id']);
        self::assertSame($id,$photo($image(1)));
        $copy = $this->process($photo($image(1,720)))['receipt'];
        self::assertSame($id,$copy['data']['duplicate']);
        self::assertNull($copy['op']);
        $partial = $this->process($photo($image(2)),['items'=>[]])['receipt'];
        self::assertCount(1,$partial['files']);
        $mixed = $this->process($photo($image(3),$image(4)))['receipt'];
        self::assertStringContainsString('разные чеки',$mixed['issue']);
        self::assertNull($mixed['op']);
        self::assertCount(2,$mixed['files']);
    }

    public function testTaxRoundingKeepsTheOriginalAndAnUnexplainedDifferenceKeepsThePhoto(): void
    {
        $raw = ['totalPriceWithoutVAT'=>'4.80','totalVATAmount'=>'0.20','items'=>[
            ['name'=>'Rice','quantity'=>1,'priceAfterVat'=>'1.604','priceBeforeVat'=>'1.502','vatAmount'=>'0.102'],
            ['name'=>'Soap','quantity'=>1,'priceAfterVat'=>'2.604','priceBeforeVat'=>'2.502','vatAmount'=>'0.102'],
            ['name'=>'Bag','quantity'=>1,'priceAfterVat'=>'0.80','priceBeforeVat'=>'0.80'],
        ]];
        $id = $this->add()['receipt']['id'];
        $row = $this->process($id,$raw)['receipt'];
        self::assertSame('',$row['issue']);
        self::assertSame(['1.6','2.6','0.8'],array_column($row['data']['items'],'amount'));
        self::assertSame(['1.604','2.604','0.8'],array_column($this->inbox->fiscal($id)['document']['items'],'amount'));
        $confirmed = $this->inbox->change($this->confirm($row))['receipt'];
        self::assertSame($row['op'],$confirmed['op']);
        self::assertSame(['160','260','80'],array_column($confirmed['data']['items'],'minor'));

        $link = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic='.str_repeat('C',32)
            .'&crtd=2026-03-08T10:20:30+01:00&prc=5';
        $image = (new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer(640)))->writeString($link);
        $other = $this->inbox->add(['request'=>$this->id(),'account'=>'bank'],[$image])['receipt']['id'];
        unset($raw['totalVATAmount']);
        $problem = $this->process($other,$raw)['receipt'];
        self::assertStringContainsString('не сходятся',$problem['issue']);
        self::assertCount(1,$problem['files']);
        self::assertSame(['-500'],array_column($this->read->lines($problem['op']),'minor'));
        $this->expectException(Problem::class);
        $this->inbox->change($this->confirm($problem));
    }

    public function testAttachedExpenseCannotBeOverwrittenAfterEditOrDeletion(): void
    {
        $editor = new Editor($this->db,'Europe/Berlin');
        $line = ['kind'=>'expense','when'=>'2026-03-01 10:20:30','minor'=>'-500','account'=>'bank','asset'=>'eur'];
        $original = $editor->run('save',['request'=>$this->id(),'lines'=>[$line]]);
        $id = $this->add(1,$original)['receipt']['id'];
        $row = $this->process($id)['receipt'];
        self::assertSame($original['op'],$row['op']);
        $edit = $editor->run('save',['request'=>$this->id(),'lines'=>[['note'=>'Изменено']+$line]]+$original);
        try {
            $this->inbox->change($this->confirm($row));
            self::fail('Старая версия перезаписала правку');
        } catch (Problem $error) {
            self::assertSame(409,$error->getCode());
        }
        $editor->run('void',['request'=>$this->id(),'reason'=>'Повтор']+$edit);
        $this->inbox->change(['id'=>$id,'version'=>$row['revision'],'action'=>'retry']);
        $again = $this->process($id)['receipt'];
        self::assertSame($original['op'],$again['op']);
        self::assertSame([],$this->read->lines($original['op']));
        self::assertNotSame('',$again['issue']);
    }
}
