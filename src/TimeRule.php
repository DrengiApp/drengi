<?php
declare(strict_types=1);

namespace Drengi;

use DateTimeImmutable as Date;
use DateTimeZone as Zone;

/** Source period and destination clock are independent. Offsets always describe the destination. */
final readonly class TimeRule
{
    private ?Zone $target;
    private ?int $offset;
    private string $name;
    private ?string $wall;

    public function __construct(private array $rule,private Zone $viewer)
    {
        $mode=$rule['mode']??null;
        $single=isset($rule['id']);
        $fields=$single?['id','expectedVersion']:['filter'];
        if ($mode==='shift') {
            $fields[]='shiftSeconds';
            Problem::check(is_int($rule['shiftSeconds']??null) && $rule['shiftSeconds']!==0
                && abs($rule['shiftSeconds'])<=6400000000,'Укажи поправку в секундах со знаком.');
        } elseif ($mode==='set' && $single) {
            $fields[]='wall';
            Problem::check(is_string($rule['wall']??null),'Укажи точное местное время.');
        } else {
            Problem::check(in_array($mode,['keepWall','keepInstant'],true),'Выбери действие со временем. Точную дату можно задать одной операции.');
        }
        Problem::check(!array_diff(array_keys($rule),[...$fields,'mode','targetZone','targetOffset'])
            && !in_array(null,$rule,true),'Проверь поля правила.');
        $this->wall=isset($rule['wall'])?TimeFilter::stamp($rule['wall'],false):null;
        Problem::check((isset($rule['targetZone']) || isset($rule['targetOffset']))
            && is_string($rule['targetZone']??'') && is_string($rule['targetOffset']??''),
            'Выбери целевой пояс или укажи точное смещение от UTC.');
        $this->target=isset($rule['targetZone'])?Clock::zone($rule['targetZone']):null;
        $this->offset=isset($rule['targetOffset'])?TimeFilter::seconds($rule['targetOffset']):null;
        $this->name=$this->target?->getName()??TimeFilter::offset($this->offset);
    }

    public function change(array $row): array
    {
        $mode=$this->rule['mode'];
        if ($mode==='keepWall' || $mode==='set') {
            $wall=$this->wall??$row['wall'];
            // An explicit offset resolves a fold. A round trip through the named zone also detects gaps.
            $stamp=$this->offset===null ? strtotime(Clock::at($wall,$this->name)[1])
                : strtotime($wall.' UTC')-$this->offset;
        } else {
            $stamp=strtotime($row['moment'])+($this->rule['shiftSeconds']??0);
        }
        $instant=new Date('@'.$stamp);
        $offset=$this->target?->getOffset($instant)??$this->offset;
        Problem::check($this->offset===null || $this->offset===$offset,
            'Смещение не подходит к поясу на эту дату. Проверь перевод часов.');
        $row['wall']=gmdate(Clock::FORMAT,$stamp+$offset);
        Clock::day(substr($row['wall'],0,10));
        $row['zone']=$this->name;
        if ($stamp!==strtotime($row['moment'])) {
            $row['moment']=gmdate('Y-m-d\TH:i:s\Z',$stamp);
            $row['when']=$instant->setTimezone($this->viewer)->format(Clock::FORMAT);
        }
        return $row;
    }
}
