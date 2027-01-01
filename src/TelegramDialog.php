<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Process one update in short transactions, rechecking access between external requests. */
final class TelegramDialog
{
    private const EXPIRED = 'Эта форма уже не действует. Отправь /start или используй последние кнопки.';
    private const FINISH = 'Сначала закончи открытую операцию или отмени её командой /cancel.';
    private array $state;
    public private(set) array $books;
    private ?string $access;
    private TelegramForm $form;

    public function __construct(private Connection $db, private TelegramChat $chat, private AiSettings $ai,
        private array $event, private ?\Closure $provider=null) {}

    /** A closure performs external I/O outside the transaction. Recheck access on return. */
    public function respond(?array $inference=null): array|\Closure
    {
        $e = $this->event;
        if (!isset($e['text']) && !isset($e['voice']) && !isset($e['callback']) && !isset($e['pages'])) return [];
        $actor = $this->chat->actor();
        if (!$actor || ($e['date']??PHP_INT_MAX)<$actor['linked']) return [];
        $this->books = $this->chat->books();
        $this->state = $this->chat->dialog();
        $ack = isset($e['callback']) ? ['callback_query_id'=>$e['callback']] : null;
        try {
            // A domain error after a multi-line edit must roll back the edit and its mapping together.
            $out = $this->db->transactional(fn()=>$this->route($inference));
        } catch (Problem $failure) {
            if (!$ack) return [$this->reply(['text'=>$failure->getMessage()])];
            $ack['text'] = mb_substr($failure->getMessage(),0,190);
            $out = [];
        }
        if ($ack) array_unshift($out,['method'=>'answerCallbackQuery','fields'=>$ack]);
        return $out;
    }

