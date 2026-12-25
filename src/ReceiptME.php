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

    public static function document(array $qr, array $response, bool $original=false): array
    {
        $q = $qr['query'];
        Problem::check(is_string($response['iic']??null) && strcasecmp(trim($response['iic']),$q['iic'])===0
            && (string)($response['issuerTaxNumber']??'')===$q['tin'],'Сервис вернул другой чек. Проверь QR-код.');
        $currency = strtoupper($response['currency']['code']??'') ?: 'EUR';
        $total = ReceiptAmounts::decimal($response['totalPriceToPay']??$response['totalPrice']??null);
        $payments = $items = $codes = [];
        foreach ($response['paymentMethod']??[] as $payment) {
            $method = strtoupper($payment['typeCode']??'');
            $payments[] = ['method'=>$method==='BANKNOTE' ? 'CASH' : $method,
                'amount'=>isset($payment['amount']) ? ReceiptAmounts::decimal($payment['amount']) : ''];
        }
        foreach ($response['items']??[] as $row) {
            $codes[] = [$row['code']??null,$row['itemCode']??null,$row['barcode']??null];
            $items[] = [
                'name'=>trim($row['name']??''),'unit'=>trim($row['unit']??$row['unitName']??''),
                'quantity'=>isset($row['quantity']) ? ReceiptAmounts::decimal($row['quantity']) : '',
                // priceAfterVat is the line total including any rebate. Do not apply it twice.
                'amount'=>ReceiptAmounts::decimal($row['priceAfterVat']??$row['price']??null),
            ];
        }
        if (!$original && $items) {
            // Validate the printed rows and reconcile tax before the row numbers change.
            ReceiptDocument::check(['zone'=>'UTC','items'=>$items]);
            if ($currency==='EUR' && $total!=='0') self::roundVat($response,$total,$items);
            $items = ReceiptDocument::consolidate($items,$codes);
        }
        return compact('currency','total','payments','items')+[
            'seller'=>trim($response['seller']['name']??''),'issuer'=>$qr['issuer'],'instant'=>$qr['instant'],
        ];
    }

    /** Some issuers round the net and VAT separately. Require both subtotals to explain the final cent. */
    private static function roundVat(array $response, string $total, array &$items): void
    {
        if (!isset($response['totalPriceWithoutVAT'],$response['totalVATAmount'])) return;
        $gross = '0';
        foreach ($items as $item) $gross = bcadd($gross,$item['amount'],18);
        if (bccomp(bcround($gross,2),$total,18)===0 || bccomp(ltrim(bcsub($gross,$total,18),'-'),'0.01',18)>=0) return;
        $net = $vat = '0';
        try {
            foreach (array_values($response['items']) as $i=>$row) {
                $base = ReceiptAmounts::decimal($row['priceBeforeVat']??null);
                $tax = ReceiptAmounts::decimal($row['vatAmount']??0);
                if (bccomp(bcadd($base,$tax,18),$items[$i]['amount'],18)!==0) return;
                $net = bcadd($net,$base,18);
                $vat = bcadd($vat,$tax,18);
            }
            $net = bcround($net,2);
            $vat = bcround($vat,2);
            if (bccomp($net,ReceiptAmounts::decimal($response['totalPriceWithoutVAT']),18)!==0
                || bccomp($vat,ReceiptAmounts::decimal($response['totalVATAmount']),18)!==0
                || bccomp(bcadd($net,$vat,2),$total,18)!==0) return;
            $cents = ReceiptAmounts::allocate(array_column($items,'amount'),$total,ReceiptAmounts::minor($total,2));
        } catch (Problem) {
            return; // Unverified tax details must not prevent manual review of the printed amounts.
        }
        foreach ($cents as $i=>$amount) $items[$i]['amount'] = ReceiptAmounts::decimal(bcdiv($amount,'100',2));
    }
}
