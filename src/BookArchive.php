<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

final readonly class BookArchive
{
    private const FORMAT = 'drengi-book/3';
    private const RECEIPTS = 'drengi-book/4';
    private const MARKS = 'drengi-book/5';
    private const LINKS = 'drengi-book/6';
    private const URLS = 'drengi-book/7';
    private const TRANSACTIONS = 'drengi-transactions/1';
    private const TRANSACTIONS_URLS = 'drengi-transactions/2';
    private const TRANSACTION_SECTIONS = [
        'assets'=>'id,name,code,scale,crypto',
        'objects'=>'id,kind,name,parent,debt,is_default',
        'entries'=>'op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,mentions',
    ];
    public const MAX_ZIP = 64*1024*1024;
    private const MAX_DATA = 256*1024*1024;
    private const SETTINGS = 'imported_through,movements,controls,fee_category';

    public function __construct(private Connection $db, private string $zone='UTC') {}

    /** Export only the selected book, never access rights, sessions, request IDs or global prices. */
    public function export(bool $operations=false, bool $originals=true): string
    {
        if ($operations) return $this->pack([],operations:true);
        $settings=$this->db->fetchAssociative('SELECT name,default_timezone,'.self::SETTINGS.',array_to_json(exception_tags) AS exception_tags FROM public.books');
        $settings['exception_tags']=json_decode($settings['exception_tags']);
        if (!$settings['exception_tags']) unset($settings['exception_tags']);
        return $this->pack($settings,originals:$originals);
    }

    private static function sections(string $format=self::FORMAT): array
    {
        $tables = BookData::COLUMNS;
        if ($format!==self::URLS) unset($tables['operation_urls']);
        if (!in_array($format,[self::LINKS,self::URLS],true)) unset($tables['operation_links']);
        if (!in_array($format,[self::MARKS,self::LINKS,self::URLS],true)) unset($tables['debt_marks']);
        if (!in_array($format,[self::RECEIPTS,self::MARKS,self::LINKS,self::URLS],true)) unset($tables['receipts'],$tables['receipt_rules'],$tables['receipt_files']);
        if ($format==='drengi-book/1') {
            unset($tables['book_sources']);
            $tables['history'] = str_replace('actor_id,','',$tables['history']);
        } else {
            $tables['archive_users'] = $format==='drengi-book/2' ? 'id,name,member,timezone' : 'id,name,member';
        }
        return $tables;
    }

    private static function transactionSections(string $format): array
    {
        return self::TRANSACTION_SECTIONS+($format===self::TRANSACTIONS_URLS ? ['operation_urls'=>BookData::COLUMNS['operation_urls']] : []);
    }

    private static function section(string $table): string
    {
        return match ($table) {
            'archive_users'=>'users', 'book_sources'=>'source', default=>$table,
        };
    }

    private function pack(array $settings, bool $converted=false, bool $operations=false, bool $originals=false): string
    {
        // During replacement the temporary tables already shadow the live budget.
        $schema = $converted ? 'pg_temp' : 'public';
        $path = tempnam(sys_get_temp_dir(),'drengi-');
        $files = [];
        $zip = new ZipArchive();
        try {
            $format = self::FORMAT;
            if (!$converted && $this->db->fetchOne('SELECT 1 FROM public.operation_urls LIMIT 1')) {
                $format=$operations ? self::TRANSACTIONS_URLS : self::URLS;
            } elseif (!$operations && !$converted) {
                if ($this->db->fetchOne('SELECT 1 FROM public.operation_links WHERE book=target_book LIMIT 1')) $format=self::LINKS;
                elseif ($this->db->fetchOne('SELECT 1 FROM public.debt_marks LIMIT 1')) $format=self::MARKS;
                elseif ($this->db->fetchOne('SELECT EXISTS(SELECT FROM public.receipts) OR EXISTS(SELECT FROM public.receipt_rules)')) $format=self::RECEIPTS;
            }
            $meta = ['format'=>$format,'settings'=>$settings];
            $media = new ReceiptFiles($this->db);
            $originals = $originals && $format!==self::FORMAT && $media->fits();
            if ($operations) $meta = ['format'=>$format===self::TRANSACTIONS_URLS ? $format : self::TRANSACTIONS];
            elseif (!$converted) $meta['origin'] = $this->db->fetchOne('SELECT archive_id FROM public.books');
            Problem::check($path && $zip->open($path,ZipArchive::OVERWRITE)===true, 'Не удалось создать архив.',500);
            $total = 524288; // Reserve space for the manifest within the same read/write limit.
            foreach ($operations ? self::transactionSections($format) : self::sections($format) as $table=>$cols) {
                $name = self::section($table);
                $fields = preg_replace('/\b(wall|moment|minor|factor|eur)\b/','$1::text AS $1',$cols);
                if ($table==='entries') $fields=str_replace(',note,',','.TagNotes::sql($schema).' AS note,',$fields);
                if ($table==='receipt_files') $fields .= ',payload IS NOT NULL AS stored';
                if ($table==='icons') $fields = "id,png,to_char(created_at AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS created_at";
                if ($table==='objects') {
                    $fields = str_replace('through', "to_char(through AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS through", $fields);
                }
                if ($table==='debt_marks') {
                    $fields="account,to_char(created AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created,
                        to_char(through AT TIME ZONE 'UTC','YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS through,amounts";
                }
                $sort = match ($table) {
                    'manual_rates','rate_rules'=>'asset,day', 'history'=>'version', 'book_sources'=>'section,key',
                    'entries'=>$converted?'wall,id':'id','debt_marks'=>'account,created,through,amounts',
                    'operation_links'=>'op,target_op','operation_urls'=>'op', default=>'id',
                };
                $fp = $files[] = tmpfile();
                if (!$fp) throw new Problem('Не удалось создать временный файл.',500);
                $rows = 0;
                $hash = hash_init('sha256');
                $where = !$operations ? '' : match ($table) {
                    'entries'=>" WHERE kind<>'opening'",
                    'operation_urls'=>'',
                    'assets'=>" WHERE id IN (SELECT asset FROM entries WHERE kind<>'opening')",
                    'objects'=><<<'SQL'
                         WHERE kind<>'author' AND id IN (
                            WITH RECURSIVE used(id) AS (
                                SELECT unnest(ARRAY[account,ref]||tags) FROM entries WHERE kind<>'opening'
                                UNION SELECT o.parent FROM objects o JOIN used u ON u.id=o.id WHERE o.parent IS NOT NULL
                            ) SELECT id FROM used)
                        SQL,
                };
                if ($table==='operation_links') $where=' WHERE book=target_book';
                if ($table==='receipt_files') $where=' WHERE NOT previous';
                $sql = "SELECT row_to_json(r) FROM (SELECT $fields FROM $schema.$table$where ORDER BY $sort) r";
                foreach ($this->db->iterateColumn($sql) as $row) {
                    if ($table==='receipt_files') {
                        $file = json_decode($row,true,8,JSON_THROW_ON_ERROR);
                        $file['path'] = null;
                        if ($originals && $file['stored']) {
                            $file['path'] = ReceiptFiles::path($file);
                            Problem::check($zip->addFromString($file['path'],$media->content($file['id'])),
                                'Не удалось сохранить оригинал чека.');
                            $total += $file['bytes'];
                        }
                        unset($file['stored']);
                        $row = json_encode($file,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                    }
                    if ($table==='icons') {
                        $icon = json_decode($row,true,8,JSON_THROW_ON_ERROR);
                        $id = $icon['id'];
                        $png = base64_decode($icon['png'],true);
                        $file = "icons/$id.png";
                        Problem::check($png && strlen($png)<=524288 && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$id)
                            && $rows<8191-count(self::sections($format)) && $zip->addFromString($file,$png),'Не удалось сохранить базу значков.');
                        $total += strlen($png);
                        $row = json_encode(['id'=>$id,'path'=>$file,'sha256'=>hash('sha256',$png),'created_at'=>$icon['created_at']],
                            JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                    }
                    $line = $row."\n";
                    $total += strlen($line);
                    Problem::check($total<=self::MAX_DATA && strlen($line)<=8388608,'Данные превышают размер переносимого архива.');
                    Problem::check(fwrite($fp,$line)===strlen($line),'Не удалось сохранить все строки архива.',500);
                    hash_update($hash,$line);
                    ++$rows;
                }
                $meta['files'][$name] = ['rows'=>$rows,'sha256'=>hash_final($hash)];
                Problem::check(fflush($fp) && $zip->addFile(stream_get_meta_data($fp)['uri'],"$name.jsonl"),
                    'Не удалось добавить файл в архив.',500);
            }
            Problem::check($zip->numFiles<8192,'Слишком много вложений для одного архива.');
            Problem::check($zip->addFromString('manifest.json',json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) && $zip->close(),
                'Не удалось сохранить архив.',500);
            clearstatcache(true,$path);
            Problem::check(filesize($path)<=self::MAX_ZIP,'Архив превышает 64 МиБ.');
            $bytes = file_get_contents($path);
            Problem::check($bytes && strlen($bytes)===filesize($path), 'Не удалось прочитать архив.',500);
            return $bytes;
        } finally {
            unset($zip);
            foreach ($files as $fp) if (is_resource($fp)) fclose($fp);
            if ($path && is_file($path)) unlink($path);
        }
    }

    private static function native(ZipArchive $zip, string $prefix, array $meta, BookData $data, array $files, bool $partial): array
    {
        $legacy = $meta['format']==='drengi-book/1';
        $tables = $partial ? self::transactionSections($meta['format']) : self::sections($meta['format']);
        unset($files[$prefix.'manifest.json']);
        $settings = $partial ? [] : ($meta['settings']??null);
        if (!$partial) Problem::check(is_array($settings) && !array_diff(explode(',',self::SETTINGS),array_keys($settings))
            && is_array($meta['files']??null) && count($meta['files'])===count($tables)
            && ($legacy || (is_string($settings['name']??null) && trim($settings['name'])!=='' && mb_strlen($settings['name'])<=256))
            && ($settings['fee_category']===null || is_string($settings['fee_category']))
            && is_int($settings['movements']) && $settings['movements']>=0 && is_int($settings['controls']) && $settings['controls']>=0,
            'Неполное описание бюджета Drengi.');
        $oldZone = $partial || in_array($meta['format'],[self::FORMAT,self::RECEIPTS,self::MARKS,self::LINKS,self::URLS],true)
            ? null : Clock::zone($settings['timezone']??'')->getName();
        unset($settings['timezone']);
        if (isset($settings['default_timezone'])) Clock::preference($settings['default_timezone']);
        if (isset($settings['imported_through'])) Clock::day($settings['imported_through']);
        $missingDescriptions = [];
        foreach ($tables as $table=>$cols) {
            $name = self::section($table);
            $file = $prefix.$name.'.jsonl';
            unset($files[$file]);
            $stream = $zip->getStream($file);
            Problem::check($stream!==false,"В архиве отсутствует $table.");
            $hash = hash_init('sha256');
            $rows = 0;
            $names = explode(',',!$legacy && $table==='icons' ? 'id,path,sha256,created_at' : $cols);
            if ($table==='receipt_files') $names[] = 'path';
            try {
                while (($line=fgets($stream,8388610))!==false) {
                    hash_update($hash,$line);
                    $row = json_decode($line,false,48,JSON_THROW_ON_ERROR);
                    if ($partial && is_object($row)) {
                        $row = (object)array_intersect_key((array)$row,array_flip($names));
                        if ($table==='objects' && ($row->kind??null)==='author') { ++$rows; continue; }
                    }
                    if ($table==='entries' && is_object($row)) $row->mentions ??= null;
                    if ($table==='icons' && is_object($row)) $row->created_at ??= null;
                    // Default only missing fields. An explicit empty description clears the imported text.
                    if ($table==='objects' && is_object($row)) {
                        if (!$partial) {
                            $row->assigned_to ??= null;
                            if (!property_exists($row,'description')) {
                                $row->description='';
                                if (in_array($row->kind??null,['account','folder'],true)) $missingDescriptions[]=$row->id??null;
                            }
                        }
                        if (!property_exists($row,'is_default')) $row->is_default=false;
                    }
                    Problem::check(is_object($row) && strlen($line)<=8388608
                        && !array_diff($names,array_keys((array)$row)) && count((array)$row)===count($names),
                        "Неверный состав строки $table.");
                    if ($table==='icons' && !$legacy) {
                        Problem::check(is_string($row->id) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$row->id)
                            && $row->path==="icons/{$row->id}.png" && isset($files[$prefix.$row->path]),'Нет PNG значка.');
                        unset($files[$prefix.$row->path]);
                        $png = $zip->getFromName($prefix.$row->path,524289);
                        Problem::check($png && strlen($png)<=524288 && hash('sha256',$png)===$row->sha256,
                            'Не совпала контрольная сумма PNG.');
                        $data->add('icons',['id'=>$row->id,'png'=>base64_encode($png),'created_at'=>$row->created_at]);
                    } elseif ($table==='receipt_files') {
                        $path = ReceiptFiles::path((array)$row);
                        $bytes = null;
                        if ($row->path!==null) {
                            Problem::check($row->path===$path && isset($files[$prefix.$path]),'Не найден файл чека.');
                            unset($files[$prefix.$path]);
                            $bytes = $zip->getFromName($prefix.$path,ReceiptFiles::MAX+1);
                            Problem::check(is_string($bytes),'Не удалось прочитать файл чека.');
                        }
                        $data->receiptFile((array)$row,$bytes);
                    } elseif ($table==='archive_users') {
                        $data->user((array)$row);
                    } elseif ($table==='book_sources') {
                        Problem::check(is_object($row->fields),'Повреждены сведения источника.');
                        $data->source($row->section,$row->key,(array)$row->fields);
                    } else {
                        if ($oldZone && $table==='objects' && $row->through!==null) {
                            [,$stop] = Clock::range($row->through,$row->through,$oldZone);
                            $row->through = Clock::utc($stop.' -1 second');
                        }
                        $data->add($table,(array)$row + ($partial && $table==='assets' ?
                            ['hidden'=>false,'main'=>false,'position'=>0] : []));
                    }
                    ++$rows;
                }
                Problem::check(feof($stream) && $rows===($meta['files'][$name]['rows']??null)
                    && hash_final($hash)===($meta['files'][$name]['sha256']??null),
                    "Не совпала контрольная сумма или число строк $table.");
            } finally {
                fclose($stream);
            }
        }
        Problem::check(!$files, 'В архиве Drengi есть лишние файлы.');
        if ($missingDescriptions) $data->restoreDescriptions($missingDescriptions);
        return $settings;
    }

    private function counts(string $name): array
    {
        return compact('name')+$this->db->fetchAssociative(<<<'SQL'
            SELECT count(DISTINCT op) FILTER (WHERE kind<>'opening') AS operations,
                count(*) FILTER (WHERE kind<>'opening') AS entries, count(*) FILTER (WHERE kind='opening') AS openings,
                timezone(?,min(moment) FILTER (WHERE kind<>'opening'))::date AS "from",
                timezone(?,max(moment) FILTER (WHERE kind<>'opening'))::date AS "to",
                (SELECT count(*) FROM objects WHERE kind='account') AS accounts,
                (SELECT count(*) FROM objects WHERE kind='author') AS users,
                (SELECT count(*) FROM icons) AS icons,
                (SELECT count(*) FROM objects WHERE icon IS NOT NULL) AS "linkedIcons",
                (SELECT count(*) FROM history)+(SELECT count(*) FROM book_sources WHERE section IN ('changes','web_history')) AS history,
                (SELECT count(*) FROM assets) AS assets FROM entries
            SQL,[$this->zone,$this->zone]);
    }

    public static function inspect(ZipArchive $zip): array
    {
        $names = [];
        $total = 0;
        $prefix = null;
        Problem::check($zip->numFiles<=8192,'Слишком много файлов в ZIP.');
        for ($i=0;$i<$zip->numFiles;++$i) {
            $info = $zip->statIndex($i);
            $name = $info['name']??'';
            $total += $info['size']??0;
            Problem::check($name!=='' && $total<=self::MAX_DATA && $info['size']>=0 && ($info['encryption_method']??0)===0
                && !str_contains($name,'\\') && !preg_match('~(^/|(^|/)\.\.?(/|$))~',$name)
                && !isset($names[$name]), 'Проверь структуру ZIP. До 256 МиБ после распаковки, без пароля и повторных имён.');
            if (str_ends_with($name,'/') || str_starts_with($name,'__MACOSX/') || basename($name)==='.DS_Store') continue;
            $names[$name] = true;
            if (basename($name)==='manifest.json' && substr_count($name,'/')<=1) {
                Problem::check($prefix===null && $info['size']<=524288, 'Нужен один манифест бюджета.');
                $prefix = substr($name,0,-strlen('manifest.json'));
            }
        }
        return [$names,$prefix];
    }

    /** Validate in transaction-local tables, without modifying the selected budget. */
    public function stage(ZipArchive $zip, string $sourceZone, bool $convert=false, bool $undo=false,
                          bool $operations=false, string $tagMode='link'): array
    {
        [$names,$prefix] = self::inspect($zip);
        $data = new BookData($this->db,$undo);
        $data->tagMode=$tagMode;
        $settings = [];
        $warnings = [];
        $replacementWarnings = [];
        $native = $legacy = $partial = false;
        if ($prefix!==null) {
            $meta = json_decode($zip->getFromName($prefix.'manifest.json'),true,32,JSON_THROW_ON_ERROR);
            $type = $meta['format']??null;
            $partial = in_array($type,[self::TRANSACTIONS,self::TRANSACTIONS_URLS],true) || ($type===self::FORMAT &&
                count($meta['files']??[])===count(self::TRANSACTION_SECTIONS));
            if ($partial && !$operations) {
                throw new Problem('Этот файл содержит только операции. Выбери «Добавить операции».',422,['transactionsOnly'=>true]);
            }
            if ($partial || in_array($meta['format']??null,[self::URLS,self::LINKS,self::MARKS,self::RECEIPTS,self::FORMAT,'drengi-book/2','drengi-book/1'],true)) {
                Problem::check(!$convert,'Этот файл уже в формате Drengi.');
                Problem::check($tagMode==='link','В архиве Drengi связи тегов уже сохранены.');
                $legacy = $meta['format']==='drengi-book/1';
                $format = $partial ? 'Операции Drengi' : ($undo ? 'Предыдущая копия' : 'Архив Drengi');
                $settings = self::native($zip,$prefix,$meta,$data,$names,$partial);
                if (!$undo && $this->db->fetchOne('SELECT 1 FROM pg_temp.receipt_files WHERE payload IS NULL')) {
                    $warnings[] = 'Часть оригиналов чеков хранится отдельно. После переноса загрузи архивы вложений.';
                }
                if ($legacy) $replacementWarnings[] = 'Архив первой версии. Название бюджета и настройки участников останутся местными.';
                $native = true;
            } else {
                $format = 'Расширенный снимок';
                $warnings = DrebedengiSnapshot::read($zip,$prefix,$data,$sourceZone,$operations);
            }
        } else {
            if (!$operations && array_filter(array_keys($names),static fn($name)=>preg_match('/\.(csv|tsv|txt)$/iD',$name))
                && (count($names)>1 || !TransactionFile::backup($zip->getFromName(array_key_first($names),32)))) {
                throw new Problem('Этот архив содержит таблицы. Выбери «Добавить операции».',422,['transactionsOnly'=>true]);
            }
            Problem::check(count($names)===1,'Выбери ZIP с одним файлом резервной копии или архив с manifest.json.');
            $format = 'Резервная копия';
            $stream = $zip->getStream(array_key_first($names));
            Problem::check($stream!==false,'Не удалось прочитать бэкап.');
            try {
                $warnings = DrebedengiBackup::read($stream,$data,$sourceZone,$operations);
            } finally {
                fclose($stream);
            }
        }
        $controls = $data->check($native,$settings['fee_category']??null,$legacy,$partial);
        if (!$operations && $data->notes?->warning) $warnings[]=$data->notes->warning;
        if (array_key_exists('exception_tags',$settings)) CatalogTree::exceptionTags($this->db,$settings['exception_tags']);
        return [$data,$settings,$format,$native,$legacy,$warnings,$replacementWarnings,$controls,$meta['origin']??null];
    }

    // Reuse the replacement check at creation. A missing or changed stamp never suggests filling this book.
    public static function replacementState(Connection $db): array
    {
        $current = $db->fetchAssociative(<<<'SQL'
            SELECT book,name,generation,archive_id,default_timezone,first_operation_at,fee_category,exception_tags,
                (SELECT md5(string_agg(id::text||revision::text,'' ORDER BY id)) FROM public.receipts WHERE book=b.book) AS receipts,
                (SELECT json_agg(id ORDER BY id) FROM public.debt_links WHERE book=b.book AND (expires IS NULL OR expires>now())) AS debt_links,
                (SELECT count(*) FROM public.debt_marks WHERE book=b.book) AS debt_marks,
                (SELECT timezone FROM public.book_members WHERE member=current_setting('drengi.member') AND book=b.book) AS viewer_timezone,
                (SELECT json_agg(p ORDER BY id) FROM public.book_people p WHERE linked) AS linked,
                (SELECT json_agg(id ORDER BY id) FROM public.book_invitations WHERE book=b.book AND expires>now()) AS pending,
                (SELECT json_agg(id ORDER BY id) FROM public.book_key_ids) AS keys,
                (SELECT json_agg(u ORDER BY id) FROM public.archive_users u) AS people,
                (SELECT id FROM public.telegram_access WHERE book=b.book AND member=current_setting('drengi.member')) AS telegram,
                EXISTS(SELECT FROM public.entries WHERE book=b.book) AS entries,
                (SELECT coalesce(max(version),0) FROM public.history WHERE book=b.book) AS revision
            FROM public.books b WHERE book=current_setting('drengi.book')
            SQL);
        $current['stamp'] = hash('sha256',json_encode($current,JSON_THROW_ON_ERROR));
        return $current;
    }

    // Both calls validate the same bytes. Only a confirmed request can reach the swap.
    public function import(?UploadedFile $file, array $p, string $session, bool $convert=false): array|string
    {
        Problem::check(!$convert || (!array_key_exists('confirm',$p) && !array_key_exists('undo',$p)),
            'При конвертации нельзя менять бюджет.');
        $undo = ($p['undo']??null)==='1';
        $applied = array_key_exists('confirm',$p);
        $new = ($p['destination']??null)==='new';
        Problem::check((!array_key_exists('destination',$p) || ($new && $applied && !$undo))
            && (!array_key_exists('selfAuthor',$p) || ($applied && !$undo && is_string($p['selfAuthor']))),
            'Проверь место импорта и выбранный профиль.');
        Problem::check($undo ? !$file : $file && $file->isValid() && $file->getSize()<=self::MAX_ZIP,
            'Выбери один файл .drengi или ZIP размером до 64 МиБ.');
        $path = null;
        try {
            if ($undo) {
                $copy = $this->db->fetchOne("SELECT encode(archive,'base64') FROM book_copies");
                Problem::check((bool)$copy,'Копия не найдена.',409);
                $path = tempnam(sys_get_temp_dir(),'drengi-');
                Problem::check($path && file_put_contents($path,base64_decode($copy,true))>0,'Ошибка чтения копии.',500);
                unset($copy);
            } else {
                $path = $file->getPathname();
            }
            $zip = new ZipArchive();
            Problem::check($zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,'Не удалось открыть ZIP.');
            $current = self::replacementState($this->db);
            $starter = !$undo && $current['stamp']===$this->db->fetchOne("SELECT preferences->>'starter' FROM book_members WHERE member=current_setting('drengi.member')");
            $sourceZone = Clock::zone($p['sourceZone']??$this->zone)->getName();
            $tagMode=TagNotes::mode($p['tagMode']??'link');
            $digest = hash_file('sha256',$path);
            $confirm = hash_hmac('sha256',json_encode([$current['stamp'],$starter,$undo,$this->zone,$sourceZone,$tagMode,$digest],JSON_THROW_ON_ERROR),$session);
            // This new book ID can be used once. Its token cannot authorize replacement.
            $id = $new && is_string($p['confirm']) ? substr($p['confirm'],0,25) : 'b'.bin2hex(random_bytes(12));
            $canCreate = !$undo && InstallationRights::canCreateBook($this->db);
            Problem::check(!$new || $canCreate,InstallationRights::DENIED,403);
            $createConfirm = !$canCreate ? null : $id.hash_hmac('sha256',json_encode(['new',$id,$current['book'],
                $current['generation'],$current['viewer_timezone'],$this->zone,$sourceZone,$tagMode,$digest],JSON_THROW_ON_ERROR),$session);
            Problem::check(!$applied || (is_string($p['confirm']) && preg_match('/^b[a-f0-9]{24}$/D',$id)
                && hash_equals($new ? $createConfirm : $confirm,$p['confirm'])),
                'Изменился файл или бюджет. Проверь архив заново.',409);
            $before = $this->counts($current['name']);
            $createError = $replaceError = $createdBook = null;
            [$data,$settings,$format,$native,$legacy,$warnings,$replacementWarnings,$controls,$origin] =
                $this->stage($zip,$sourceZone,$convert,$undo,tagMode:$tagMode);
            $zip->close();
            $after = $this->counts($legacy ? $current['name'] : ($settings['name']??'Импортированный бюджет'));
            if ($controls) $warnings[] = "Сверены контрольные остатки · $controls.";
            if (!$native) {
                $settings = ['name'=>$after['name'],'default_timezone'=>null,'imported_through'=>$this->db->fetchOne(
                    "SELECT max(wall)::date FROM entries WHERE kind<>'opening'"),
                    'movements'=>$after['entries'],'controls'=>$controls,'fee_category'=>null];
                if ($convert) return $this->pack($settings,true);
                $replacementWarnings[] = 'Сверки счетов, история правок и ручные курсы текущего бюджета останутся в предыдущей копии.';
            }
            $historical = $data->historicalOwner();
            $same = $undo || ($native && $origin===$current['archive_id']);
            $authors = $undo ? [] : $data->authors($historical,$same);
            $policy = ResourcePolicy::installed();
            if ($policy && $canCreate && (!$applied || $new)) {
                try {
                    $policy->checkArchive($this->db,$after['operations'],true,false);
                } catch (Problem $e) {
                    if ($applied) throw $e;
                    $createError = $e->getMessage();
                }
            }
            try {
                $replacementWarnings = array_merge($replacementWarnings,$data->profileWarnings($same));
                if (!$new) $policy?->checkArchive($this->db,$after['operations'],false,$undo);
            } catch (Problem $e) {
                if ($applied && !$new) throw $e;
                $replaceError = $e->getMessage();
            }
            if ($current['pending']!==null) {
                $replacementWarnings[] = 'После замены старые ссылки-приглашения перестанут работать. Чтобы пригласить людей к новым данным, создай новые ссылки.';
            }
            if ($current['debt_links']!==null) {
                $replacementWarnings[] = 'После замены прервутся взаиморасчёты. Связать долговые счета заново можно в настройках каждого счёта.';
            }
            if ($current['keys']!==null) {
                $replacementWarnings[] = 'Все API-ключи этого бюджета будут отозваны. Для интеграций понадобятся новые ключи.';
            }
            $canConvert = !$native;
            if ($applied) {
                $budgets = new Budgets($this->db);
                if (isset($p['selfAuthor'])) {
                    $self = array_column($authors,null,'id')[$p['selfAuthor']]??null;
                    Problem::check($self && ($new || $self['canReplace']),'Выбери свободный профиль из файла.');
                }
                if ($new) {
                    $createdBook = $id;
                    $budgets->createFromArchive($id,$p,$historical);
                    $data->install($settings,$native);
                } else {
                    $map = $data->separateGhosts($same,$historical);
                    if (isset($self)) $self['id'] = $map[$self['id']]??$self['id'];
                    $data->replace($this->export(originals:false),$settings,$native,$undo);
                }
                $policy?->operations($this->db,$after['operations'],replace:true);
                if (isset($self)) {
                    $viewer = $budgets->viewer([]);
                    // A saved profile can include earlier imports. Keep those links direct.
                    $profiles = $this->db->fetchAllAssociative('SELECT id,name,assigned_to FROM public.objects
                        WHERE assigned_to=? OR id=? ORDER BY assigned_to NULLS LAST,id',[$self['id'],$self['id']]);
                    foreach ($profiles as $profile) {
                        $budgets->assignAuthor(['target'=>$profile['id'],'memberId'=>$viewer['member'],
                            'previous'=>$profile+['memberName'=>$viewer['name']]],$viewer);
                    }
                }
                // Reject a book that would make the next export (including undo) impossible before commit.
                $this->export(originals:false);
                if (!$undo) Installation::recordActivity($this->db,operations:$after['operations']>0,import:true);
            }
            return compact('format','before','after','starter','warnings','replacementWarnings','replaceError','authors',
                'confirm','createConfirm','createError','createdBook','applied','canConvert','tagMode')
                +['mentioned'=>array_values($data->notes->mentioned??[]),'newTags'=>$data->newTags];
        } catch (\Doctrine\DBAL\Exception\DriverException $e) {
            if (in_array(substr($e->getSQLState()??'',0,2), ['22','23'],true)) {
                throw new Problem('В архиве есть дубликаты, неверные значения или нарушенные связи.');
            }
            throw $e;
        } finally {
            if ($undo && $path && is_file($path)) unlink($path);
        }
    }
}
