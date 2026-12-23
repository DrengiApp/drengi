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
        $columns = array_keys($rows->current());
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
                'Валюта','Год','Месяц'=>13,
                default=>max(20,mb_strlen($title)+5),
            };
            // XLSX uses character widths, ODS uses points.
            $writer->getOptions()->setColumnWidth($xlsx ? $width : $width*6,$i+1);
        }
        $writer->openToStream($file);
        try {
            $sheet = $writer->getCurrentSheet()->setName($name);
            if ($xlsx) $sheet->setSheetView(new XLSX\Entity\SheetView(freezeRow:2));
            $header = new Style(fontBold:true,fontColor:'FFFFFF',backgroundColor:'185A50');
            $writer->addRow(Row::fromValuesWithStyle($columns,$header,height:24,detectFormulas:false));
            $date = new Style(format:'dd.mm.yyyy hh:mm:ss');
            $wrap = new Style(shouldWrapText:true);
            $money = [];
            foreach ($rows as $row) {
                $cells = [];
                foreach ($row as $v) {
                    $style = null;
                    if ($v instanceof Number) {
                        $scale = $v->scale;
                        $text = (string)$v;
                        // Keep amounts beyond spreadsheet precision as exact text, never rounded floats.
                        $digits = trim(str_replace('.','',$text),'-0');
                        if (strlen($digits)>15 || sprintf('%.'.$scale.'F',(float)$text)!==$text) {
                            $v = $text;
                        } else {
                            $style = $money[$scale] ??= new Style(format:'#,##0'.($scale ? '.'.str_repeat('0',$scale) : ''));
                            $v = (float)$text;
                        }
                    } elseif ($v instanceof DateTimeImmutable) $style = $date;
                    elseif (is_string($v)) {
                        Problem::check(mb_strlen($v)<=32767,'В ячейке больше 32 767 знаков. Выбери CSV или другой вид таблицы.');
                        $style = $wrap;
                    }
                    $cells[] = Cell::fromValue($v,$style,detectFormulas:false);
                }
                $writer->addRow(new Row($cells));
            }
            $sheet->setAutoFilter(new AutoFilter(0,1,count($columns)-1,$sheet->getWrittenRowCount()));
        } finally {
            $writer->close();
        }
    }
}
