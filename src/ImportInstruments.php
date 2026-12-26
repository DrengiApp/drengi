<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Resolve a whole file against one catalog, including historical codes such as TON. */
final class ImportInstruments
{
    private array $codes=[];

    public function __construct(Connection $db)
    {
        foreach ($db->iterateAssociative("SELECT id,code,legacy,kind IN ('native','token') AS crypto FROM instruments") as $i) {
            foreach (array_unique([$i['code'],$i['legacy']]) as $code) {
                if ($code!==null) $this->codes[$code][(int)$i['crypto']][]=$i['id'];
            }
        }
    }

    public function resolve(array $asset): array
    {
        Problem::check(is_string($asset['code']??null) && (!array_key_exists('crypto',$asset) || is_bool($asset['crypto'])),
            'Проверь код и тип валюты.');
        $types=$this->codes[strtoupper($asset['code'])]??[];
        // Tables and older backups may have no type. Never guess between a fiat and a token.
        $typed=isset($asset['crypto']);
        $asset['crypto']??=isset($types[1]) && !isset($types[0]);
        $ids=$types[(int)$asset['crypto']]??[];
        $asset['instrument']=count($ids)===1 && ($typed || count($types)===1) ? $ids[0] : null;
        return $asset;
    }
}
