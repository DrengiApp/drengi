<?php
declare(strict_types=1);

namespace Drengi;

use XMLReader;
use ZipArchive;

/** Read one flat sheet. ODS stores all sheets and their typed values in content.xml. */
final class TransactionOds
{
    public const MIME = 'application/vnd.oasis.opendocument.spreadsheet';
    private const OFFICE = 'urn:oasis:names:tc:opendocument:xmlns:office:1.0';
    private const TABLE = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    private const STYLE = 'urn:oasis:names:tc:opendocument:xmlns:style:1.0';
    private const TEXT = 'urn:oasis:names:tc:opendocument:xmlns:text:1.0';

    public array $sheets = [];
    public array $currencies = [];
    public bool $formulas = false;

    public function __construct(private ZipArchive $zip, private int $index) {}

    public function rows(): \Generator
    {
        $hidden = $sheets = [];
        $style = null;
        $spreadsheet = $active = false;
        $rowDepth = null;
        $number = $count = $bytes = 0;
        foreach (TransactionSpreadsheet::xml($this->zip,'content.xml',false) as $node) {
            $start = $node->nodeType===XMLReader::ELEMENT;
            if (!$start && $node->nodeType!==XMLReader::END_ELEMENT) continue;
            if ($node->namespaceURI===self::STYLE && $node->depth<=3) {
                if ($node->localName==='style') $style = $start ? $node->getAttributeNs('name',self::STYLE) : null;
                if ($start && $style!==null && $node->localName==='table-properties'
                    && in_array($node->getAttributeNs('display',self::TABLE),['false','0'],true)) {
                    Problem::check(count($hidden)<1024 && strlen($style)<=512,'Слишком много скрытых стилей ODS.');
                    $hidden[$style] = true;
                }
            }
            if ($node->depth===2) {
                $spreadsheet = $start && $node->namespaceURI===self::OFFICE && $node->localName==='spreadsheet';
            }
            if (!$spreadsheet || $node->namespaceURI!==self::TABLE) continue;
            if ($node->localName==='table' && $node->depth===3) {
                $active = false;
                if (!$start || isset($hidden[$node->getAttributeNs('style-name',self::TABLE)??''])) continue;
                Problem::check(count($sheets)<1024,'Слишком много листов ODS.');
                $active = count($sheets)===$this->index && !$node->isEmptyElement;
                $sheets[] = mb_substr($node->getAttributeNs('name',self::TABLE)??'Лист '.(count($sheets)+1),0,100);
                continue;
            }
            if (!$active) continue;
            if ($node->localName==='table-row') {
                if ($start) {
                    Problem::check($rowDepth===null,'Вложенные таблицы ODS не поддерживаются.');
                    $repeat = self::repeat($node->getAttributeNs('number-rows-repeated',self::TABLE));
                    $rowDepth = $node->depth;
                    $row = $currencies = [];
                    $column = $size = 0;
                    if (!$node->isEmptyElement) continue;
                }
                // Calc can encode the entire empty tail of a sheet in one row.
                if ($row) {
                    $count += $repeat;
                    $bytes += $size*$repeat;
                    Problem::check($count<=150001 && $bytes<=BookArchive::MAX_ZIP,'Слишком много данных в ODS. Раздели файл на части.');
                    for ($i=1;$i<=$repeat;++$i) {
                        $this->currencies = $currencies;
                        yield ($number+$i)=>$row;
                    }
                }
                $number += $repeat;
                $rowDepth = null;
            } elseif ($start && $rowDepth!==null && $node->depth===$rowDepth+1
                && in_array($node->localName,['table-cell','covered-table-cell'],true)) {
                $width = self::repeat($node->getAttributeNs('number-columns-repeated',self::TABLE));
                $currency = $node->getAttributeNs('currency',self::OFFICE);
                $value = $node->localName==='table-cell' ? $this->cell($node) : '';
                $column += $width;
                if ($value==='') continue;
                Problem::check($column<=128 && strlen($value)<=131072,'Слишком много столбцов или слишком длинная ячейка ODS.');
                if ($currency!==null && preg_match('/^[a-z]{3}$/iD',$currency) && !preg_match('/^[+-]?0+(?:\.0+)?$/D',$value)) {
                    for ($i=$column-$width;$i<$column;++$i) $currencies[$i]=$currency;
                }
                $size += strlen($value)*$width;
                $row = array_pad($row,$column-$width,'');
                $row = array_pad($row,$column,$value);
            }
        }
        Problem::check(isset($sheets[$this->index]),'В ODS нет выбранного видимого листа.');
        $this->sheets = $sheets;
    }

