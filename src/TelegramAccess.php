<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class TelegramAccess
{
    public function __construct(private Connection $db) {}

    /** Only the browser session can grant access. The ordinary preferences API cannot write it. */
    public function settings(Accounts $accounts, array $viewer, array $p, bool $save): ?array
    {
        $current = $this->db->fetchAssociative(<<<'SQL'
            SELECT o.version,o.chat_name AS username,l.user_id IS NOT NULL AS linked,a.permission IS NOT NULL AS enabled,a.zone,
                concat_ws('/',o.version,l.linked_at,a.enabled_at,a.permission) AS revision,
                CASE WHEN t.blocked THEN 'blocked' WHEN t.last_message IS NOT NULL THEN 'started' END AS contact,
                c.provider,c.base,c.telegram AS available,coalesce(a.permission IS NOT NULL AND a.ai_version=c.provider,false) AS ai
            FROM login_options o LEFT JOIN telegram_links l ON l.bot_id=o.bot_id
            LEFT JOIN telegram_contacts t ON t.bot_id=l.bot_id AND t.chat_id=l.chat_id
            LEFT JOIN telegram_access a ON a.user_id=l.user_id
                AND a.book=current_setting('drengi.book') AND a.member=current_setting('drengi.member')
            LEFT JOIN effective_ai c ON c.telegram OR a.ai_version=c.provider
            WHERE o.chat_name IS NOT NULL
            SQL);
        if ($current) {
            $botVersion = $current['version'];
            $current['version'] = hash('sha256',$current['revision']);
            unset($current['revision']);
        }
        if (!$save) return $current ?: null;
        Problem::check(isset($p['identity']) && is_bool($p['enabled']??null));
        Problem::check($current && $current['linked'] && ($p['version']??null)===$current['version'],
            'Настройки Telegram изменились. Открой предпочтения заново.',409);
        $enable = $p['enabled'];
        $provider = $enable ? ($p['provider']??null) : null;
        Problem::check($provider===null || ($current['available'] && $provider===$current['provider']),
            'Подключение нейросети изменилось. Открой предпочтения заново.',409);
        if ($current['enabled']===$enable && $current['ai']===($provider!==null)) return $current;
        if ($enable) {
            if (!$current['enabled'] || $provider!==null) $accounts->requireRecent($p,allowPassword:true);
            $zone = $viewer['timezone']??$viewer['default_timezone'];
            if (!$zone || $zone==='device') $zone = $p['zone']??'UTC';
            Clock::zone($zone);
            $changed = $this->db->executeStatement(<<<'SQL'
                INSERT INTO telegram_access(user_id,book,member,zone,ai_version)
                    SELECT l.user_id,current_setting('drengi.book'),current_setting('drengi.member'),?,?
                    FROM telegram_links l JOIN login_options o USING(bot_id)
                    WHERE l.user_id=? AND o.version=? AND o.chat_name IS NOT NULL
                ON CONFLICT(book,member) DO UPDATE SET permission=gen_random_uuid(),zone=excluded.zone,
                    ai_version=excluded.ai_version,enabled_at=now()
                SQL,[$zone,$provider,$p['identity'],$botVersion]);
        } else {
            $changed = $this->db->executeStatement("UPDATE telegram_access SET permission=NULL,ai_version=NULL
                WHERE user_id=? AND book=current_setting('drengi.book') AND member=current_setting('drengi.member')",
                [$p['identity']]);
        }
        Problem::check($changed===1,'Не удалось изменить доступ. Проверь привязку Telegram.',409);
        return $this->settings($accounts,$viewer,[],false);
    }
}
