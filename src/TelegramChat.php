<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** A single Bot API sender. Website sessions never establish this scope. */
final readonly class TelegramChat
{
    public function __construct(private Connection $db, public int $bot, public int $chat) {}

    /** Only consume personal updates delivered by our own polling connection. */
    public static function incoming(int $bot, array $update): ?array
    {
        $callback = $update['callback_query']??null;
        $membership = $update['my_chat_member']??null;
        $message = $callback['message']??$membership??$update['message']??null;
        $sender = $callback['from']??$message['from']??null;
        $chat = $message['chat']['id']??null;
        if (($message['chat']['type']??null)!=='private' || !is_int($chat) || $chat<1 || ($sender['id']??null)!==$chat
            || ($sender['is_bot']??true) || isset($message['business_connection_id']) || isset($message['sender_chat'])) return null;
        if ($membership) {
            $member = $membership['new_chat_member']??[];
            if (($member['user']['id']??null)!==$bot) return null;
            return compact('chat')+['blocked'=>in_array($member['status']??'',['kicked','left'],true)];
        }
        $id = $message['message_id']??null;
        if (!is_int($id) || $id<=0) return null;
        if ($callback) {
            if (($message['from']['id']??$bot)!==$bot || !is_string($callback['id']??null)
                || !is_string($callback['data']??null) || strlen($callback['data'])>64) return null;
            return compact('chat','id')+['callback'=>$callback['id'],'data'=>$callback['data']];
        }
        $event = compact('chat','id')+['date'=>$message['date']??0,'firstName'=>$sender['first_name']??''];
        if (isset($message['forward_origin']) || isset($message['via_bot'])) return $event;
        if (isset($message['reply_to_message'])) {
            $reply = $message['reply_to_message'];
            $event['reply'] = ($reply['from']['id']??null)===$bot ? ($reply['message_id']??0) : 0;
        }
        if (is_string($message['text']??null)) $event['text'] = trim($message['text']);
        elseif (isset($message['voice']['file_id'])) $event['voice'] = $message['voice'];
        else {
            $photo = $message['photo']??[];
            $file = $photo ? end($photo) : ($message['document']??null);
            if (is_string($file['file_id']??null) && ($photo || in_array($file['mime_type']??'',
                ['image/jpeg','image/webp','image/png','application/pdf'],true))) {
                $event['pages'] = [array_intersect_key($file,['file_id'=>1,'file_size'=>1])];
                if (isset($message['media_group_id'])) $event['album'] = (string)$message['media_group_id'];
                if (ReceiptFormat::recognize($message['caption']??'')) $event['text'] = $message['caption'];
            }
        }
        return $event;
    }

    public function scope(): void
    {
        $this->db->fetchOne("SELECT set_config('drengi.bot',?,true),set_config('drengi.chat',?,true),
            set_config('drengi.session','',true)",[$this->bot,$this->chat]);
    }

    public function contact(array $event): void
    {
        if (isset($event['callback'])) return;
        $this->db->executeStatement('INSERT INTO telegram_contacts(bot_id,chat_id,last_message,blocked)
            VALUES (?,?,?,?) ON CONFLICT(bot_id,chat_id) DO UPDATE SET last_at=now(),blocked=excluded.blocked,
            last_message=coalesce(excluded.last_message,telegram_contacts.last_message)',
            [$this->bot,$this->chat,$event['id']??null,(int)($event['blocked']??false)]);
        if ($event['blocked']??false) $this->db->executeStatement('DELETE FROM telegram_dialogs');
    }

    public function actor(): ?array
    {
        return $this->db->fetchAssociative('SELECT * FROM telegram_actor') ?: null;
    }

    public function books(): array
    {
        return $this->db->fetchAllAssociativeIndexed('SELECT * FROM telegram_books ORDER BY favorite DESC,name,id');
    }

    public function lock(string $access, string $permission): void
    {
        Problem::check((bool)$this->db->fetchOne("SELECT 1 FROM telegram_access a JOIN telegram_links l USING(user_id)
            WHERE a.id=? AND a.permission=? AND a.book=current_setting('drengi.book') AND a.member=current_setting('drengi.member')
                AND NOT a.excluded FOR SHARE OF a,l",[$access,$permission]),'Доступ к бюджету изменился. Отправь /start.',403);
    }

    public function dialog(): array
    {
        $json = $this->db->fetchOne("SELECT state FROM telegram_dialogs WHERE updated>now()-interval '24 hours'");
        return $json ? json_decode($json,true,32,JSON_THROW_ON_ERROR) : [];
    }

    public function remember(array $state): void
    {
        $this->db->executeStatement('INSERT INTO telegram_dialogs(user_id,state) SELECT user_id,? FROM telegram_actor
            ON CONFLICT(user_id) DO UPDATE SET state=excluded.state,updated=now()',[json_encode($state,JSON_THROW_ON_ERROR)]);
    }

    public function receipt(int $id): ?array
    {
        return $this->db->fetchAssociative('SELECT access_id,op,version FROM telegram_receipts WHERE message_id=?',[$id]) ?: null;
    }

    /** Buffer only file references. Telegram can deliver one album in several getUpdates calls. */
    public function album(array $event, ?string $access, ?string $permission): void
    {
        $album = $event['album'];
        $old = $this->db->fetchOne('SELECT event FROM telegram_albums WHERE chat_id=? AND album=?',[$this->chat,$album]);
        if ($old) {
            $first = json_decode($old,true,16,JSON_THROW_ON_ERROR);
            if (isset($event['reply']) && ($first['reply']??null)!==$event['reply']) $first['invalid'] = true;
            if (count($first['pages'])<20) $first['pages'][] = $event['pages'][0];
            else $first['invalid'] = true;
            $event = $first;
        } else {
            Problem::check($access && $permission,'Выбери бюджет и отправь альбом ещё раз.');
            $event += compact('access','permission');
        }
        $this->db->executeStatement('INSERT INTO telegram_albums(bot_id,chat_id,album,access_id,event)
            VALUES(?,?,?,?,?) ON CONFLICT(bot_id,chat_id,album) DO UPDATE SET event=excluded.event,updated=clock_timestamp()',
            [$this->bot,$this->chat,$album,$event['access'],json_encode($event,JSON_THROW_ON_ERROR)]);
    }

    public function posted(int $message, string $access, array $result): void
    {
        $count = $this->db->executeStatement('INSERT INTO telegram_receipts(user_id,message_id,access_id,op,version)
            SELECT user_id,?,?,?,? FROM telegram_actor ON CONFLICT(user_id,message_id) DO UPDATE SET version=excluded.version
            WHERE telegram_receipts.op=excluded.op AND telegram_receipts.access_id=excluded.access_id',
            [$message,$access,$result['op'],$result['version']]);
        Problem::check($count===1,'Не удалось связать сообщение с операцией.',409);
    }

    public function setMain(?string $id): void
    {
        $this->db->executeStatement('UPDATE telegram_links SET main=?',[$id]);
    }

    public function exclude(string $id, bool $excluded): void
    {
        $this->db->executeStatement('UPDATE telegram_access SET excluded=? WHERE id=?',[(int)$excluded,$id]);
        if ($excluded) $this->db->executeStatement('UPDATE telegram_links SET main=NULL WHERE main=?',[$id]);
    }

    public function defaults(string $id, array $values): void
    {
        $this->db->executeStatement('UPDATE telegram_access SET default_account=?,default_asset=?,recent_asset=NULL WHERE id=?',
            [$values['account'],$values['asset'],$id]);
    }

    public function recent(string $id, string $asset): void
    {
        $this->db->executeStatement('UPDATE telegram_access SET recent_asset=?,recent_at=now() WHERE id=?',[$asset,$id]);
    }
}
