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
            $key=$keys[$u['id']]=$this->key($u['id']);
            unset($u['id']);
            $assets[$key]=compact('key')+$u;
        }
        if ($balanceAt===null) {
            $extra=$own?',e.id::text AS id':($this->link['notes']?', '.TagNotes::sql().' AS note':'');
            foreach ($this->db->iterateAssociative("SELECT e.asset,e.wall,
                to_char(e.moment AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS moment,e.minor::text $extra
                FROM entries e WHERE e.account=? AND e.kind<>'opening' ORDER BY e.moment,e.id",[$account]) as $row) {
                $row['asset']=$keys[$row['asset']];
                $rows[]=$row;
            }
            foreach ($this->db->iterateAssociative('SELECT created,through,amounts FROM debt_marks WHERE account=? ORDER BY created,request',
                [$account]) as $row) {
                $amounts=json_decode($row['amounts'],true,8,JSON_THROW_ON_ERROR);
                foreach ($amounts as &$u) $u['key']=$this->key($u['key']);
                unset($u);
                $marks[]=['at'=>Clock::utc($row['created']),'through'=>Clock::utc($row['through']),'amounts'=>$amounts];
            }
        }
        return compact('assets','rows','marks');
    }

    /** The badge only needs current totals. Keep scheduled changes so they take effect even while offline. */
    public static function summary(array $peer,string $through): array
    {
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
        return compact('assets','rows');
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
    public function stamp(array $peer,array $pairs,array $decision): void
    {
        $through=$decision['through'];
        Problem::check(Clock::cutoff($through)->getTimestamp()<=time(),'Нельзя подтвердить будущий остаток.');
        $comparison=DebtComparison::compare($this->read(),$peer,$pairs,$through);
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
        $this->db->executeStatement('INSERT INTO debt_marks(account,request,through,amounts) VALUES (?,?,?,?)
            ON CONFLICT (book,request) DO NOTHING',[$this->link['account'],$decision['request'],$through,json_encode($amounts,JSON_THROW_ON_ERROR)]);
    }
}
