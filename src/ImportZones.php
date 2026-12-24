<?php
declare(strict_types=1);

namespace Drengi;

use DateTimeZone;

/** Compare clocks on the dates in the file. A city is only an example of a matching clock. */
final class ImportZones
{
    public readonly array $offsets;
    private array $candidates = [];
    private array $zones = [];
    private array $votes = [];
    private array $totals = [];
    private array $accounts = [];

    public function __construct(private string $selected, string $viewer, array $walls)
    {
        sort($walls,SORT_NUMERIC);
        $profiles = [];
        $examples = [$selected,$viewer,'UTC','Europe/Podgorica','Europe/Sofia','Europe/Moscow',
            'Europe/London','America/New_York','Asia/Tbilisi','Asia/Tokyo'];
        foreach (array_unique([...$examples,...DateTimeZone::listIdentifiers()]) as $id) {
            $tz = new DateTimeZone($id);
            $changes = $tz->getTransitions($walls[0]-86400,end($walls)+86401);
            $profile = [$walls[0]=>$changes[0]['offset']];
            foreach ($changes as $i=>$change) {
                if (!$i) continue;
                $offset = $change['offset'];
                $old = $changes[$i-1]['offset'];
                if ($offset===$old) continue;
                $index = ImportDuplicates::lowerBound($walls,$change['ts']+min($old,$offset));
                if (!isset($walls[$index])) break;
                // Never suggest a zone that would put a row in a gap or repeated hour.
                if ($walls[$index]<$change['ts']+max($old,$offset)) continue 2;
                $profile[$walls[$index]] = $offset;
            }
            // Changes between two rows can cancel each other out.
            $previous = null;
            foreach ($profile as $start=>$seconds) {
                // Clock::at writes offsets with minute precision, even for historical local time.
                $offset = intdiv($seconds,60)*60;
                if ($previous===$offset) unset($profile[$start]);
                else $profile[$start] = $offset;
                $previous = $offset;
            }
            $key = serialize($profile);
            if (isset($profiles[$key])) continue;
            $profiles[$key] = true;
            $offsets = $this->zones[$id] = array_values(array_unique($profile));
            $periods = [array_keys($profile),array_values($profile)];
            foreach ($offsets as $offset) $this->candidates[$offset][$id] = $periods;
        }
        $this->offsets = array_keys($this->candidates);
    }

    public function match(string $key, int $at, int $wall, int $offset, ?string $account): void
    {
        // Repeating a line cannot turn one existing operation into several votes.
        $vote = $key.$at.':'.$offset;
        if (isset($this->votes[$vote])) return;
        $this->votes[$vote] = true;
        foreach ($this->candidates[$offset] as $zone=>[$starts,$offsets]) {
            if (count($starts)>1 && $offsets[ImportDuplicates::lowerBound($starts,$wall+1)-1]!==$offset) continue;
            $this->totals[$zone] = ($this->totals[$zone]??0)+1;
            if ($account!==null) $this->accounts[$account][$zone] = ($this->accounts[$account][$zone]??0)+1;
        }
    }

    private static function best(array $scores): ?string
    {
        arsort($scores);
        $counts = array_values($scores);
        return ($counts[0]??0)-($counts[1]??0)>=2 ? array_key_first($scores) : null;
    }

    public function hint(): ?array
    {
        $groups = [];
        foreach ($this->accounts as $id=>$scores) {
            if ($zone = self::best($scores)) {
                $groups[$zone] ??= ['zone'=>$zone,'offsets'=>$this->zones[$zone],'accounts'=>[]];
                $groups[$zone]['accounts'][] = ['id'=>$id,'matches'=>$scores[$zone]];
            }
        }
        $zone = self::best($this->totals);
        if ($zone && $groups && !isset($groups[$zone])) {
            $groups[$zone] = ['zone'=>$zone,'offsets'=>$this->zones[$zone],'accounts'=>[],'matches'=>$this->totals[$zone]];
        }
        if (count($groups)>1) return ['groups'=>array_values($groups),'suggestion'=>null];
        if (!$zone || $zone===$this->selected) return null;
        return ['groups'=>[],'suggestion'=>['zone'=>$zone,'offsets'=>$this->zones[$zone],
            'matches'=>$this->totals[$zone],'current'=>$this->totals[$this->selected]??0]];
    }
}
