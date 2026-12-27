<?php
declare(strict_types=1);

namespace Drengi;

use BcMath\Number;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class DebtView
{
    private DebtLinks $links;

    public function __construct(private Connection $db,string $origin,private string $zone)
    {
        $this->links=new DebtLinks($db,$origin);
    }

    private static function status(array $link): array
    {
        $local=$link['state']==='local';
        return [
            'account'=>$link['account'],'id'=>$link['id'],'state'=>$link['state'],'scope'=>$link['scope'],'notes'=>$link['scope']==='notes',
            'origin'=>$link['origin'],'protocol'=>$local?DebtLinks::PROTOCOL:$link['protocol'],
            'expires'=>$link['expires']?Clock::utc($link['expires']):null,
            'checked'=>$link['checked']?Clock::utc($link['checked']):null,
            'stale'=>$link['checked'] && strtotime($link['checked'])<time()-3600,
            'busy'=>$link['lease']!==null || ($link['due'] && strtotime($link['due'])<=time()),
            'issue'=>$link['issue'],'pendingMark'=>$link['pending_mark']!==null,'markIssue'=>$link['mark_issue'],
        ];
    }

    public function listing(): array
    {
        $out=[];
        $through=Clock::utc('now');
        foreach ($this->db->iterateAssociative('SELECT account,id,state,scope,issuer,partner,origin,checked,protocol,
            expires,due,lease,issue,mark_issue,pending_mark,mapping,coalesce(summary,replica) AS replica
            FROM debt_links WHERE expires IS NULL OR expires>now()') as $link) {
            $peer=$this->links->peer($link,$through);
            $equal=null;
            $differences=[];
            if ($peer) {
                $moment=$peer['asOf']??$through;
                $mine=(new DebtLedger($this->db,$link))->read(balanceAt:$moment);
                $result=DebtComparison::compare($mine,$peer,$moment);
                $equal=$result['equal'];
                foreach ($result['balances'] as $b) {
                    if ($b['difference']==='0') continue;
                    $differences[]=['scale'=>$b['scale'],'code'=>($b['own']??$b['peer'])['code'],'minor'=>$b['difference']];
                }
            }
            $out[]=self::status($link)+compact('equal','differences')+['asOf'=>$peer['asOf']??null];
        }
        return $out;
    }

    /** Selection by local calendar only affects the list. Current divergence can predate the visible period. */
    private function range(array $p): array
    {
        [$start,$stop]=Clock::range($p['from']??'',$p['to']??'',$this->zone);
        return [Clock::utc($start),Clock::utc($stop)];
    }

    public function show(array $p,bool $web=true): array
    {
        $account=$p['account']??'';
        $link=$this->links->row($account,$p['link']??null);
        $peer=$this->links->peer($link);
        unset($link['replica'],$link['summary']);
        $status=self::status($link);
        if (!$web) unset($status['id'],$status['origin'],$status['markIssue'],$status['pendingMark']);
        $light=$link['scope']==='balances';
        Problem::check(!$light || !isset($p['through']),'Доступны только остатки на момент обмена.',409);
        if (!$peer) return ['status'=>$status,'equal'=>null];
        $through=$peer['asOf']??$p['through']??Clock::utc('now');
        $mine=(new DebtLedger($this->db,$link))->read($web,$peer['asOf']??null);
        $compare=DebtComparison::compare($mine,$peer,$through,true);
        $result=['status'=>$status]+$compare;
        if (!$web) return $result;
        $mapping=DebtLinks::mapping($mine,$peer);
        if ($light) return $result+compact('mapping')+['quote'=>null];
        $quote=$compare['equal'] && Clock::cutoff($through)->getTimestamp()<=time()
            ? DebtLedger::quote($compare,$link['id']) : null;
        [$start,$stop]=$this->range($p);
        $offset=$p['offset']??0;
        Problem::check(is_int($offset) && $offset>=0 && $offset<=10000000);
        $page=self::page($mine,$peer,$start,$stop,$offset,60,!empty($p['asc']));
        $details=(new Reports($this->db,$this->zone))->debtLines($account,array_column($page['rows'],'id'));
        foreach ($page['rows'] as &$r) {
            if (isset($r['id'])) {
                $r['line']=$details[$r['id']];
                unset($r['id']);
            }
        }
        return $result+compact('quote','mapping')+$page+['snapshot'=>self::snapshot($link,$peer)];
    }

    private static function snapshot(array $link,array $peer): string
    {
        return hash('sha256',json_encode([$link['id'],$peer],JSON_THROW_ON_ERROR));
    }

    /** Count each movement independently. A time shared by both columns implies no matching relationship. */
    private static function window(array $source,string $side,string $start,string $stop): array
    {
        $running=[];
        foreach ($source['assets'] as $key=>$unit) {
            $running[$key]=$side==='own'?$unit['opening']:bcsub('0',$unit['opening'],0);
        }
        $first=$last=0;
        foreach ($source['rows'] as $r) {
            if ($r['moment']>=$stop) break;
            ++$last;
            if ($r['moment']>=$start) continue;
            ++$first;
            $key=$r['asset'];
            $running[$key]=$side==='own'?bcadd($running[$key],$r['minor'],0):bcsub($running[$key],$r['minor'],0);
        }
        return compact('running','first','last');
    }

    private static function movements(array $source,string $side,array $window): \Generator
    {
        $running=$window['running'];
        for ($i=$window['first'];$i<$window['last'];++$i) {
            $r=$source['rows'][$i];
            if ($side==='peer') $r['minor']=bcsub('0',$r['minor'],0);
            $key=$r['asset'];
            $running[$key]=bcadd($running[$key],$r['minor'],0);
            yield $r+['side'=>$side,'running'=>$running[$key]];
        }
    }

    private static function page(array $mine,array $peer,string $start,string $stop,int $offset,int $limit,bool $asc): array
    {
        $a=self::window($mine,'own',$start,$stop);
        $b=self::window($peer,'peer',$start,$stop);
        $total=$a['last']-$a['first']+$b['last']-$b['first'];
        $initial=['own'=>$a['running'],'peer'=>$b['running']];
        $own=self::movements($mine,'own',$a);
        $other=self::movements($peer,'peer',$b);
        $begin=$asc?$offset:max(0,$total-$offset-$limit);
        $end=$asc?min($offset+$limit,$total):$total-$offset;
        $rows=[];
        for ($i=0;$i<$end;++$i) {
            $next=($own->current()['moment']??'~')<=($other->current()['moment']??'~')?$own:$other;
            if ($i>=$begin) $rows[]=$next->current();
            $next->next();
        }
        if (!$asc) $rows=array_reverse($rows);
        return compact('rows','initial','total');
    }

    private function statement(array $p): array
    {
        $link=$this->links->row($p['account']??'',$p['link']??null);
        $peer=$this->links->peer($link);
        Problem::check($link['scope']!=='balances','Связь открывает только остатки.',409);
        Problem::check((bool)$peer,'Встречная выписка пока недоступна.',409);
        [$start,$stop]=$this->range($p);
        return [$link,$peer,$start,$stop,self::snapshot($link,$peer)];
    }

    public function peerPage(array $p,int $offset,int $limit): array
    {
        [$link,$peer,$start,$stop,$snapshot]=$this->statement($p);
        $page=self::page(['assets'=>[],'rows'=>[]],$peer,$start,$stop,$offset,$limit,false);
        $units=[];
        foreach ($peer['assets'] as $unit) {
            $unit['initial']=$page['initial']['peer'][$unit['key']];
            unset($unit['opening']);
            $units[]=$unit;
        }
        return ['items'=>$page['rows'],'total'=>$page['total'],'assets'=>$units,'snapshot'=>$snapshot,
            'checked'=>$link['checked']?Clock::utc($link['checked']):null,'notes'=>$link['scope']==='notes'];
    }

    public function download(array $p,string $book): StreamedResponse
    {
        [$link,$peer,$start,$stop,$snapshot]=$this->statement($p);
        Problem::check($snapshot===($p['snapshot']??'') && $link['id']===($p['link']??''),
            'Встречная выписка изменилась. Обнови данные и повтори экспорт.',409);
        $name="Drengi-$book-peer-{$p['from']}-{$p['to']}";
        return TableFile::download($p['format']??'',$name,'Встречная выписка',
            self::export($peer,$start,$stop,$link['scope']==='notes'));
    }

    private static function export(array $peer,string $start,string $stop,bool $notes): \Generator
    {
        $window=self::window($peer,'peer',$start,$stop);
        $line=static function(string $key,string $running,?array $r) use ($peer,$notes,$start) {
            $u=$peer['assets'][$key];
            $amount=static fn($minor)=>new Number(bcdiv($minor,'1'.str_repeat('0',$u['scale']),$u['scale']));
            return ['Момент UTC'=>$r['moment']??$start,'Время записи'=>$r['wall']??'На начало периода',
                'Валюта'=>$u['code'],'Название'=>$u['name'],'Движение'=>$r?$amount($r['minor']):null,
                'Остаток'=>$amount($running)]+($notes?['Примечание'=>$r['note']??'']:[]);
        };
        foreach ($window['running'] as $key=>$minor) if ($minor!=='0') yield $line((string)$key,$minor,null);
        foreach (self::movements($peer,'peer',$window) as $r) yield $line($r['asset'],$r['running'],$r);
    }
}
