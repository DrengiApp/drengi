<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class InstallationRights
{
    public const DENIED = 'Создание бюджетов недоступно. Обратись к владельцу установки.';

    public function __construct(private Connection $db) {}

    // Serialize the effective check with changes to the single policy row. Readers can run together.
    public static function lock(Connection $db): void
    {
        $db->executeStatement('LOCK TABLE installation_rights IN SHARE MODE');
    }

    public static function canCreateBook(Connection $db): bool
    {
        return (bool)$db->fetchOne('SELECT "canCreateBook" FROM my_rights');
    }

    public static function requireCreation(Connection $db): void
    {
        self::lock($db);
        Problem::check(self::canCreateBook($db),self::DENIED,403);
    }

    public function manage(array $p, bool $save): array
    {
        $users = $this->db->fetchAllAssociative('SELECT id,login,telegram_profile FROM app_users
            WHERE NOT service AND (login IS NOT NULL OR telegram_sub IS NOT NULL OR passkey_handle IS NOT NULL) AND id<>?
            ORDER BY lower(login),login,id',[$p['identity']]);
        foreach ($users as &$user) {
            if ($user['telegram_profile']) $user['telegramProfile'] = json_decode($user['telegram_profile'],true);
            unset($user['telegram_profile']);
        }
        unset($user);
        if ($save) {
            $ids = array_fill_keys(array_column($users,'id'),true);
            $create = self::rule($p['createBooks']??null,$ids);
            $invite = self::rule($p['inviteUsers']??null,$ids);
            $version = $p['version']??null;
            Problem::check(is_string($version),'Обнови настройки прав.',409);
            $updated = $this->db->executeStatement('UPDATE installation_rights SET
                create_mode=?,creators=?::uuid[],invite_mode=?,inviters=?::uuid[],version=gen_random_uuid()
                WHERE version::text=?',[...$create,...$invite,$version]);
            Problem::check($updated===1,'Права уже изменились. Открой настройки заново.',409);
        }
        $row = $this->db->fetchAssociative('SELECT version,create_mode,invite_mode,
            array_to_json(creators) AS creators,array_to_json(inviters) AS inviters FROM installation_rights');
        Problem::check((bool)$row,'Подтверди доступ к управлению установкой.',403);
        return ['version'=>$row['version'],'users'=>$users,
            'createBooks'=>['mode'=>$row['create_mode'],'exceptions'=>json_decode($row['creators'])],
            'inviteUsers'=>['mode'=>$row['invite_mode'],'exceptions'=>json_decode($row['inviters'])]];
    }

    private static function rule(mixed $rule, array $users): array
    {
        $mode = $rule['mode']??null;
        $list = $rule['exceptions']??null;
        Problem::check(in_array($mode,['owner','selected','all'],true) && is_array($list) && array_is_list($list)
            && ($mode!=='owner' || !$list),'Проверь режим и исключения.');
        foreach ($list as $id) {
            Problem::check(is_string($id) && isset($users[$id]),'Выбери личный аккаунт из списка.');
            unset($users[$id]);
        }
        // All elements have been matched against UUIDs read from the database.
        return [$mode,'{'.implode(',',$list).'}'];
    }
}
