<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Load the book's account policies once, even for a whole journal selection. */
final readonly class PostingRules
{
    private array $accounts;
    public array $assets;

    public function __construct(Connection $db, private string $zone, array $proposed=[])
    {
        $accounts = $db->fetchAllAssociativeIndexed("SELECT id,name,through,array_to_json(allowed) AS rules FROM objects WHERE kind='account'");
        $assets = $db->fetchAllAssociativeIndexed('SELECT id,code,crypto,scale FROM assets');
        foreach ($proposed as $id=>$item) {
            if ($item['kind']==='account') $accounts[$id] = $item+['through'=>null,'rules'=>'[]'];
            if ($item['kind']==='asset') $assets[$id] = $item;
        }
        $this->accounts = $accounts;
        $this->assets = $assets;
    }

    /** Imported pairs can start with the credit or the fee. Keep ordinary split positions in their original order. */
    public static function ordered(array $lines): array
    {
        if (array_intersect(['transfer','exchange'],array_column($lines,'kind'))) {
            $order = static fn($l)=>$l['kind']==='expense'?2:(int)($l['minor']>0);
            usort($lines,static fn($a,$b)=>$order($a)<=>$order($b));
        }
        return $lines;
    }

    public static function operation(array $out): void
    {
        $kind = $out[0]['kind'];
        if (in_array($kind, ['transfer','exchange'],true)) {
            Problem::check(in_array(count($out),[2,3],true),'У операции должны быть обе стороны.');
            [$a,$b] = $out;
            Problem::check($b['kind']===$kind && $a['minor']<0 && $b['minor']>0
                && count(array_unique(array_column($out,'wall')))===1
                && count(array_unique(array_map(fn($r)=>strtotime($r['moment']), $out)))===1,
                'Проверь списание, зачисление и дату.');
            self::pair($a,$b);
            Problem::check(!isset($out[2]) || $out[2]['kind']==='expense', 'Комиссия должна быть расходом.');
        } else {
            Problem::check(count(array_unique(array_column($out,'kind')))===1, 'Разные виды операций в одной группе.');
        }
    }

    public static function pair(array $a, array $b): void
    {
        if ($a['kind']==='transfer') {
            Problem::check($a['account']!==$b['account'], 'Выбери два разных счёта.');
            Problem::check($a['asset']!==$b['asset'] || $a['minor']==='-'.$b['minor'],
                'В одной валюте суммы должны совпадать. Комиссию укажи отдельно.');
        } else {
            Problem::check($a['account']===$b['account'] && $a['asset']!==$b['asset'],
                'Обмен требует одного счёта и двух разных валют.');
        }
    }

    public function check(array $before, array $after, bool $once=false, bool $bulk=false, ?string $mergedAsset=null): void
    {
        foreach (array_merge($before,$after) as $row) {
            $account = $this->accounts[$row['account']];
            if ($account['through'] && ($row['kind']==='opening' || strtotime($row['moment']) <= strtotime($account['through']))) {
                $at=(new \DateTimeImmutable($account['through']))->setTimezone(Clock::zone($this->zone));
                throw new Problem('«'.$account['name'].'» сверено по '.$at->format('d.m.Y H:i:s P').' включительно. Период закрыт.',
                    409,['code'=>'account_reconciled']);
            }
        }
        if ($once) return;
        $warnings = [];
        foreach ($after as $i=>$row) {
            if ($bulk && $row['account']===$before[$i]['account'] && $row['asset']===$before[$i]['asset']) continue;
            $a = $this->accounts[$row['account']];
            $allowed = json_decode($a['rules']);
            $c = $this->assets[$row['asset']];
            if ($allowed && !in_array($row['asset'],$allowed,true) && !in_array($mergedAsset,$allowed,true)
                && !in_array($c['crypto']?'crypto':'fiat',$allowed,true)) {
                $warnings[] = $c['code'].' — «'.$a['name'].'»';
            }
        }
        if ($warnings) {
            throw new Problem('Валюта вне списка счёта. '.implode(', ',array_unique($warnings)),409,
                ['code'=>'asset_not_allowed','allowOnce'=>!$bulk]);
        }
    }
}