    private function route(?array $inference): array|\Closure
    {
        if (!$this->books) {
            return [$this->reply(['text'=>TelegramScreen::welcome($this->event['firstName']??'')])];
        }
        $e = $this->event;
        $first = array_find_key($this->books,static fn($b)=>!$b['excluded']);
        $this->access = $this->state['access']??$first;
        $message = $this->state['message']??null;
        $draft = $this->state['draft']??null;
        $receipt = null;
        $new = false;
        $text = $e['text']??'';
        if (isset($e['pages']) || ReceiptFormat::recognize($text)) return $this->receiveReceipt($inference);
        $command = explode(' ',$text,2)[0];
        $saved = in_array($e['data']??null,['edit','new'],true);
        $deleting = ($this->state['input']??null)==='reason';
        if ($saved || (isset($e['reply']) && $e['reply']!==$message && !str_starts_with($text,'/'))) {
            $id = $saved ? $e['id'] : $e['reply'];
            $receipt = $this->chat->receipt($id);
            Problem::check($receipt!==null,self::EXPIRED);
            $this->access = $receipt['access_id'];
            Problem::check(isset($this->books[$this->access]) && !$this->books[$this->access]['excluded'],
                'Этот бюджет скрыт или доступ к нему отозван. Проверь настройки.');
            Problem::check(!$draft || (!$saved && !$deleting && TelegramInput::correction($text)!==null
                && ($draft['op']??null)!==$receipt['op']),self::FINISH);
            $action = [$saved ? ($e['data']==='edit' ? 'edit' : 'home') : 'correct',$id];
            $new = true;
        } elseif (in_array($command,['/start','/menu','/settings','/cancel'],true)) {
            Problem::check(!$draft || $command==='/cancel' || !$this->valid(),self::FINISH);
            if ($command==='/start' || !$this->valid()) $this->access = $first;
            $action = [$command==='/settings' ? 'settings' : 'home'];
            $new = true;
        } else {
            Problem::check($this->valid(),self::EXPIRED);
            if (isset($e['callback'])) {
                $action = $this->state['keys'][$e['data']]??null;
                Problem::check($action && $e['id']===$message,self::EXPIRED);
            } elseif ($deleting) {
                Problem::check($message && $e['id']>$message,self::EXPIRED);
                Problem::check($text!=='' && !str_starts_with($text,'/') && !TelegramInput::confirms($text)
                    && mb_strlen($text)<=500 && !str_contains($text,"\0"),
                    'Выбери причину или напиши её текстом до 500 знаков. Подтвердить удаление можно только кнопкой.');
                $action = ['delete',$text];
            } elseif (isset($this->state['input'])) {
                $action = ['inputValue'];
            } elseif (isset($this->state['picker']) && !str_starts_with($text,'/')) {
                Problem::check($message && $e['id']>$message,self::EXPIRED);
                $action = ['search'];
            } elseif (TelegramInput::confirms($text)) {
                Problem::check($message && $e['id']>$message && in_array(['apply'],$this->state['keys']??[],true),
                    'Пока нечего подтверждать. Проверь поля последней формы или отправь /start.');
                $action = ['apply'];
            } elseif (str_starts_with($text,'/')) {
                throw new Problem('Команды чата — /start, /menu, /settings и /cancel.');
            } elseif (!$this->state && $first && !$this->books[$first]['favorite']
                && count(array_filter($this->books,static fn($b)=>!$b['excluded']))>1) {
                $action = ['books','switch'];
            } else {
                $action = ['suggest'];
            }
        }
        if ($action[0]==='book') {
            [, $mode,$id,$permission,$page] = $action;
            $b = $this->books[$id]??null;
            Problem::check($b && $b['permission']===$permission && (!$b['excluded'] || $mode==='hide'),self::EXPIRED);
            if ($mode==='hide') {
                $this->chat->exclude($id,!$b['excluded']);
                $this->books = $this->chat->books();
                if ($id===$this->access || !$this->access) $this->access = array_find_key($this->books,static fn($b)=>!$b['excluded']);
                $action = ['books','hide',$page];
            } else {
                $this->access = $id;
                if ($mode==='main') {
                    $this->chat->setMain($id);
                    $this->books = $this->chat->books();
                }
                $action = [$mode==='main' ? 'settings' : 'home'];
            }
        }
        if (!$this->access || $action[0]==='books') {
            $this->resetForm();
            $mode = $this->access ? $action[1] : 'hide';
            return $this->show(TelegramScreen::books($this->books,$this->access,$mode,$action[2]??0),$new);
        }
        $book = $this->books[$this->access];
        if (($e['date']??PHP_INT_MAX)<$book['enabled']) return [];
        return Database::inBook($this->db,$book['book'],function () use ($book,$action,$new,$receipt,$inference) {
            $this->chat->lock($this->access,$book['permission']);
            $this->form = new TelegramForm($this->db,$book);
            if ($book['default_account']===null && $this->form->defaults()['account']!=='') {
                $this->chat->defaults($this->access,$this->form->defaults());
            }
            return $this->act($action,$new,$receipt,$inference);
        },true,$book['member']);
    }

    private function receiveReceipt(?array $inference): array|\Closure
    {
        $e = $this->event;
        $link = null;
        if (isset($e['reply'])) {
            $link = $this->chat->receipt($e['reply']);
            Problem::check($link!==null,'Ответь на сообщение бота с записанным расходом.');
            $this->access = $link['access_id'];
        } elseif (isset($e['access'])) {
            $this->access = $e['access'];
        } else {
            Problem::check($this->valid(),self::EXPIRED);
        }
        $book = $this->books[$this->access??'']??null;
        Problem::check($book && !$book['excluded'] && $e['date']>=$book['enabled']
            && ($e['permission']??$book['permission'])===$book['permission'],'Проверь доступ к бюджету чека.');
        $ambiguous = !$link && !isset($e['access'],$e['collected']) && !isset($this->state['access'])
            && !$book['favorite'] && count(array_filter($this->books,static fn($b)=>!$b['excluded']))>1;
        if (isset($e['album']) && empty($e['collected'])) {
            $this->chat->album($e,$ambiguous ? null : $this->access,$book['permission']);
            return [];
        }
        Problem::check(!$ambiguous,'Выбери бюджет через /menu и отправь чек ещё раз.');
        Problem::check(empty($e['invalid']),'Раздели альбом по покупкам и отправь заново.');
        $stamp = [$this->access,$book['permission'],$link];
        if ($inference===null && !empty($e['pages'])) {
            return static function (\Closure $voice, \Closure $download) use ($e,$stamp) {
                $files = [];
                $bytes = 0;
                try {
                    foreach ($e['pages'] as $page) {
                        $file = $download($page);
                        $bytes += strlen($file);
                        Problem::check($bytes<=ReceiptFiles::BATCH,'Уменьши альбом до 40 МиБ.');
                        $files[] = $file;
                    }
                    return compact('files','stamp');
                } catch (Problem $failure) {
                    return ['error'=>$failure->getMessage(),'stamp'=>$stamp];
                }
            };
        }
        Problem::check(!$inference || $stamp===$inference['stamp'],'Доступ или расход изменился. Пришли чек заново.');
        if (isset($inference['error'])) throw new Problem($inference['error']);
        return Database::inBook($this->db,$book['book'],function () use ($e,$book,$link,$inference) {
            $this->chat->lock($this->access,$book['permission']);
            $inbox = new Receipts($this->db,$book['zone'],$book['member'],$book['profile'].' · Telegram');
            $request = $this->db->fetchOne('SELECT gen_random_uuid()');
            $result = $inbox->add(['request'=>$request,'source'=>$e['text']??'']+($link??[]),
                $inference['files']??[],$book['default_account']??'');
            $lead = $result['duplicate'] ? 'Чек уже есть' : ($link ? 'Чек прикреплён к расходу' : 'Чек принят');
            $url=Selection::telegram($this->db,'receipts',['receipt'=>$result['receipt']['id'],'completed'=>(int)$result['receipt']['completed']]);
            $fields=['text'=>$lead.' · '.$book['name']];
            if ($url) $fields['reply_markup']=['inline_keyboard'=>[[['text'=>'Открыть чек','url'=>$url]]]];
            else $fields['text'].='. Открой «Чеки» в Дреньгах для проверки.';
            return [$this->reply($fields)];
        },true,$book['member']);
    }

