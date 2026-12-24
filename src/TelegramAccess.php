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
            SELECT o.version,o.chat_name AS username,l.user_id IS NOT NULL AS linked,a.permission IS NOT NULL AS enabled,a.zone
            FROM login_options o LEFT JOIN telegram_links l ON l.bot_id=o.bot_id
            LEFT JOIN telegram_access a ON a.user_id=l.user_id
                AND a.book=current_setting('drengi.book') AND a.member=current_setting('drengi.member')
            WHERE o.chat_name IS NOT NULL
            SQL);
        if (!$save) return $current ?: null;
        Problem::check(isset($p['identity']) && is_bool($p['enabled']??null));
        Problem::check($current && $current['linked'] && ($p['version']??null)===$current['version'],
            'Настройки Telegram изменились. Открой предпочтения заново.',409);
        $enable = $p['enabled'];
        if ($current['enabled']===$enable) return $current;
        if ($enable) {
            $accounts->requireRecent($p,allowPassword:true);
            $zone = $viewer['timezone'];
            if (!$zone || $zone==='device') $zone = $p['zone']??'UTC';
            Clock::zone($zone);
            $current['zone'] = $zone;
            $changed = $this->db->executeStatement(<<<'SQL'
                INSERT INTO telegram_access(user_id,book,member,zone)
                    SELECT l.user_id,current_setting('drengi.book'),current_setting('drengi.member'),?
                    FROM telegram_links l JOIN login_options o USING(bot_id)
                    WHERE l.user_id=? AND o.version=? AND o.chat_name IS NOT NULL
                ON CONFLICT(book,member) DO UPDATE SET permission=gen_random_uuid(),zone=excluded.zone
                SQL,[$zone,$p['identity'],$current['version']]);
        } else {
            $changed = $this->db->executeStatement("UPDATE telegram_access SET permission=NULL
                WHERE user_id=? AND book=current_setting('drengi.book') AND member=current_setting('drengi.member')",
                [$p['identity']]);
        }
        Problem::check($changed===1,'Не удалось изменить доступ. Проверь привязку Telegram.',409);
        $current['enabled'] = $enable;
        return $current;
    }
}
