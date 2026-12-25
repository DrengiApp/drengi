<?php
declare(strict_types=1);

namespace Drengi;

/** Outbound Bot API only. Neither upstream response bodies nor URLs containing a token belong in logs. */
final readonly class TelegramApi
{
    private const LIMIT = 5*1024*1024;

    public function __construct(#[\SensitiveParameter] private string $token, private \Closure $http=self::request(...)) {}

    private static function request(#[\SensitiveParameter] string $url, #[\SensitiveParameter] ?array $fields): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>($fields['timeout']??0)+15,
            CURLOPT_MAXFILESIZE=>$fields===null ? ReceiptFiles::MAX : self::LIMIT]);
        if ($fields!==null) {
            curl_setopt_array($curl,[CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_POSTFIELDS=>json_encode($fields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        }
        if (str_ends_with($url,'/getUpdates')) WorkerStop::interruptible($curl);
        $body = curl_exec($curl);
        return [curl_getinfo($curl,CURLINFO_RESPONSE_CODE),$body];
    }

    public function call(string $method, #[\SensitiveParameter] array $fields): array|bool
    {
        [$code,$body] = ($this->http)('https://api.telegram.org/bot'.$this->token.'/'.$method,$fields);
        $data = is_string($body) ? json_decode($body,true,64) : null;
        if ($code===200 && ($data['ok']??null)===true && (is_array($data['result']??null) || ($data['result']??null)===true)) {
            return $data['result'];
        }
        $description = (string)($data['description']??'');
        if ($code===400 && str_starts_with($method,'editMessage') && str_contains($description,'message is not modified')) {
            return ['message_id'=>$fields['message_id']];
        }
        $missing = $code===400 && (str_contains($description,'message to edit not found') || str_contains($description,"message can't be edited"));
        throw new Problem(match ($code) {
            401,404=>'Telegram отклонил токен бота.',
            409=>'У бота другой получатель обновлений. Проверь вебхук и другие установки.',
            429=>'Telegram ограничил частоту запросов.',
            default=>'Не удалось выполнить запрос к Telegram.',
        },$code>=400 ? $code : 502,['retry'=>(int)($data['parameters']['retry_after']??0),'missing'=>$missing]);
    }

    public function voice(array $voice): string
    {
        $limit = 'Нужно голосовое сообщение до 2 минут и 5 МБ.';
        Problem::check(is_string($voice['file_id']??null) && ($voice['duration']??0)<=120 && ($voice['file_size']??0)<=self::LIMIT,$limit);
        $body = $this->file($voice,self::LIMIT,$limit);
        Problem::check(str_starts_with($body,'OggS'),'Не удалось получить голосовое сообщение.');
        return $body;
    }

    public function attachment(array $file): string
    {
        return $this->file($file,ReceiptFiles::MAX,'Файл чека должен быть не больше 16 МиБ.');
    }

    private function file(array $input, int $max, string $limit): string
    {
        Problem::check(is_string($input['file_id']??null) && ($input['file_size']??0)<=$max,$limit);
        $file = $this->call('getFile',['file_id'=>$input['file_id']]);
        $path = $file['file_path']??null;
        Problem::check(($file['file_size']??0)<=$max,$limit);
        Problem::check(is_string($path) && preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.[A-Za-z0-9]+$~D',$path),
            'Telegram не вернул файл.');
        [$code,$body] = ($this->http)('https://api.telegram.org/file/bot'.$this->token.'/'.$path,null);
        Problem::check($code===200 && is_string($body) && strlen($body)<=$max,'Не удалось получить файл Telegram.');
        return $body;
    }
}
