<?php
declare(strict_types=1);

namespace Drengi;

/** Both columns use the viewer's sign. Only a common instrument or an explicit pair identifies a currency. */
final class DebtComparison
{
    private array $balances = [];
    private array $index = [];
    private int $different = 0;
    private ?string $since = null;

    public static function compatible(array $a,array $b): bool
    {
        return $a['instrument']===$b['instrument'] || !str_starts_with($a['instrument']??'','iso:')
            || !str_starts_with($b['instrument']??'','iso:');
    }

    private function __construct(array $ours,array $other)
    {
        $mine=$ours['assets'];
        $theirs=$other['assets'];
        $agreed=array_column($other['pairs']??[],'peer','own');
        foreach ($ours['pairs']??[] as ['own'=>$a,'peer'=>$b]) {
            if (($agreed[$b]??null)!==$a || !isset($mine[$a],$theirs[$b]) || !self::compatible($mine[$a],$theirs[$b])) continue;
            $this->pair($mine[$a],$theirs[$b],true);
            unset($mine[$a],$theirs[$b]);
        }
        $left = self::instruments($mine);
        $right = self::instruments($theirs);
        foreach ($mine as $unit) {
            $key = $unit['instrument'];
            $match = $key!==null && count($left[$key])===1 && count($right[$key]??[])===1 ? $right[$key][0] : null;
            $this->pair($unit,$match===null?null:$theirs[$match],false);
            if ($match!==null) unset($theirs[$match]);
        }
        foreach ($theirs as $unit) $this->pair(null,$unit,false);
    }

    private static function instruments(array $units): array
    {
        $out = [];
        foreach ($units as $key=>$unit) if ($unit['instrument']!==null) $out[$unit['instrument']][]=$key;
        return $out;
    }

    private function pair(?array $own, ?array $peer, bool $manual): void
    {
        $i=count($this->balances);
        if ($own) $this->index['own'][$own['key']]=$i;
        if ($peer) $this->index['peer'][$peer['key']]=$i;
        $scale=max($own['scale']??0,$peer['scale']??0);
        $ownMinor=$own['opening']??'0';
        $peerMinor=bcsub('0',$peer['opening']??'0',0);
        unset($own['opening'],$peer['opening']);
        $this->balances[$i]=compact('own','peer','manual','scale','ownMinor','peerMinor')+['difference'=>'0','since'=>null];
        $this->update($i,null);
    }

    private function update(int $i, ?string $moment): void
    {
        $b=&$this->balances[$i];
        $rescale=static fn(string $side)=>bcmul($b[$side.'Minor'],'1'.str_repeat('0',$b['scale']-($b[$side]['scale']??0)),0);
        $delta=bcsub($rescale('own'),$rescale('peer'),0);
        if (($delta==='0')!==($b['difference']==='0')) {
            $this->different+=$delta==='0'?-1:1;
            $b['since']=$delta==='0'?null:$moment;
        }
        $b['difference']=$delta;
    }

    /** Combine every movement in the same second before checking equality, including both legs of an exchange. */
    private function advance(array $mine,array $theirs,int &$a,int &$b,string $through): void
    {
        while (true) {
            $time=min($mine[$a]['moment']??'~',$theirs[$b]['moment']??'~');
            if ($time>$through) return;
            $was=$this->different;
            $touched=[];
            while (($mine[$a]['moment']??null)===$time) {
                $r=$mine[$a++];
                $i=$this->index['own'][$r['asset']];
                $this->balances[$i]['ownMinor']=bcadd($this->balances[$i]['ownMinor'],$r['minor'],0);
                $touched[$i]=true;
            }
            while (($theirs[$b]['moment']??null)===$time) {
                $r=$theirs[$b++];
                $i=$this->index['peer'][$r['asset']];
                $this->balances[$i]['peerMinor']=bcsub($this->balances[$i]['peerMinor'],$r['minor'],0);
                $touched[$i]=true;
            }
            foreach ($touched as $i=>$_) $this->update($i,$time);
            if (!$was || !$this->different) $this->since=$this->different?$time:null;
        }
    }

    private function amounts(string $side): array
    {
        $values=[];
        foreach ($this->balances as $b) {
            if ($b[$side.'Minor']==='0') continue;
            $u=$b[$side];
            $values[]=['key'=>$u['key'],'code'=>$u['code'],'name'=>$u['name'],'scale'=>$u['scale'],'minor'=>$b[$side.'Minor']];
        }
        return $values;
    }

    private static function values(array $amounts): array
    {
        $values=[];
        foreach ($amounts as $u) $values[$u['key']]=[$u['scale'],$u['minor']];
        ksort($values);
        return $values;
    }

    /** One chronological pass for the selected instant and all independent historical confirmations. */
    public static function compare(array $mine,array $theirs,string $through,bool $marks=false): array
    {
        Clock::cutoff($through);
        if (isset($theirs['asOf']) || isset($mine['asOf'])) {
            Problem::check(($mine['asOf']??null)===$through && ($theirs['asOf']??null)===$through,
                'Можно сравнить только остатки на момент встречных данных.',409);
        }
        $state=new self($mine,$theirs);
        $points=[$through=>[]];
        if ($marks) {
            foreach (['own'=>$mine,'peer'=>$theirs] as $side=>$source) {
                foreach ($source['marks'] as $mark) $points[$mark['through']][]=[$side,$mark];
            }
            ksort($points);
        }
        $a=$b=0;
        $history=[];
        foreach ($points as $moment=>$stamps) {
            $state->advance($mine['rows'],$theirs['rows'],$a,$b,$moment);
            if ($moment===$through) {
                $result=['through'=>$through,'equal'=>!$state->different,'since'=>$state->since,'balances'=>$state->balances];
            }
            foreach ($stamps as [$side,$mark]) {
                if ($side==='peer') {
                    foreach ($mark['amounts'] as &$amount) $amount['minor']=bcsub('0',$amount['minor'],0);
                    unset($amount);
                }
                $now=$state->amounts($side);
                $changed=self::values($mark['amounts'])!==self::values($now) || $state->different>0;
                $history[]=$mark+compact('side','changed')+($changed?['own'=>$state->amounts('own'),'peer'=>$state->amounts('peer')]:[]);
            }
        }
        if ($marks) {
            usort($history,static fn($a,$b)=>strcmp($b['at'],$a['at']));
            $result['marks']=$history;
        }
        return $result;
    }
}