    private static function repeat(?string $value): int
    {
        if ($value===null) return 1;
        Problem::check(preg_match('/^[1-9]\d{0,8}$/D',$value)===1,'Проверь число повторений в ODS.');
        return (int)$value;
    }

    private function cell(XMLReader $node): string
    {
        if ($node->getAttributeNs('formula',self::TABLE)!==null) $this->formulas = true;
        $type = $node->getAttributeNs('value-type',self::OFFICE);
        $value = match ($type) {
            'float','currency','percentage'=>$node->getAttributeNs('value',self::OFFICE),
            'date','time','boolean'=>$node->getAttributeNs($type.'-value',self::OFFICE),
            default=>$node->getAttributeNs('string-value',self::OFFICE),
        };
        if ($value===null) return self::text($node);
        // Keep the exact decimal even when Calc uses scientific notation for small amounts.
        if (in_array($type,['float','currency','percentage'],true)
            && preg_match('/^([+-]?)(\d{1,38})(?:\.(\d{1,38}))?[eE]([+-]?\d{1,2})$/D',$value,$m)) {
            $digits = $m[2].$m[3];
            $point = strlen($m[2])+(int)$m[4];
            $digits = rtrim($digits,'0');
            if ($digits==='') return '0';
            if ($point<=0) return $m[1].'0.'.str_repeat('0',-$point).$digits;
            if ($point>=strlen($digits)) return $m[1].str_pad($digits,$point,'0');
            return $m[1].substr($digits,0,$point).'.'.substr($digits,$point);
        }
        if ($type==='time' && preg_match('/^PT(?=\d)(?:(\d{1,2})H)?(?:(\d{1,2})M)?(?:(\d{1,2})(\.\d+)?S)?$/D',$value,$m)) {
            return sprintf('%02d:%02d:%02d',$m[1]??0,$m[2]??0,$m[3]??0).($m[4]??'');
        }
        return trim($value);
    }

    public function date(string $date, string $time): string
    {
        if ($time!=='') $date = preg_replace('/T00:00:00(?:\.0+)?$/D','',$date);
        $text = trim($date.' '.$time);
        // Calc may save a whole second as 12.00004 or 11.99996 after converting from Excel.
        if (!preg_match('/^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)\.(\d+)(Z|[+-]\d\d:\d\d)?$/D',$text,$m)) return $text;
        $wall = $m[1].' '.$m[2];
        $stamp = strtotime($wall.' UTC');
        if ($stamp===false || gmdate(Clock::FORMAT,$stamp)!==$wall) return $text;
        return gmdate(Clock::FORMAT,$stamp+(int)($m[3][0]>='5')).($m[4]??'');
    }

    private static function text(XMLReader $node): string
    {
        if ($node->isEmptyElement) return '';
        $depth = $node->depth;
        $text = '';
        $paragraph = false;
        while ($node->read() && $node->depth>$depth) {
            Problem::check($node->depth<64,'Слишком глубокая вложенность в ODS.');
            if ($node->depth===$depth+1) {
                $paragraph = $node->nodeType===XMLReader::ELEMENT && $node->namespaceURI===self::TEXT && $node->localName==='p';
                if ($paragraph && $text!=='') $text.="\n";
            } elseif ($paragraph) {
                if (in_array($node->nodeType,[XMLReader::TEXT,XMLReader::CDATA,XMLReader::SIGNIFICANT_WHITESPACE],true)) {
                    $text .= $node->value;
                } elseif ($node->nodeType===XMLReader::ELEMENT && $node->namespaceURI===self::TEXT) {
                    if ($node->localName==='s') {
                        $spaces = self::repeat($node->getAttributeNs('c',self::TEXT));
                        Problem::check($spaces<=131072,'Слишком много пробелов в ODS.');
                        $text .= str_repeat(' ',$spaces);
                    } elseif ($node->localName==='tab') $text.="\t";
                    elseif ($node->localName==='line-break') $text.="\n";
                }
            }
            Problem::check(strlen($text)<=131072,'Слишком длинная ячейка ODS.');
        }
        return trim($text);
    }
}
