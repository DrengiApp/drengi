<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name:'rates',description:'Обновить публичные курсы активных инструментов.')]
final class RateCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('full',null,InputOption::VALUE_NONE,'Заново получить историю');
        $this->addOption('watch',null,InputOption::VALUE_NONE,'Обновлять котировки в фоне');
    }

    private function fetch(string $url): string
    {
        $curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FAILONERROR=>true,CURLOPT_MAXFILESIZE=>20000000,
            CURLOPT_ENCODING=>'',CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>120,CURLOPT_USERAGENT=>'Drengi/'.$this->getApplication()->getVersion()]);
        WorkerStop::interruptible($curl);
        $body=curl_exec($curl);
        if (!is_string($body) || curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) {
            throw new Problem('HTTP '.curl_getinfo($curl,CURLINFO_RESPONSE_CODE).', curl '.curl_errno($curl));
        }
        return $body;
    }

    private function csv(string $url,string $header): \Generator
    {
        $handle=fopen('php://temp','w+');
        fwrite($handle,$this->fetch($url));
        rewind($handle);
        Problem::check(trim((string)fgets($handle))===$header,'Неизвестный формат котировок.');
        $columns=substr_count($header,',')+1;
        while (($row=fgetcsv($handle,2048,escape:''))!==false) {
            Problem::check(count($row)===$columns,'Неполная строка котировок.');
            yield $row;
        }
        fclose($handle);
    }

    private function rows(string $source,array $codes,string $from,bool $spot): \Generator
    {
        $today=gmdate('Y-m-d');
        if ($source==='fiat') {
            $provider=strstr($codes[0],':',true);
            $prefix=$provider?$provider.':':'';
            $fiat=str_replace(['ISO-MTL',$prefix],['MTL',''],implode(',',$codes));
            $url="https://api.frankfurter.dev/v2/rates.csv?from=$from&base=EUR&quotes=$fiat";
            if ($provider) $url.='&providers='.$provider;
            foreach ($this->csv($url,'date,base,quote,rate') as [$date,$base,$code,$value]) {
                Problem::check($base==='EUR','Неожиданная база.');
                // Some series start with the last published rate before the requested window.
                if ($date<$from) continue;
                if ($code==='BGN' && $date>='2026-01-01') continue;
                yield [$prefix.($code==='MTL'?'ISO-MTL':$code),$date,'1',$value,$date===$today?gmdate('c'):null];
            }
        } elseif ($source==='crypto') {
            $assets=strtolower(str_replace('TON','GRAM',implode(',',$codes)));
            $metric=$spot?'ReferenceRateUSD':'PriceUSD';
            $params=$spot?'frequency=1m&limit_per_asset=1&paging_from=end':"frequency=1d&start_time=$from";
            $url="https://community-api.coinmetrics.io/v4/timeseries/asset-metrics?assets=$assets&metrics=$metric&$params&format=csv&page_size=10000";
            foreach ($this->csv($url,"asset,time,$metric") as [$coin,$stamp,$value]) {
                Problem::check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:00(\.0+)?Z$/D',$stamp)===1,'Неверное время цены.');
                $date=substr($stamp,0,10);
                if (!$spot && $date===$today) continue;
                if ($spot && (strtotime($stamp)<time()-7200 || strtotime($stamp)>time()+60)) continue;
                yield [$coin==='gram'?'TON':strtoupper($coin),$date,$value,'1',$spot?$stamp:null];
            }
        } else {
            $issuer='GACKTN5DAZGWXRWB2WLM6OPBDHAMT6SJNGLJZPQMEZBUR4JUGBX2UK7V';
            $market="https://horizon.stellar.org/trade_aggregations?base_asset_type=credit_alphanum4&base_asset_code=MTL&base_asset_issuer=$issuer".
                "&counter_asset_type=credit_alphanum12&counter_asset_code=EURMTL&counter_asset_issuer=$issuer&resolution=86400000&order=asc&limit=200";
            $end=strtotime($today.' UTC')+86400;
            for ($start=max(1609459200,strtotime($from.' UTC'));$start<$end;$start=$stop) {
                $stop=min($end,$start+200*86400);
                $data=json_decode($this->fetch($market."&start_time={$start}000&end_time={$stop}000"),true,16,JSON_THROW_ON_ERROR);
                $rows=$data['_embedded']['records']??null;
                Problem::check(is_array($rows) && count($rows)<=200,'Неизвестный формат Stellar.');
                foreach ($rows as $row) {
                    Problem::check(preg_match('/^\d{13}$/D',$row['timestamp']) && (int)$row['timestamp']%86400000===0);
                    $date=gmdate('Y-m-d',intdiv((int)$row['timestamp'],1000));
                    yield ['MTL',$date,$row['close'],'1',$date===$today?gmdate('c'):null];
                }
            }
        }
    }

    private function store(string $source,array $batch,bool $live): int
    {
        $sql="WITH incoming AS (SELECT j->>0 code,(j->>1)::date AS day,(j->>2)::numeric n,(j->>3)::numeric d,
            (j->>4)::timestamptz observed FROM jsonb_array_elements(CAST(:rows AS jsonb)) j)";
        // Keep the original USD price as numerator. Do not round the reciprocal of EUR/USD.
        $d='i.d';
        if ($source==='crypto') {
            $usd="(SELECT d FROM market_rates WHERE code='USD' AND day BETWEEN i.day-7 AND i.day ORDER BY day DESC LIMIT 1)";
            $d=$live?"coalesce((SELECT d FROM live_rates WHERE code='USD' AND observed<=now()
                AND (observed AT TIME ZONE 'UTC')::date=i.day),$usd)":$usd;
        }
        if ($live) {
            $sql.=" INSERT INTO live_rates AS m(code,observed,n,d,source)
                SELECT i.code,i.observed,i.n,$d,:source FROM incoming i
                ON CONFLICT(code) DO UPDATE SET n=excluded.n,d=excluded.d,observed=excluded.observed,source=excluded.source
                WHERE excluded.observed>=m.observed AND (m.n,m.d,m.observed)<>(excluded.n,excluded.d,excluded.observed)";
        } else {
            $sql.=" INSERT INTO market_rates AS m(code,day,n,d,source,received)
                SELECT i.code,i.day,i.n,$d,:source,now() FROM incoming i
                ON CONFLICT(code,day) DO UPDATE SET n=excluded.n,d=excluded.d,received=excluded.received
                WHERE m.source=excluded.source AND (m.n,m.d)<>(excluded.n,excluded.d)";
        }
        return $this->db->executeStatement($sql,['rows'=>json_encode($batch,JSON_THROW_ON_ERROR),'source'=>$source]);
    }

    private function load(string $source,array $codes,string $from,bool $spot,bool $preload): int
    {
        $live=$daily=$seen=[];
        foreach ($this->rows($source,$codes,$from,$spot) as $row) {
            [$code,$date,$n,$d,$stamp]=$row;
            Problem::check(in_array($code,$codes,true) && $date>=$from && $date<=gmdate('Y-m-d'),'Неожиданный инструмент или день.');
            Clock::day($date);
            foreach ([$n,$d] as $number) {
                Problem::check(is_string($number) && preg_match('/^\d{1,18}(?:\.\d{1,24})?$/D',$number) && bccomp($number,'0',24)>0,
                    'Некорректная цена.');
            }
            if ($stamp) $live[]=$row;
            else $daily[]=$row;
            $seen[$code]=true;
        }
        if (!$seen && $source!=='stellar' && ($spot || $from==='1999-01-01')) throw new Problem('Пустой ряд котировок.');
        return $this->db->transactional(function () use ($source,$daily,$live,$codes,$spot,$seen,$preload,$from) {
            $n=0;
            foreach (array_chunk($daily,2000) as $batch) $n+=$this->store($source,$batch,false);
            if ($live) $n+=$this->store($source,$live,true);
            if ($n) $this->db->executeStatement('UPDATE rate_version SET revision=revision+1');
            if (!$spot && !$preload) foreach ($codes as $code) {
                if (!isset($seen[$code]) && $source!=='stellar' && $from==='1999-01-01') continue;
                $this->db->executeStatement("INSERT INTO rate_sync VALUES(?,now())
                    ON CONFLICT(code) DO UPDATE SET checked=excluded.checked",[$code]);
            }
            return $n;
        });
    }

    private function plan(): array
    {
        $plan=$this->db->fetchAllKeyValue('SELECT series,source FROM rate_plan ORDER BY series');
        if (in_array('crypto',$plan,true)) $plan['USD']='fiat';
        return $plan;
    }

    private function update(OutputInterface $output,bool $full,bool $watch,array $plan): int
    {
        $checked=$this->db->fetchAllKeyValue('SELECT code,checked FROM rate_sync');
        $recent=$history=$coins=[];
        $yesterday=gmdate('Y-m-d',time()-86400);
        $closed=$this->db->fetchFirstColumn("SELECT code FROM market_rates WHERE day=? AND source='crypto'",[$yesterday]);
        foreach ($plan as $code=>$source) {
            $last=$full?null:($checked[$code]??null);
            if ($source==='crypto') $coins[]=$code;
            if ($last && $code==='BGN' && gmdate('Y-m-d')>='2026-01-01') continue;
            $from=$last?gmdate('Y-m-d',strtotime($last)-21*86400):'1999-01-01';
            $interval=$source==='crypto'?(in_array($code,$closed,true)?21600:900):3600;
            if ($last && $watch && time()-strtotime($last)<$interval
                && gmdate('Y-m-d',strtotime($last))===gmdate('Y-m-d')) continue;
            // Batch series with the same starting date. A full crypto history fits on one page per coin.
            $provider=strstr($code,':',true)?:'default';
            if ($from==='1999-01-01') {
                $history[$source][$provider][]=$code;
                if (!$watch) continue;
                $from=gmdate('Y-m-d',time()-21*86400);
            }
            $recent[$source][$from][$provider][]=$code;
        }
        $errors=$count=0;
        $run=function (string $source,array $codes,string $from,bool $spot=false,bool $preload=false) use ($output,&$errors,&$count,&$run) {
            if (WorkerStop::requested()) return;
            try {
                $count+=$this->load($source,$codes,$from,$spot,$preload);
            } catch (\Throwable $e) {
                if (WorkerStop::requested()) return;
                // Isolate a bad instrument without amplifying rate limits or a provider outage.
                if (count($codes)>1 && $e instanceof Problem && !preg_match('/^HTTP (?!400|404|422)/',$e->getMessage())) {
                    foreach ($codes as $code) $run($source,[$code],$from,$spot,$preload);
                    return;
                }
                $errors++;
                $message=$e instanceof Problem?$e->getMessage():$e::class.' '.$e->getCode();
                $output->writeln('<error>'.implode(',',$codes).' · '.$message.'</error>');
            }
        };
        // Quotes for a newly selected currency should be useful before decades of history arrive.
        foreach (['fiat','crypto','stellar'] as $source) {
            foreach ($recent[$source]??[] as $from=>$providers) {
                $size=$source==='crypto' && $from<gmdate('Y-m-d',time()-365*86400)?1:8;
                foreach ($providers as $provider=>$codes) foreach (array_chunk($codes,$size) as $chunk)
                    $run($source,$chunk,$from,false,isset($history[$source][$provider]));
            }
        }
        if ($watch && $coins) $run('crypto',$coins,$yesterday,true);
        foreach (['fiat','crypto','stellar'] as $source) {
            foreach ($history[$source]??[] as $codes) {
                foreach (array_chunk($codes,$source==='crypto'?1:8) as $chunk) $run($source,$chunk,'1999-01-01');
            }
        }
        if (!$watch && $coins) $run('crypto',$coins,$yesterday,true);
        if ($count || !$watch) $output->writeln("Обновлено котировок: $count");
        return $errors?Command::FAILURE:Command::SUCCESS;
    }

    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $watch=$input->getOption('watch');
        if ($watch) WorkerStop::listen();
        $full=$input->getOption('full');
        do {
            $result=Command::SUCCESS;
            $plan=$this->plan();
            if ($this->db->fetchOne("SELECT pg_try_advisory_lock(253911,42)")) {
                try {
                    $result=$this->update($output,$full,$watch,$plan);
                } finally {
                    $this->db->fetchOne("SELECT pg_advisory_unlock(253911,42)");
                }
            } elseif (!$watch) {
                $output->writeln('Загрузка уже выполняется.');
                return Command::FAILURE;
            }
            if (!$watch) return $result;
            $full=false;
            $next=time()+900;
            while (!WorkerStop::requested()) {
                sleep(60);
                if (time()>=$next || $plan!==$this->plan()) break;
            }
        } while (!WorkerStop::requested());
        return Command::SUCCESS;
    }
}
