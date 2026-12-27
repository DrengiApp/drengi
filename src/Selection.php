<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** The browser, Telegram and API clients use the same bookmark vocabulary. */
final class Selection
{
    public const PERIODS = ['today','yesterday','30d','month','last-month','year','all','after'];

    public static function resolve(Connection $db,string $zone,array $q,?string $account=null): array
    {
        if (!isset($q['period'])) return $q;
        Problem::check(!array_intersect(['from','to','timeBasis','fromAt','beforeAt'],array_keys($q))
            && ($q['type']??'')!=='opening','Выбери один способ задания периода.');
        $tz=Clock::zone($zone);
        $today=new \DateTimeImmutable('today',$tz);
        $month=$today->modify('first day of this month');
        $last=$month->modify('-1 day');
        $yesterday=$today->modify('-1 day');
        [$from,$to]=match ($q['period']) {
            'today'=>[$today,$today],
            'yesterday'=>[$yesterday,$yesterday],
            '30d'=>[$today->modify('-29 days'),$today],
            'month'=>[$month,$today],
            'last-month'=>[$last->modify('first day of this month'),$last],
            'year'=>[$today->setDate((int)$today->format('Y'),1,1),$today],
            'all'=>[Clock::day('1900-01-01'),$today],
            'after'=>[null,$today],
            default=>throw new Problem('Неизвестный период.'),
        };
        if (!$from) {
            $cut=$db->fetchOne("SELECT through FROM objects WHERE kind='account' AND id=?",[$account??$q['account']??'']);
            Problem::check((bool)$cut,'Для этого периода нужен сверенный счёт.');
            $q['after']=Clock::utc($cut);
            $from=Clock::cutoff($q['after'])->modify('+1 second')->setTimezone($tz);
        }
        return $q+['from'=>$from->format('Y-m-d'),'to'=>$to->format('Y-m-d')];
    }

    public static function telegram(Connection $db,string $page,array $q): ?string
    {
        if (!str_starts_with(Api::origin(),'https://')) return null;
        $book=$db->fetchAssociative('SELECT address,generation FROM current_book_address JOIN books USING(book)');
        return self::url($book['address'],$book['generation'],$page,$q);
    }

    /** Allowlist only. Never pass through a cursor, credential or draft. */
    public static function url(string $address,string $generation,string $page,array $q): string
    {
        $params=array_intersect_key($q,array_flip(['account','asset','ref','tag','author','recordedZone','recordedOffset',
            'text','exceptions','mode','target','section','include','through','receipt','completed','asof','archive',
            'debts','excluded','balanceAccount','balanceTarget']));
        if (isset($q['period'])) $params['period']=$q['period'];
        elseif (isset($q['timeBasis'])) {
            $params['basis']=$q['timeBasis'];
            if ($q['timeBasis']==='instant') $params['zone']='UTC';
            foreach (['fromAt'=>'start','beforeAt'=>'end'] as $key=>$to) {
                $params[$to]=isset($params['zone']) ? substr(Clock::utc($q[$key]),0,19) : $q[$key];
            }
        } elseif (isset($q['from'],$q['to'])) $params+=['from'=>$q['from'],'to'=>$q['to']];
        if (isset($q['type'])) $params['type']=$q['type'];
        if (isset($q['category']) || isset($q['source'])) $params['ref']=$q['category']??$q['source'];
        if (isset($q['timezone'])) $params['tz']=$q['timezone'];
        $params['v']=OperationLinks::stamp($generation,'');
        return Api::origin().'/?book='.rawurlencode($address).'#'.$page.'?'.
            str_replace(['%2F','%3A'],['/',':'],http_build_query($params,'','&',PHP_QUERY_RFC3986));
    }
}
