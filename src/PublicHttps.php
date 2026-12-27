<?php
declare(strict_types=1);

namespace Drengi;

final class PublicHttps
{
    /** Pin all checked DNS answers for this one HTTPS request. Callers disable proxies and redirects. */
    public static function resolve(string $url,string $unavailable): array
    {
        $host=parse_url($url,PHP_URL_HOST);
        $port=parse_url($url,PHP_URL_PORT)??443;
        $addresses=[];
        foreach (@dns_get_record($host.'.',DNS_A|DNS_AAAA) ?: [] as $row) {
            $ip=$row['ip']??$row['ipv6']??null;
            if (!$ip) continue;
            Problem::check((bool)filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)
                && (!isset($row['ipv6']) || preg_match('/^[23][a-f0-9]{3}:/i',$ip) && !str_starts_with($ip,'2002:')),
                'Адрес сервиса должен быть публичным.');
            $addresses[]=isset($row['ipv6'])?"[$ip]":$ip;
        }
        Problem::check((bool)$addresses,$unavailable,502);
        return [$host.':'.$port.':'.implode(',',$addresses)];
    }
}
