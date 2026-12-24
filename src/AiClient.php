<?php
declare(strict_types=1);

namespace Drengi;

/** OpenAI-compatible endpoints. Never include request URLs, headers, audio or upstream error bodies in exceptions. */
final readonly class AiClient
{
    private const LUNA = 'gpt-6-luna';
    public const DEFAULTS = ['base'=>'https://api.openai.com/v1','model'=>self::LUNA,'voice'=>'gpt-transcribe'];
    private const LIMIT = 131072;

    public function __construct(#[\SensitiveParameter] private array $config, private \Closure $send=self::request(...)) {}

    public static function base(mixed $value): string
    {
        $base = is_string($value) ? rtrim(trim($value),'/') : '';
        Problem::check(strlen($base)<=240 && preg_match('~^https://([a-z0-9.-]+)(?::([1-9]\d{0,4}))?((?:/[a-zA-Z0-9._-]+)*)$~D',$base,$m)
            && filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) && preg_match('/\.[a-z]{2,}$/D',$m[1])
            && (int)$m[2]<=65535 && !array_intersect(['.','..'],explode('/',$m[3])),
            'Укажи базовый HTTPS-адрес публичного API без пароля и параметров, например https://api.openai.com/v1.');
        return $base;
    }

    private static function request(string $url, #[\SensitiveParameter] string $key, #[\SensitiveParameter] array $fields): array
    {
        // Pin the validated answers for this request. A second DNS lookup must not reach a private address.
        $host = parse_url($url,PHP_URL_HOST);
        $port = parse_url($url,PHP_URL_PORT)??443;
        $addresses = [];
        foreach (@dns_get_record($host.'.',DNS_A|DNS_AAAA) ?: [] as $row) {
            $ip = $row['ip']??$row['ipv6']??null;
            if (!$ip) continue;
            Problem::check((bool)filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)
                && (!isset($row['ipv6']) || preg_match('/^[23][a-f0-9]{3}:/i',$ip) && !str_starts_with($ip,'2002:')),
                'Адрес сервиса должен быть публичным.');
            $addresses[] = isset($row['ipv6']) ? "[$ip]" : $ip;
        }
        Problem::check((bool)$addresses,'Не удалось найти сервер распознавания.',502);
        $headers = ['Authorization: Bearer '.$key];
        if (!isset($fields['file'])) {
            $headers[] = 'Content-Type: application/json';
            $fields = json_encode($fields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }
        $curl = curl_init($url);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_RESOLVE=>[$host.':'.$port.':'.implode(',',$addresses)],CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,CURLOPT_MAXFILESIZE=>self::LIMIT,CURLOPT_POSTFIELDS=>$fields]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $data = is_string($body) && strlen($body)<=self::LIMIT ? json_decode($body,true,32) : null;
        Problem::check($status===200 && is_array($data),match ($status) {
            401,403=>'Сервис распознавания отклонил ключ. Проверь настройки подключения.',
            429=>'Лимит распознавания исчерпан. Попробуй позже.',
            400,404,422=>'Проверь адрес API, модель и поддержку формата запроса.',
            default=>'Сервис распознавания недоступен. Попробуй позже.',
        },502);
        return $data;
    }

    private function call(string $route, #[\SensitiveParameter] array $fields): array
    {
        return ($this->send)(self::base($this->config['base']).'/'.$route,$this->config['token'],$fields);
    }

    public function transcribe(#[\SensitiveParameter] string $audio, #[\SensitiveParameter] string $prompt=''): string
    {
        Problem::check(str_starts_with($audio,'OggS') && strlen($audio)<=5*1024*1024,'Нужно голосовое сообщение Telegram до 5 МБ.');
        $fields = ['model'=>$this->config['voice'],'file'=>new \CURLStringFile($audio,'voice.ogg','audio/ogg')];
        if ($prompt!=='') $fields['prompt'] = $prompt;
        $data = $this->call('audio/transcriptions',$fields);
        $text = $data['text']??null;
        Problem::check(is_string($text) && trim($text)!=='','Не удалось разобрать голосовое сообщение.');
        return trim($text);
    }

    public function extract(string $instructions, #[\SensitiveParameter] array $input, array $schema, string $name='transaction_patch',
                            #[\SensitiveParameter] array $images=[], int $tokens=700): array
    {
        $content = json_encode($input,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($images) {
            $content = [['type'=>'text','text'=>$content]];
            foreach ($images as $jpeg) {
                $content[] = ['type'=>'image_url','image_url'=>['url'=>'data:image/jpeg;base64,'.base64_encode($jpeg)]];
            }
        }
        $request = ['model'=>$this->config['model'],'messages'=>[
            ['role'=>'system','content'=>$instructions],
            ['role'=>'user','content'=>$content],
        ],'response_format'=>['type'=>'json_schema','json_schema'=>['name'=>$name,'strict'=>true,'schema'=>$schema]],
            'max_completion_tokens'=>$tokens,'store'=>false];
        if ($request['model']===self::LUNA && rtrim($this->config['base'],'/')===self::DEFAULTS['base']) {
            $request['reasoning_effort'] = 'none';
        }
        $reply = $this->call('chat/completions',$request);
        $choice = $reply['choices'][0]??[];
        $content = $choice['message']['content']??null;
        $patch = is_string($content) ? json_decode($content,true,8) : null;
        Problem::check(($choice['finish_reason']??null)==='stop' && empty($choice['message']['refusal']) && is_array($patch),
            'Не получилось разобрать операцию. Попробуй сказать иначе или воспользуйся кнопками.');
        return $patch;
    }
}
