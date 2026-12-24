<?php
declare(strict_types=1);

namespace Drengi;

use Mcp\Schema\{Tool,ToolAnnotations};

/** Declaration and validation use the very same schemas. */
final class McpTools
{
    private const TEXT = ['type'=>'string'];
    private const ID = ['type'=>'string','pattern'=>'^[A-Za-z0-9_-]{1,160}$'];
    private const DATE = ['type'=>'string','format'=>'date'];
    private const PAGE = ['limit'=>['type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>20]];
    private const OFFSET = ['offset'=>['type'=>'integer','minimum'=>0]];
    private const ZONE = ['timezone'=>['type'=>'string','description'=>'IANA zone. Defaults to member zone or UTC.']];
    private const PERIOD = ['from'=>self::DATE,'to'=>self::DATE]+self::ZONE;
    private const FILTERS = ['account'=>self::ID,'asset'=>self::ID,'author'=>self::ID,'tag'=>self::ID];
    private const KIND = ['type'=>'string','enum'=>['expense','income','transfer','exchange','opening']];

    private static function object(array $fields, array $required=[], bool $extra=false): array
    {
        return ['type'=>'object','properties'=>$fields,'required'=>$required,'additionalProperties'=>$extra];
    }

    private static function items(array $fields): array
    {
        return ['items'=>['type'=>'array','items'=>self::object($fields,array_keys($fields),true)]];
    }

    private static function tool(string $name, string $title, string $description, array $input, array $required,
                                 array $output): Tool
    {
        $fields = ['budget'=>self::object(['id'=>self::TEXT,'name'=>self::TEXT],['id','name'])]+$output;
        return new Tool($name,$title,self::object($input,$required),$description,
            new ToolAnnotations(readOnlyHint:true,openWorldHint:false),
            outputSchema:self::object($fields,array_keys($fields),true));
    }

    public static function definitions(array $permissions): iterable
    {
        $text = self::TEXT;
        $id = self::ID;
        $named = ['id'=>$id,'name'=>$text];
        yield self::tool('get_budget','Подключение к бюджету',
            'Check the budget, member, role and permissions. Also returns timezone and mainAsset when catalog access is granted.',
            [],[],['member'=>self::object($named,['id','name'],true),'role'=>$text,
                'permissions'=>['type'=>'array','items'=>$text]]);
        if (!in_array('catalog:read',$permissions,true)) return;

        $ledger = in_array('transactions:read',$permissions,true);
        $catalogs = ['accounts','assets','categories','sources','tags','instruments'];
        if ($ledger) $catalogs[] = 'authors';
        $offset = ['nextOffset'=>['type'=>['integer','null']]];
        yield self::tool('find_catalog','Поиск в справочниках',
            'Look up IDs by case-insensitive name, code or full path. Skip hidden items by default. Accounts include folders. '
            .'Assets belong to the budget, instruments are available currencies. Repeat with nextOffset until null.',
            ['catalog'=>['type'=>'string','enum'=>$catalogs],'query'=>['type'=>'string','maxLength'=>160],
                'includeHidden'=>['type'=>'boolean']]+self::PAGE+self::OFFSET,['catalog'],
            ['catalog'=>$text]+self::items(['id'=>$text,'name'=>$text])+$offset);

        $money = ['assetId'=>$id,'assetCode'=>$text,'amount'=>$text];
        if (in_array('balances:read',$permissions,true)) {
            yield self::tool('balances','Остатки',
                'Balances by account and asset including hidden accounts. Choose either end of date or exact through (UTC). '
                .'Optional target values eligible balances on a date. A missing rate means null, never zero.',
                ['account'=>$id,'date'=>self::DATE,'through'=>['type'=>'string','format'=>'date-time'],
                    'target'=>$id]+self::ZONE,[],self::items(['accountId'=>$id,'account'=>$text]+$money)+self::ZONE);
        }
        if (!$ledger) return;
        $range = ['from'=>self::DATE,'to'=>self::DATE]+self::ZONE;
        yield self::tool('summary','Сводка за период',
            'Income, expenses (positive, including fees) and net separately per asset for inclusive dates. '
            .'Excludes transfers, exchanges and openings. Use breakdown to filter by category.',
            self::PERIOD+self::FILTERS,['from','to'],
            $range+self::items(['assetId'=>$id,'assetCode'=>$text,'income'=>$text,'expense'=>$text,'net'=>$text]));
        yield self::tool('breakdown','Расходы и доходы по статьям и периодам',
            'Server-side totals for one kind, converted to target (default main asset). Use ref for one category or source '
            .'with descendants. Groups are disjoint. Total covers every page. Missing rates make the affected totals null.',
            ['kind'=>['type'=>'string','enum'=>['expense','income']],'ref'=>$id,'target'=>$id,
             'groupBy'=>['type'=>'string','enum'=>['category','period','both'],'default'=>'category'],
             'step'=>['type'=>'string','enum'=>['day','month','year'],'default'=>'month'],
             'mode'=>['type'=>'string','enum'=>['historical','current'],'default'=>'historical'],
             'exceptions'=>['type'=>'string','enum'=>['only','exclude']]]
                +self::PERIOD+self::FILTERS+self::PAGE+self::OFFSET,['kind','from','to'],
            $range+['assetId'=>$id,'assetCode'=>$text,'total'=>['type'=>['string','null']],
                'missingAssetIds'=>['type'=>'array','items'=>$id]]+self::items(['amount'=>['type'=>['string','null']]])+$offset);

        $page = self::PAGE+['cursor'=>$text];
        $next = ['nextCursor'=>['type'=>['string','null']],'revision'=>$text];
        $line = self::object(['id'=>$text,'type'=>self::KIND,'accountId'=>$id,'account'=>$text,
            'occurredAt'=>['type'=>['string','null']],'localTime'=>['type'=>['string','null']],'note'=>$text]+$money,
            ['id','type','accountId','assetId','amount','occurredAt','localTime'],true);
        $transaction = ['id'=>$id,'type'=>self::KIND,'version'=>$text,'lines'=>['type'=>'array','items'=>$line]];
        yield self::tool('search_transactions','Поиск операций',
            'Newest first. Returns complete transactions, including unmatched lines. Opening balances ignore dates. '
            .'Repeat the filters and limit with nextCursor. On snapshot_changed restart at the first page.',
            self::PERIOD+self::FILTERS+['type'=>self::KIND,'category'=>$id,'source'=>$id,'text'=>$text]+$page,[],
            $range+self::items($transaction)+$next);
        yield self::tool('get_transaction','Одна операция',
            'Read one transaction by ID. Use its current version and line IDs before editing or voiding.',
            ['id'=>$id],['id'],$transaction+self::ZONE);
        yield self::tool('statement','Выписка по счёту',
            'Account movements, running balances and full-period totals per asset. Repeat filters and limit with nextCursor.',
            ['account'=>$id,'asset'=>$id]+self::PERIOD+$page,['account','from','to'],
            $range+['accountId'=>$id,'totals'=>['type'=>'array','items'=>['type'=>'object']]]
                +self::items(['transactionId'=>$id,'running'=>$text]+$money)+$next);
    }
}