    private function valid(): bool
    {
        if (!isset($this->state['access'])) return true;
        $b = $this->books[$this->state['access']]??null;
        return $b && !$b['excluded'] && $b['permission']===$this->state['permission'];
    }

    private function resetForm(): void
    {
        $this->state = ['message'=>$this->state['message']??null];
    }

    private function reply(array $fields): array
    {
        $fields['reply_parameters'] = ['message_id'=>$this->event['id'],'allow_sending_without_reply'=>true];
        return ['method'=>'sendMessage','fields'=>$fields];
    }

    private function show(array $screen, bool $new=false): array
    {
        $this->state['access'] = $this->access;
        $this->state['permission'] = $this->books[$this->access??'']['permission']??null;
        $fields = TelegramScreen::render($this->state,...$screen);
        $old = $this->state['message']??null;
        $out = [];
        if ($new || !$old) {
            if ($old) $out[] = ['method'=>'editMessageReplyMarkup','fields'=>['message_id'=>$old,'reply_markup'=>['inline_keyboard'=>[]]]];
            $this->state['message'] = null;
            $out[] = ($new ? $this->reply($fields) : ['method'=>'sendMessage','fields'=>$fields])+['track'=>'dialog'];
        } else {
            $out[] = ['method'=>'editMessageText','fields'=>['message_id'=>$old]+$fields,'track'=>'dialog'];
        }
        $this->chat->remember($this->state);
        return $out;
    }

    private function home(bool $new=false): array
    {
        $this->resetForm();
        $available = (bool)$this->db->fetchOne('SELECT 1 FROM telegram_ai');
        $url=Selection::telegram($this->db,'journal',['period'=>'today','timezone'=>$this->form->budget['zone']]);
        return $this->show(TelegramScreen::home($this->form,$available,$url),$new);
    }

    private function editor(array $draft, bool $new=false, string $lead=''): array
    {
        unset($this->state['input'],$this->state['picker'],$this->state['filter']);
        if (!isset($draft['op']) && $draft['tags']!==($active = $this->form->activeTags($draft['tags']))) {
            $draft['tags'] = $active;
            $lead = trim($lead."\nУбрал недоступные теги из черновика. Проверь выбор.");
        }
        $this->state['draft'] = $draft;
        $this->state['catalog'] = (new Reports($this->db,$draft['zone']))->catalogVersion();
        return $this->show(TelegramScreen::editor($this->form,$draft,$lead),$new);
    }

