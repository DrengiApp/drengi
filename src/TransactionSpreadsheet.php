<?php
declare(strict_types=1);

namespace Drengi;

use XMLReader;
use ZipArchive;

/** Read a single flat worksheet. Only XML parts inside this upload are opened. */
final class TransactionSpreadsheet
{
    private array $shared = [];
    private array $numeric = [];
    private bool $calendar1904 = false;
    private string $path;
    public array $sheets = [];
    public bool $formulas = false;
    public int $corrected = 0;

    public function __construct(private ZipArchive $zip, int $index)
    {
        $paths = [];
        foreach (self::xml($zip,'xl/_rels/workbook.xml.rels') as $node) {
            if ($node->localName!=='Relationship' || $node->getAttribute('TargetMode')==='External') continue;
            $target = $node->getAttribute('Target')??'';
            if (preg_match('~^(?:/?xl/)?(worksheets/[a-zA-Z0-9_-]+\.xml)$~D',$target,$m)) {
                $paths[$node->getAttribute('Id')] = 'xl/'.$m[1];
            }
        }
        foreach (self::xml($zip,'xl/workbook.xml') as $node) {
            if ($node->localName==='workbookPr') $this->calendar1904 = in_array($node->getAttribute('date1904'),['true','1'],true);
            if ($node->localName!=='sheet' || !in_array($node->getAttribute('state'),[null,'visible'],true)) continue;
            $id = $node->getAttribute('r:id');
            if (!isset($paths[$id])) continue;
            if (count($this->sheets)===$index) $this->path = $paths[$id];
            $this->sheets[] = mb_substr($node->getAttribute('name')??$id,0,100);
        }
        Problem::check(isset($this->path),'В XLSX нет выбранного видимого листа.');
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            foreach (self::xml($zip,'xl/sharedStrings.xml') as $node) {
                if ($node->localName!=='si') continue;
                $this->shared[] = $node->readString();
                Problem::check(count($this->shared)<=750000 && memory_get_usage(true)<190*1024*1024,'Слишком большой словарь XLSX.');
            }
        }
    }

    public static function xml(ZipArchive $zip, string $name, bool $elementsOnly=true): \Generator
    {
        $stream = $zip->getStream($name);
        Problem::check((bool)$stream,'Не найден раздел таблицы.');
        $old = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $xml = XMLReader::fromStream($stream,flags:LIBXML_NONET|LIBXML_COMPACT);
            while ($xml->read()) {
                Problem::check($xml->nodeType!==XMLReader::DOC_TYPE && $xml->depth<64,'Неподдерживаемая структура таблицы.');
                if (!$elementsOnly || $xml->nodeType===XMLReader::ELEMENT) yield $xml;
            }
            Problem::check(!libxml_get_last_error(),'Повреждён XML внутри таблицы.');
        } finally {
            if (isset($xml)) $xml->close();
            if (is_resource($stream)) fclose($stream);
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    public function rows(): \Generator
    {
        $row = [];
        $n = $column = 0;
        $type = null;
        foreach (self::xml($this->zip,$this->path) as $node) {
            switch ($node->localName) {
                case 'row':
                    if ($row) yield $n=>$row;
                    $row = $this->numeric = [];
                    $n = (int)($node->getAttribute('r')??$n+1);
                    $column = -1;
                    break;
                case 'c':
                    if (preg_match('/^([A-Z]{1,3})[0-9]+$/D',$node->getAttribute('r')??'',$m)) {
                        $column = 0;
                        foreach (str_split($m[1]) as $letter) $column = $column*26+ord($letter)-64;
                        --$column;
                    } else ++$column;
                    $type = $node->getAttribute('t');
                    break;
                case 'f':
                    $this->formulas = true;
                    break;
                case 'v':
                case 'is':
                    if ($n<=0 || $column<0) break;
                    $text = trim($node->readString());
                    if ($type==='s') {
                        Problem::check(isset($this->shared[$text]),"Строка $n. Не найден текст ячейки XLSX.");
                        $text = trim($this->shared[$text]);
                    }
                    if ($text==='') break;
                    Problem::check($column<128 && strlen($text)<=131072,"Строка $n. Слишком много данных в XLSX.");
                    if ($column>=count($row)) $row = array_pad($row,$column+1,'');
                    $this->numeric[$column] = $node->localName==='v' && ($type===null || $type==='n');
                    $row[$column] = $text;
                    break;
            }
        }
        if ($row) yield $n=>$row;
    }

    public function amount(int $column, string $value): string
    {
        // A two-decimal amount can arrive as e.g. 7.350000000000001 in a numeric cell.
        if (!($this->numeric[$column]??false) || !preg_match('/^[+-]?\d{1,20}\.\d{14,18}$/D',$value)) return $value;
        $rounded = bcround($value,2);
        $error = abs((float)bcsub($value,$rounded,18));
        if (!$error || $error>min(1e-14,abs((float)$rounded)*PHP_FLOAT_EPSILON)) return $value;
        ++$this->corrected;
        return $rounded;
    }

    public function date(string $date, string $time): string
    {
        if (preg_match('/^\d{1,5}(?:\.\d+)?$/D',$date)) {
            $day = (int)$date;
            Problem::check($this->calendar1904 || $day!==60,'Несуществующая дата Excel.');
            $base = $this->calendar1904?'1904-01-01':($day<60?'1899-12-31':'1899-12-30');
            $seconds = (int)round((float)$date*86400);
            Problem::check($time==='' || $seconds%86400===0,'Время указано дважды.');
            $date = gmdate($seconds%86400===0?'Y-m-d':'Y-m-d H:i:s',strtotime($base.' UTC')+$seconds);
        }
        if (preg_match('/^0(?:\.\d+)?$/D',$time)) $time = gmdate('H:i:s',(int)round((float)$time*86400));
        return trim($date.' '.$time);
    }
}
