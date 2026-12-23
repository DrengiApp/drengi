<?php
declare(strict_types=1);

namespace Drengi;

use BcMath\Number;
use DateTimeImmutable;
use OpenSpout\Common\Entity\{Cell, Row};
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\{AutoFilter, ODS, XLSX};
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One flat table. Only server-calculated amounts and dates become typed cells. */
final class TableFile
{
    private const TYPES = [
        'csv'=>'text/csv; charset=UTF-8',
        'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ods'=>'application/vnd.oasis.opendocument.spreadsheet',
    ];

    public static function download(string $format, string $name, string $sheet, \Generator $rows): StreamedResponse
    {
        Problem::check(isset(self::TYPES[$format]),'Выбери CSV, XLSX или ODS.');
        Problem::check($rows->valid(),'По выбранным условиям нет данных для экспорта.');
        // PHP turns a year used as a column name into an integer key.
        $columns = array_map('strval',array_keys($rows->current()));
        // Finish the file inside the read transaction. Never send a partial download on a query error.
        $file = tmpfile();
        Problem::check((bool)$file,'Не удалось создать файл.',500);
        if ($format==='csv') {
            fwrite($file,"\xEF\xBB\xBF");
            self::csv($file,$columns);
            foreach ($rows as $row) self::csv($file,$row);
        } else {
            self::spreadsheet($file,$format,$sheet,$columns,$rows);
        }
        $size = ftell($file);
        Problem::check($size && rewind($file),'Не удалось сохранить таблицу.',500);
        return new StreamedResponse(static function () use ($file) {
            fpassthru($file);
            fclose($file);
        },200,['Content-Type'=>self::TYPES[$format],'Content-Length'=>(string)$size,
            'Content-Disposition'=>'attachment; filename="'.$name.'.'.$format.'"','Cache-Control'=>'private, no-store']);
    }

    private static function csv($file,array $row): void
    {
        $values = [];
        foreach ($row as $v) {
            if ($v instanceof Number) $v = str_replace('.',',',(string)$v);
            elseif ($v instanceof DateTimeImmutable) $v = $v->format(Clock::FORMAT);
            elseif (is_string($v) && preg_match('/^[\s\p{Z}\p{Cf}]*[=+@\-\t\r\n＝＋－＠]/u',$v)) $v = "'".$v;
            $values[] = $v;
        }
        Problem::check(fputcsv($file,$values,';','"','',"\r\n")!==false,'Не удалось сохранить CSV.',500);
    }

    private static function spreadsheet($file,string $format,string $name,array $columns,\Generator $rows): void
    {
        $xlsx = $format==='xlsx';
        $writer = $xlsx ? new XLSX\Writer(new XLSX\Options(properties:new XLSX\Properties(creator:'Drengi'))) : new ODS\Writer();
        if (!$xlsx) $writer->setCreator('Drengi');
        foreach ($columns as $i=>$title) {
            $width = match ($title) {
                'Комментарий'=>44, 'Статья','Счёт','Движение','Встречный счёт','Теги'=>32,
                'Дата и время','Момент UTC','Часовой пояс','Пересчёт'=>25,
                'Валюта','Год','Месяц','Уровень'=>13,'Без курса'=>32,
                default=>max(20,mb_strlen($title)+5),
            };
            // XLSX uses character widths, ODS uses points.
            $writer->getOptions()->setColumnWidth($xlsx ? $width : $width*6,$i+1);
        }
        $writer->openToStream($file);
        try {
            $sheet = $writer->getCurrentSheet()->setName($name);
            $tree = in_array('Уровень',$columns,true);
            if ($xlsx) {
                $sheet->setSheetView(new XLSX\Entity\SheetView(freezeRow:2,freezeColumn:$tree?'B':'A'));
                if ($tree) $sheet->setSummaryRowsBelowDetail(false);
            }
            $header = new Style(fontBold:true,fontColor:'FFFFFF',backgroundColor:'185A50');
            $writer->addRow(Row::fromValuesWithStyle($columns,$header,height:24,detectFormulas:false));
            $date = new Style(format:'dd.mm.yyyy hh:mm:ss');
            $wrap = new Style(shouldWrapText:true);
            $subtotal = new Style(fontBold:true,fontColor:'16473F',backgroundColor:'E1F3EF',shouldWrapText:true);
            $money = [];
            foreach ($rows as $row) {
                $cells = [];
                $bold = in_array($row['Вид строки']??'',['Итог','Группа'],true);
                foreach ($row as $v) {
                    $style = $bold ? $subtotal : null;
                    if ($v instanceof Number) {
                        $scale = $v->scale;
                        $text = (string)$v;
                        // Keep amounts beyond spreadsheet precision as exact text, never rounded floats.
                        $digits = trim(str_replace('.','',$text),'-0');
                        if (strlen($digits)>15 || sprintf('%.'.$scale.'F',(float)$text)!==$text) {
                            $v = $text;
                        } else {
                            $style = $money[(int)$bold][$scale] ??= ($style??new Style())->withFormat(
                                '#,##0'.($scale ? '.'.str_repeat('0',$scale) : ''));
                            $v = (float)$text;
                        }
                    } elseif ($v instanceof DateTimeImmutable) $style = $date;
                    elseif (is_string($v)) {
                        Problem::check(mb_strlen($v)<=32767,'В ячейке больше 32 767 знаков. Выбери CSV или другой вид таблицы.');
                        $style ??= $wrap;
                    }
                    $cells[] = Cell::fromValue($v,$style,detectFormulas:false);
                }
                // XLSX supports seven outline levels. The depth column keeps the full hierarchy.
                $writer->addRow(new Row($cells,outlineLevel:min(7,$row['Уровень']??0)));
            }
            $sheet->setAutoFilter(new AutoFilter(0,1,count($columns)-1,$sheet->getWrittenRowCount()));
        } finally {
            $writer->close();
        }
    }
}
