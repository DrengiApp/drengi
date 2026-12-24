<?php
declare(strict_types=1);

namespace Drengi;

/** Montenegro. Only the three verified form fields ever leave the application. */
final class ReceiptME extends ReceiptFormat
{
    public static function read(string $text): ?array
    {
        if (strlen($text)>4096 || !preg_match('~^https://mapr\.tax\.gov\.me(?::443)?/ic/?\#/verify/?\?([^#\s]+)$~iD',trim($text),$m)) {
            return null;
        }
        $fields = [];
        foreach (explode('&',str_replace('&amp;','&',$m[1])) as $pair) {
            [$key,$value] = array_pad(explode('=',$pair,2),2,'');
            if (!in_array($key,['tin','iic','crtd','prc'],true)) continue;
            if (isset($fields[$key])) return null;
            // A literal + is part of the UTC offset, not a space.
            $fields[$key] = rawurldecode($value);
        }
        $tin = $fields['tin']??'';
        $iic = $fields['iic']??'';
        // Some readers re-encode the plus sign before the UTC offset as %20.
        $dateTimeCreated = preg_replace('/ (?=\d\d:?\d\d$)/D','+',$fields['crtd']??'');
        if (!preg_match('/^\d{8,13}$/D',$tin) || !preg_match('/^[a-f0-9]{32}$/iD',$iic)
            || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):?[0-5]\d)$/D',$dateTimeCreated)) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($dateTimeCreated);
        } catch (\DateMalformedStringException) {
            return null;
        }
        if ($date::getLastErrors() || $date->format('Y')<'1900' || $date->format('Y')>'2100') return null;
        $total = $fields['prc']??'';
        return [
            'fiscal'=>'ME:'.$tin.':'.strtoupper($iic),'issuer'=>'ME:'.$tin,
            'instant'=>$date->format('c'),'currency'=>'EUR',
            'total'=>preg_match('/^\d{1,16}(?:[.,]\d{1,2})?$/D',$total) ? ReceiptAmounts::decimal($total) : '',
            'query'=>compact('tin','iic','dateTimeCreated'),
        ];
    }

    public static function fetch(array $qr): array
    {
        $curl = curl_init('https://mapr.tax.gov.me/ic/api/verifyInvoice');
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_POSTFIELDS=>http_build_query($qr['query']),CURLOPT_HTTPHEADER=>['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_MAXFILESIZE=>2*1024*1024]);
        $body = curl_exec($curl);
        $data = is_string($body) ? json_decode($body,true,32,JSON_BIGINT_AS_STRING) : null;
        Problem::check(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200 && is_array($data),
            'Сервис проверки чеков недоступен. Повтори попытку позже или заполни чек вручную.',502);
        return $data;
    }

    public static function document(array $qr, array $response): array
    {
        $q = $qr['query'];
        Problem::check(is_string($response['iic']??null) && strcasecmp(trim($response['iic']),$q['iic'])===0
            && (string)($response['issuerTaxNumber']??'')===$q['tin'],'Сервис вернул другой чек. Проверь QR-код.');
        $currency = strtoupper($response['currency']['code']??'') ?: 'EUR';
        $total = ReceiptAmounts::decimal($response['totalPriceToPay']??$response['totalPrice']??null);
        $payments = $items = [];
        foreach ($response['paymentMethod']??[] as $payment) {
            $method = strtoupper($payment['typeCode']??'');
            $payments[] = ['method'=>$method==='BANKNOTE' ? 'CASH' : $method,
                'amount'=>isset($payment['amount']) ? ReceiptAmounts::decimal($payment['amount']) : ''];
        }
        foreach ($response['items']??[] as $row) {
            $items[] = [
                'name'=>trim($row['name']??''),'unit'=>trim($row['unit']??''),
                'quantity'=>isset($row['quantity']) ? ReceiptAmounts::decimal($row['quantity']) : '',
                // priceAfterVat is the line total including any rebate. Do not apply it twice.
                'amount'=>ReceiptAmounts::decimal($row['priceAfterVat']??$row['price']??null),
            ];
        }
        return compact('currency','total','payments','items')+[
            'seller'=>trim($response['seller']['name']??''),'issuer'=>$qr['issuer'],'instant'=>$qr['instant'],
        ];
    }
}