    private function act(array $action, bool $new, ?array $receipt, ?array $inference): array|\Closure
    {
        $d = $this->state['draft']??null;
        $form = $this->form;
        $arg = $action[1]??null;
        switch ($action[0]) {
            case 'cancel':
                if (in_array(['apply'],$this->state['keys'],true)) {
                    return $this->show(TelegramScreen::confirmCancel($form,$d));
                }
                // Fall through when the displayed form isn't ready to apply.
            case 'home':
            case 'discard':
                return $this->home($new);
            case 'settings':
                $this->resetForm();
                return $this->show(TelegramScreen::settings($form,$this->books),$new);
            case 'create':
                return $this->editor($form->fresh($arg));
            case 'kind':
                return $this->editor($form->revise($d,['kind'=>$arg]));
            case 'edit':
                $this->state['receipt'] = $arg;
                return $this->editor($form->open($receipt['op']),true,'Редактирование');
            case 'reload':
                return $this->editor($form->open($d['op']),false,'Текущая версия с сайта');
            case 'delete':
            case 'void':
                $message = $this->state['receipt'];
                $link = $this->chat->receipt($message);
                Problem::check($link && $link['access_id']===$this->access && $link['op']===$d['op'],self::EXPIRED);
                $saved = $form->open($d['op']);
                if ($saved['version']!==$d['version'] || $saved['zone']!==$d['zone']
                    || $this->state['catalog']!==(new Reports($this->db,$d['zone']))->catalogVersion()) {
                    return $this->editor($d,false,'Данные изменились. Удаление остановлено.');
                }
                if ($action[0]==='delete') {
                    $this->state['input'] = 'reason';
                    return $this->show(TelegramScreen::confirmDelete($form,$saved,$arg));
                }
                $result = $form->delete($d['op'],$d['version'],$arg);
                $this->chat->posted($message,$this->access,$result);
                $fields = ['message_id'=>$message]+TelegramScreen::posted($form,$saved,true);
                return [['method'=>'editMessageText','fields'=>$fields],...$this->afterPost('Операция удалена.')];
            case 'linkPage':
                return $this->show(TelegramScreen::editor($form,$d,linkPage:$arg));
            case 'unlink':
                return $this->editor(TelegramForm::unlink($d,$arg));
            case 'detachUrl':
                array_splice($d['externalLinks'],$arg,1);
                return $this->editor($d);
            case 'choose':
                if (!isset($action[2])) unset($this->state['filter']);
                $this->state['picker'] = $arg;
                return $this->picker($action[2]??0);
            case 'search':
                return $this->search($inference);
            case 'pick':
                $value = $action[2];
                if (!isset($form->options($arg,$d)[$value])) {
                    $this->state['picker'] = $arg;
                    unset($this->state['filter']);
                    return $this->picker(0,false,'Справочник изменился. Выбери другой пункт.');
                }
                if ($arg==='defaultAccount' || $arg==='defaultAsset') {
                    $values = $form->defaults();
                    $values[$arg==='defaultAccount'?'account':'asset'] = $value;
                    $b = ['default_account'=>$values['account'],'default_asset'=>$values['asset']]+$form->budget;
                    $this->form = new TelegramForm($this->db,$b);
                    $this->chat->defaults($this->access,$this->form->defaults());
                    $this->resetForm();
                    return $this->show(TelegramScreen::settings($this->form,$this->books));
                }
                if ($arg==='tags') {
                    $d['tags'] = in_array($value,$d['tags'],true) ? array_values(array_diff($d['tags'],[$value])) : [...$d['tags'],$value];
                    Problem::check(count($d['tags'])<=50,'Можно выбрать до 50 тегов.');
                    $this->state['draft'] = $d;
                    $this->state['picker'] = $arg;
                    return $this->picker($action[3]);
                }
                return $this->editor($form->revise($d,[$arg=>$value]));
            case 'input':
                $this->state['input'] = $arg;
                return $this->show(TelegramScreen::prompt($form,$d,$arg));
            case 'clear':
                if (str_starts_with($arg,'linkTitle:')) return $this->editor(TelegramInput::field($form,$d,$arg,''));
                return $this->editor($form->revise($d,[$arg=>'']));
            case 'now':
                return $this->editor($form->revise($d,['when'=>null]));
            case 'fold':
                return $this->editor(['fold'=>$arg]+$d);
            case 'form':
                return $this->editor($d);
            case 'apply':
                if ($this->state['catalog']!==(new Reports($this->db,$d['zone']))->catalogVersion()) {
                    return $this->editor($d,false,'Справочники изменились. Проверь поля ещё раз.');
                }
                try {
                    $form->validate($d);
                } catch (Problem) {
                    return $this->editor($d);
                }
                return $this->post($d,$this->state['receipt']??null);
            case 'inputValue':
                if (isset($this->event['text'])) return $this->input($this->event['text']);
                break;
            case 'correct':
                $d = $form->open($receipt['op']);
                $correction = TelegramInput::correction($this->event['text']??'');
                if ($correction) {
                    [$before,$after] = $correction;
                    $current = $d['amount'];
                    $d = TelegramInput::field($form,$d,'amount',$after);
                    $unitsMatch = mb_stripos($this->event['text'],'цент')===false || $form->acceptsCents($d['asset']);
                    if ($unitsMatch && !TelegramForm::paired($d) && $receipt['version']===$d['version'] && $form->amount($before,$d['asset'])===$current) {
                        return $this->post($d,$arg,true);
                    }
                    Problem::check(!isset($this->state['draft']),self::FINISH);
                    $this->state['receipt'] = $arg;
                    return $this->editor($d,true,$unitsMatch ? 'На сайте сейчас сумма '.$current.'. Проверь предложенную правку.'
                        : 'В сообщении указаны центы. Проверь валюту и сумму.');
                }
                $this->state['receipt'] = $arg;
                break;
        }
        return $this->interpret($d,$inference);
    }

