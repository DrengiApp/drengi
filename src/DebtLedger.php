<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Account projection. Never serialize an operation, a catalog row or an author for a peer. */
final readonly class DebtLedger
{
    public function __construct(private Connection $db, private array $link) {}

    private function key(string $asset): string
    {
        return 'u'.substr(hash('sha256',$this->link['id'].':'.$asset),0,32);
    }

    /** A balance badge needs just an aggregate. Private line IDs stay on the local side of the comparison. */
    public function read(bool $own=false,?string $balanceAt=null): array
    {
        $account=$this->link['account'];
        $balances=$this->link['scope']==='balances';
        if ($balances) $balanceAt??=Clock::utc('now');
        $params=[$account];
        $opening="kind='opening'";
        if ($balanceAt!==null) {
            Clock::cutoff($balanceAt);
            $params=[$balanceAt,$account];
            $opening="kind='opening' OR moment<=?";
        }
        $assets=$keys=$rows=$marks=[];
        foreach ($this->db->iterateAssociative("SELECT a.id,a.code,a.name,a.scale,a.instrument,s.opening
            FROM (SELECT asset,coalesce(sum(minor) FILTER (WHERE $opening),0)::text AS opening
                FROM entries WHERE account=? GROUP BY asset) s JOIN assets a ON a.id=s.asset
            ORDER BY a.position,a.id",$params) as $u) {
            if ($balances && $u['opening']==='0') continue;
            $key=$keys[$u['id']]=$this->key($u['id']);
            unset($u['id']);
            $assets[$key]=compact('key')+$u;
        }
        if ($balanceAt===null) {
            $extra=$own?',e.id::text AS id':($this->link['scope']==='notes'?', '.TagNotes::sql().' AS note':'');
            foreach ($this->db->iterateAssociative("SELECT e.asset,e.wall,
                to_char(e.moment AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS moment,e.minor::text $extra
                FROM entries e WHERE e.account=? AND e.kind<>'opening' ORDER BY e.moment,e.id",[$account]) as $row) {
                $row['asset']=$keys[$row['asset']];
                $rows[]=$row;
            }
            foreach ($this->db->iterateAssociative('SELECT created,through,amounts,link_id FROM debt_marks WHERE account=? ORDER BY created,request',
                [$account]) as $row) {
                $amounts=json_decode($row['amounts'],true,8,JSON_THROW_ON_ERROR);
                foreach ($amounts as &$u) $u['key']=$this->key($u['key']);
                unset($u);
                $marks[]=['at'=>Clock::utc($row['created']),'through'=>Clock::utc($row['through']),
                    'previous'=>$row['link_id']!==$this->link['id'],'amounts'=>$amounts];
            }
        }
        $pairs=array_values(array_filter(json_decode($this->link['mapping'],true,8,JSON_THROW_ON_ERROR),
            static fn($p)=>isset($assets[$p['own']])));
        return compact('assets','rows','marks','pairs')+($balances?['asOf'=>$balanceAt]:[]);
    }

    /** The badge only needs current totals. Keep scheduled changes so they take effect even while offline. */
    public static function summary(array $peer,string $through): array
    {
        if (isset($peer['asOf'])) return $peer;
        $assets=$peer['assets'];
        $rows=[];
        foreach ($peer['rows'] as $row) {
            $key=$row['asset'];
            if ($row['moment']>$through) {
                $rows[]=['moment'=>$row['moment'],'asset'=>$key,'minor'=>$row['minor']];
            } else {
                $assets[$key]['opening']=bcadd($assets[$key]['opening'],$row['minor'],0);
            }
        }
        return compact('assets','rows')+['pairs'=>$peer['pairs']??[]];
    }

    public static function quote(array $comparison,string $id): string
    {
        $parts=[];
        foreach ($comparison['balances'] as $b) {
            if ($b['ownMinor']==='0' && $b['peerMinor']==='0') continue;
            $parts[]=[$b['own']['key']??null,$b['own']['scale']??null,$b['ownMinor'],
                $b['peer']['key']??null,$b['peer']['scale']??null,$b['peerMinor']];
        }
        sort($parts);
        return hash('sha256',json_encode([$id,$comparison['through'],$parts],JSON_THROW_ON_ERROR));
    }

    /** The decision applies to the exact instant and amounts reviewed, even if they have moved in lockstep since. */
    public function stamp(array $peer,array $decision): void
    {
        Problem::check($this->link['scope']!=='balances','В режиме «Только остатки» нет подтверждений.',409);
        $through=$decision['through'];
        Problem::check(Clock::cutoff($through)->getTimestamp()<=time(),'Нельзя подтвердить будущий остаток.');
        $comparison=DebtComparison::compare($this->read(),$peer,$through);
        Problem::check($comparison['equal'] && hash_equals(self::quote($comparison,$this->link['id']),$decision['quote']),
            'Остатки изменились. Проверь суммы ещё раз.',409);
        $ids=[];
        foreach ($this->db->fetchFirstColumn('SELECT id FROM assets') as $id) $ids[$this->key($id)]=$id;
        $amounts=[];
        foreach ($comparison['balances'] as $b) {
            if ($b['ownMinor']==='0') continue;
            $u=$b['own'];
            $amounts[]=['key'=>$ids[$u['key']],'code'=>$u['code'],'name'=>$u['name'],'scale'=>$u['scale'],'minor'=>$b['ownMinor']];
        }
        $this->db->executeStatement('INSERT INTO debt_marks(account,link_id,request,through,amounts) VALUES (?,?,?,?,?)
            ON CONFLICT (book,request) DO NOTHING',[$this->link['account'],$this->link['id'],$decision['request'],$through,json_encode($amounts,JSON_THROW_ON_ERROR)]);
    }
}
