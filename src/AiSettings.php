<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class AiSettings
{
    private const CHANGED = 'Настройки нейросети изменились. Открой их заново.';
    private SecretBox $box;

    public function __construct(private Connection $db, #[\SensitiveParameter] string $key)
    {
        $this->box = new SecretBox($key);
    }

    /** Installation owners and book admins can replace a key, never retrieve it. */
    public function manage(bool $installation, bool $save, #[\SensitiveParameter] array $p=[]): array
    {
        $book = $installation ? null : $this->db->fetchOne("SELECT current_setting('drengi.book')");
        $row = $this->db->fetchAssociative('SELECT * FROM ai_connections WHERE book IS NOT DISTINCT FROM ?::text',[$book]);
        if ($save) {
            $version = $row['version']??null;
            Problem::check(array_key_exists('version',$p) && $p['version']===$version,self::CHANGED,409);
            $own = $p['own']??null;
            Problem::check(is_bool($own));
            if (!$own && $installation) {
                $changed = $this->db->executeStatement('DELETE FROM ai_connections WHERE book IS NULL AND version=?',[$version]);
            } else {
                Problem::check(is_bool($p['telegram']??null) && is_bool($p['receipts']??null)
                    && is_bool($p['receiptItems']??false));
                $base = $model = $voice = $box = null;
                if ($own) {
                    $base = AiClient::base($p['base']??null);
                    $model = $p['model']??null;
                    $voice = $p['voice']??null;
                    foreach ([$model,$voice] as $name) {
                        Problem::check(is_string($name) && preg_match('~^[a-zA-Z0-9._:/-]{1,128}$~D',$name)===1,
                            'Проверь названия обеих моделей.');
                    }
                    $token = $p['token']??'';
                    if ($token==='' && isset($row['box'])) {
                        Problem::check($row['base']===$base,'Для другого адреса введи новый ключ API.');
                        $box = $row['box'];
                    } else {
                        Problem::check(is_string($token) && preg_match('/^[!-~]{1,1024}$/D',$token)===1,'Введи ключ API без пробелов.');
                        $box = $this->box->seal(compact('book','base','token'));
                    }
                }
                $values = [$base,$model,$voice,$box,(int)$p['telegram'],(int)$p['receipts'],(int)($p['receiptItems']??false)];
                $changed = $version===null ?
                    $this->db->executeStatement('INSERT INTO ai_connections(base,model,voice,box,telegram,receipts,receipt_items,book)
                        VALUES (?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',[...$values,$book]) :
                    $this->db->executeStatement('UPDATE ai_connections SET base=?,model=?,voice=?,box=?,telegram=?,receipts=?,receipt_items=?,
                        version=gen_random_uuid(),provider=CASE WHEN base IS DISTINCT FROM ?::text THEN gen_random_uuid() ELSE provider END
                        WHERE book IS NOT DISTINCT FROM ?::text AND version=?',
                        [...$values,$base,$book,$version]);
            }
            Problem::check($changed===1,self::CHANGED,409);
            return $this->manage($installation,false);
        }
        return ['version'=>$row['version']??null,'own'=>isset($row['box']),
            'telegram'=>$row['telegram']??!$installation,'receipts'=>$row['receipts']??!$installation,
            'receiptItems'=>$row['receipt_items']??!$installation,
            'shared'=>$installation ? null : ($this->db->fetchAssociative('SELECT * FROM shared_ai') ?: null)]
            +array_intersect_key(array_filter($row ?: [],is_string(...)),AiClient::DEFAULTS)+AiClient::DEFAULTS;
    }

    public function telegram(?\Closure $send=null): ?array
    {
        $row = $this->db->fetchAssociative("SELECT *,current_setting('drengi.book') AS book FROM telegram_ai");
        if (!$row) return null;
        return [$this->client($row,$send),$row['version']];
    }

    public function receipt(string $lease, ?\Closure $send=null): ?array
    {
        $this->db->fetchOne("SELECT set_config('drengi.receipt_lease',?,true)",[$lease]);
        $row = $this->db->fetchAssociative("SELECT *,current_setting('drengi.book') AS book FROM receipt_ai");
        if (!$row) return null;
        return ['client'=>$this->client($row,$send),'version'=>$row['version'],
            'images'=>$row['receipts'],'details'=>$row['receiptItems']];
    }

    private function client(array $row, ?\Closure $send): AiClient
    {
        $secret = $this->box->read($row['box']);
        Problem::check($secret['base']===$row['base'] && $secret['book']===($row['shared'] ? null : $row['book']),
            'Проверь настройки подключения нейросети.',503);
        $config = array_intersect_key($row,AiClient::DEFAULTS)+['token'=>$secret['token']];
        return $send ? new AiClient($config,$send) : new AiClient($config);
    }
}