    private function picker(int $page, bool $new=false, string $hint=''): array
    {
        $ai = (bool)$this->db->fetchOne('SELECT 1 FROM telegram_ai');
        return $this->show(TelegramScreen::picker($this->form,$this->state['draft']??null,$this->state['picker'],
            $page,$this->state['filter']??null,$ai,$hint),$new);
    }

    private function search(?array $result): array|\Closure
    {
        $field = $this->state['picker'];
        $d = $this->state['draft']??null;
        $options = $this->form->options($field,$d);
        if (!$options && $result===null) return $this->picker(0,true);
        $tags = $field==='tags';
        $heard = $result['heard']??null;
        $text = $this->event['text']??($heard===null ? null : rtrim($heard," .!?,"));
        $matches = TelegramSearch::find($options,$text===null ? [] : TelegramSearch::terms($text,$tags));
        $words = $matches['missing'];
        $hint = $heard!==null ? TelegramScreen::heard($heard) : '';
        if ($words || $text===null || $result!==null) {
            [$client,$version] = $this->ai->telegram($this->provider)??[null,null];
            $stamp = hash('sha256',serialize([$this->access,$this->state,$options,$version]));
            Problem::check($result===null || ($client && $result['stamp']===$stamp),
                'Во время поиска данные изменились. Открой список и повтори запрос.');
            if (isset($result['error'])) {
                if ($text===null) throw new Problem($result['error']);
                $hint = trim($hint."\n".$result['error'].' Показываю совпадения по тексту.');
            } elseif (isset($result['extra'])) {
                $extra = $result['extra'];
                if ($extra['ids']) {
                    $matches['ids'] = array_merge($matches['ids'],$extra['ids']);
                    $matches['unique'] = array_merge($matches['unique'],$extra['unique']);
                    $matches['missing'] = $extra['missing'];
                }
            } elseif ($client && ($words || $text===null)) {
                $kind = TelegramSearch::kind($field,$d);
                $voice = $this->event['voice']??null;
                return static function (\Closure $download) use ($client,$kind,$voice,$heard,$words,$stamp,$options) {
                    try {
                        if ($voice && $heard===null) {
                            $heard = $client->transcribe($download($voice),"Поиск в списке. Поле — $kind.");
                            return compact('stamp','heard');
                        }
                        $extra = TelegramSearch::assist($client,$kind,$words,$options);
                        return compact('stamp','heard','extra');
                    } catch (Problem $e) {
                        return compact('stamp','heard')+['error'=>$e->getMessage()];
                    }
                };
            } elseif ($text===null) {
                throw new Problem('Напиши часть названия. Для голосового поиска разреши нейросеть в предпочтениях бюджета.');
            }
        }
        if ($tags) {
            $selected = array_values(array_unique([...$d['tags'],...$matches['unique']]));
            Problem::check(count($selected)<=50,'Можно выбрать до 50 тегов.');
            $this->state['draft']['tags'] = $selected;
        }
        $this->state['filter'] = ['ids'=>$matches['ids'],'partial'=>(bool)$matches['missing']];
        return $this->picker(0,true,$hint);
    }

