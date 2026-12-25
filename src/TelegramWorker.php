<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class TelegramWorker
{
    public function __construct(private Connection $db, private TelegramSettings $settings, private AiSettings $ai,
        private ?\Closure $http=null, private ?\Closure $provider=null) {}

    public function run(): int
    {
        WorkerStop::listen();
        if (!$this->db->fetchOne("SELECT pg_try_advisory_lock(hashtext('drengi.telegram'),1)")) {
            error_log('Telegram: уже запущен другой получатель.');
            return 1;
        }
        $backoff = 2;
        while (!WorkerStop::requested()) {
            try {
                if (!$this->poll() && !WorkerStop::requested()) sleep(5);
                $backoff = 2;
            } catch (Problem $e) {
                if (WorkerStop::requested()) break;
                $code = $e->getCode();
                $delay = max($backoff,$e->fields['retry']??0,match ($code) {401,404,409=>60,default=>0});
                error_log("Telegram: $code. ".$e->getMessage()." Повтор через $delay с.");
                sleep($delay);
                $backoff = min(60,2*$backoff);
            } catch (\Throwable $e) {
                // A broken database session loses the receiver lock. Restart with the committed offset.
                error_log('Telegram: '.$e::class.' in '.basename($e->getFile()).':'.$e->getLine());
                return 1;
            }
        }
        return 0;
    }

    private function current(int $bot, string $version): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM telegram_bot WHERE bot_id=? AND version=?',[$bot,$version]);
    }

    private function offset(): int
    {
        // After a week of inactivity the next Telegram update ID can be random. Updates live for at most a day.
        return (int)$this->db->fetchOne("SELECT next_update FROM telegram_offsets WHERE updated>now()-interval '24 hours'");
    }

    public function poll(): bool
    {
        $receiver = $this->settings->receiver($this->http);
        if (!$receiver) return false;
        [$bot,$version,$api] = $receiver;
        $this->db->fetchOne("SELECT set_config('drengi.bot',?,false)",[$bot]);
        $this->deliver($bot,$version,$api);
        if (WorkerStop::requested() || !$this->current($bot,$version)) return true;
        $album = $this->db->fetchOne("SELECT event FROM telegram_albums
            WHERE updated<=clock_timestamp()-interval '3 seconds' ORDER BY updated LIMIT 1");
        $updates = $album ? [null] : $api->call('getUpdates',[
            'timeout'=>$this->db->fetchOne('SELECT 1 FROM telegram_albums') ? 3 : 20,
            'limit'=>10,'offset'=>$this->offset(),'allowed_updates'=>['message','callback_query','my_chat_member']]);
        Problem::check(is_array($updates) && array_is_list($updates),'Некорректный ответ Telegram.',502);
        foreach ($updates as $update) {
            if (WorkerStop::requested()) break;
            $id = $update['update_id']??null;
            Problem::check($album || (is_int($id) && $id>=0),'Telegram не вернул номер обновления.',502);
            $event = $album ? ['collected'=>true]+json_decode($album,true,16,JSON_THROW_ON_ERROR) : TelegramChat::incoming($bot,$update);
            $process = function (?array $inference=null) use ($id,$event,$bot,$version) {
                return $this->db->transactional(function () use ($id,$event,$bot,$version,$inference) {
                    if (!$this->current($bot,$version)) return false;
                    if ($id!==null && $id<$this->offset()) return true;
                    if ($event) {
                        $chat = new TelegramChat($this->db,$bot,$event['chat']);
                        $chat->scope();
                        if (!$inference && $id!==null) $chat->contact($event);
                        $dialog = new TelegramDialog($this->db,$chat,$this->ai,$event,$this->provider);
                        $out = $dialog->respond($inference);
                        if ($out instanceof \Closure) return $out;
                        if ($out) {
                            $this->db->executeStatement('INSERT INTO telegram_outbox(bot_id,chat_id,user_id,stamp,items)
                                SELECT ?,?,user_id,?,? FROM telegram_actor',
                                [$bot,$chat->chat,self::stamp($dialog->books),json_encode($out,JSON_THROW_ON_ERROR)]);
                        }
                    }
                    if ($id===null) {
                        $this->db->executeStatement('DELETE FROM telegram_albums WHERE chat_id=? AND album=?',
                            [$event['chat'],$event['album']]);
                        return true;
                    }
                    $this->db->executeStatement('INSERT INTO telegram_offsets(bot_id,next_update,updated) VALUES (?,?,now())
                        ON CONFLICT(bot_id) DO UPDATE SET next_update=excluded.next_update,updated=now()',[$bot,$id+1]);
                    return true;
                });
            };
            $result = $process();
            while ($result instanceof \Closure) $result = $process($result($api->voice(...),$api->attachment(...)));
            if (!$result) break;
            $this->deliver($bot,$version,$api);
        }
        return true;
    }

    // Bind queued content to the grants used to render it, including menus listing other budgets.
    private static function stamp(array $books): string
    {
        $permissions = [];
        foreach ($books as $id=>$book) $permissions[$id] = [$book['permission'],$book['excluded']];
        ksort($permissions);
        return hash('sha256',serialize($permissions));
    }

    /** At most one update awaits delivery. A restart can retry a UI call, never the corresponding ledger write. */
    private function deliver(int $bot, string $version, TelegramApi $api): void
    {
        while (!WorkerStop::requested() && ($row = $this->db->fetchAssociative("SELECT *,created<now()-interval '24 hours' AS expired FROM telegram_outbox"))) {
            $chat = new TelegramChat($this->db,$bot,$row['chat_id']);
            if (!$this->current($bot,$version)) return;
            $authorized = $this->db->transactional(function () use ($chat,$row) {
                $chat->scope();
                if ($row['expired'] || ($chat->actor()['user_id']??null)!==$row['user_id'] || self::stamp($chat->books())!==$row['stamp']) {
                    $this->db->executeStatement('DELETE FROM telegram_outbox');
                    return false;
                }
                return true;
            });
            if (!$authorized) return;
            $items = json_decode($row['items'],true,32,JSON_THROW_ON_ERROR);
            $item = array_shift($items);
            $method = $item['method'];
            $fields = $item['fields'];
            $old = $fields['message_id']??null;
            if ($method!=='answerCallbackQuery') $fields['chat_id'] = $chat->chat;
            if (isset($fields['text']) && $method!=='answerCallbackQuery') $fields['link_preview_options'] = ['is_disabled'=>true];
            $blocked = false;
            $result = null;
            try {
                try {
                    $result = $api->call($method,$fields);
                } catch (Problem $e) {
                    if (!isset($item['track']) || !($e->fields['missing']??false)) throw $e;
                    unset($fields['message_id']);
                    $method = 'sendMessage';
                    $result = $api->call($method,$fields);
                }
            } catch (Problem $e) {
                if ($e->getCode()===403) {
                    $blocked = true;
                    $items = [];
                } elseif ($e->getCode()!==400) {
                    throw $e;
                } elseif ($method!=='answerCallbackQuery' && $method!=='editMessageReplyMarkup') {
                    error_log("Telegram: 400 $method");
                }
            }
            $this->db->transactional(function () use ($chat,$item,$old,$result,$blocked,$items) {
                $chat->scope();
                $message = $result['message_id']??null;
                if ($blocked) $chat->contact(['blocked'=>true]);
                if (isset($item['track']) && $message && $message!==$old && $chat->actor()) {
                    if ($item['track']==='dialog') {
                        $chat->remember(['message'=>$message]+$chat->dialog());
                    } elseif ($receipt = $chat->receipt($old)) {
                        $chat->posted($message,$receipt['access_id'],$receipt);
                    }
                }
                if ($items) $this->db->executeStatement('UPDATE telegram_outbox SET items=?',[json_encode($items,JSON_THROW_ON_ERROR)]);
                else $this->db->executeStatement('DELETE FROM telegram_outbox');
            });
        }
    }
}