    private function input(string $text): array
    {
        $d = $this->state['draft'];
        $field = $this->state['input'];
        try {
            $updated = TelegramInput::field($this->form,$d,$field,$text);
        } catch (Problem $e) {
            return $this->show(TelegramScreen::prompt($this->form,$d,$field,$e->getMessage()));
        }
        return $this->editor($updated);
    }

    private function post(array $d, ?int $receipt, bool $direct=false): array
    {
        $message = $receipt??$this->state['message'];
        Problem::check(is_int($message) && $message>0,self::EXPIRED);
        $result = $this->form->save($d);
        $this->chat->posted($message,$this->access,$result);
        if (!$receipt) $this->chat->recent($this->access,$d['asset']);
        $saved = TelegramScreen::posted($this->form,$this->form->open($result['op']));
        $out = [['method'=>'editMessageText','fields'=>['message_id'=>$message]+$saved,'track'=>'receipt']];
        if ($direct) return [...$out,$this->reply(['text'=>'Окей, поправил.'])];
        return [...$out,...$this->afterPost($receipt ? 'Окей, поправил.' : null)];
    }

    private function afterPost(?string $notice): array
    {
        $out = [];
        if ($notice) $out[] = ['method'=>'editMessageText','fields'=>['message_id'=>$this->state['message'],
            'text'=>$notice,'reply_markup'=>['inline_keyboard'=>[]]]];
        $this->state = [];
        return [...$out,...$this->home()];
    }

    private function interpret(?array $d, ?array $result): array|\Closure
    {
        $connection = $this->ai->telegram($this->provider);
        Problem::check($connection!==null,'Для свободного текста и голоса нужно разрешить нейросеть в предпочтениях этого бюджета. Кнопки доступны по /start.');
        [$client,$version] = $connection;
        $field = $this->state['input']??null;
        $choices = $this->form->choices();
        $draft = $d ? $this->form->describe($d) : [];
        $now = $this->form->now;
        $event = $this->event;
        $stamp = hash('sha256',serialize([$this->access,$this->form->budget['permission'],$this->form->budget['zone'],
            $version,$d,$field,$choices,$this->state['message']??null]));
        if ($result!==null) {
            Problem::check($result['stamp']===$stamp,'Пока я разбирал сообщение, данные изменились. Проверь форму и повтори.');
            if (isset($result['error'])) throw new Problem($result['error']);
            if ($field==='note') return $this->input(TelegramIntent::note($result['heard']));
        }
        if (!isset($result['patch'])) {
            $heard = $result['heard']??null;
            $allowed = $this->form->allowed(...);
            return static function (\Closure $download) use ($client,$now,$event,$choices,$draft,$field,$stamp,$heard,$allowed) {
                try {
                    if ($heard===null && isset($event['voice'])) {
                        $heard = TelegramIntent::transcribe($client,$download($event['voice']),$choices);
                        return compact('stamp','heard');
                    }
                    $text = $event['text']??$heard;
                    if ($field) $text = 'Измени только поле '.$field.' на следующее значение. '.$text;
                    $patch = TelegramIntent::suggest($client,$text,$choices,$draft,$now,$allowed);
                    return compact('stamp','patch','heard');
                } catch (Problem $e) {
                    return ['stamp'=>$stamp,'error'=>$e->getMessage()];
                }
            };
        }
        if ($field) {
            $value = $result['patch'][$field]??null;
            Problem::check(is_string($value),'Не удалось разобрать значение. Введи его текстом.');
            return $this->input($value);
        }
        $next = $this->form->revise($d,$result['patch']);
        $lead = isset($d['op']) ? 'Предлагаю исправить запись' : 'Проверь, правильно ли я понял';
        if (isset($result['heard'])) $lead .= "\n".TelegramScreen::heard($result['heard']);
        return $this->editor($next,true,$lead);
    }
}
