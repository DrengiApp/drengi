<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // ISO 4217 lists 1 and 3 (SIX, 2026-09-17). An unquoted currency is still usable.
        $this->addSql(<<<'SQL'
            CREATE TABLE instruments (
                id text PRIMARY KEY, code text NOT NULL, kind text NOT NULL, name text NOT NULL,
                scale smallint NOT NULL, series text, divisor numeric NOT NULL DEFAULT 1 CHECK(divisor>0),
                legacy text UNIQUE, since date, archived boolean NOT NULL DEFAULT false, bank text
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO instruments(id,code,kind,name,scale,series,legacy,archived)
            SELECT 'iso:'||code,code,
              CASE WHEN code IN ('XAU','XAG','XPT','XPD') THEN 'metal' ELSE 'fiat' END,code,
              CASE WHEN code IN ('XAU','XAG','XPT','XPD') THEN 8 ELSE digits END,
              CASE WHEN quoted THEN CASE WHEN code='MTL' THEN 'ISO-MTL' ELSE code END END,
              CASE WHEN code<>'MTL' THEN code END,archived
            FROM (VALUES
              (2,true,true,'ADP AFA ANG ATS AZM BEF BGL BGN BRR BYB BYR CSD CUC CYP DEM ECS EEK ESP FIM FRF GHC GRD HRK IEP ITL LTL LUF LVL MGF MRO MTL MZM NLG PLZ PTE ROL RUR SDD SIT SKK SLL SRG STD TJR TMM TRL UAK VEB VEF XEU YUM YUN ZMK ZRN ZWD ZWL ZWN ZWR'),
              (2,false,true,'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CNY COP CRC CUP CVE CZK DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GTQ GYD HKD HNL HTG HUF IDR ILS INR IRR JMD KES KGS KHR KPW KYD KZT LAK LBP LKR LRD LSL MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD PAB PEN PGK PHP PKR PLN QAR RON RSD RUB SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TOP TRY TTD TWD TZS UAH USD UYU UZS VES WST XAG XAU XCD XCG XDR XPD XPT YER ZAR ZMW ZWG'),
              (2,true,false,'ALK AOK AON AOR ARA ARP ARY AYM BAD BEC BEL BGJ BGK BOP BRB BRC BRE BRN BUK CHC CSJ CSK DDM ECV ESA ESB GEK GHP GNE GNS GQE GWE GWP HRD ILP ILR ISJ LAJ LSM LTT LUC LUL LVR MLF MTP MVQ MXP MZE NIC PEH PEI PES RHD ROK SDP SUR TPE UGS UGW USS UYN UYP VNC XFO XFU XRE YDD YUD ZAL ZRZ ZWC'),
              (3,false,true,'BHD IQD JOD KWD LYD OMR TND'),
              (0,false,true,'BIF CLP DJF GNF ISK JPY KMF KRW PYG RWF UGX VND VUV XAF XOF XPF'),
              (2,false,false,'BOV CHE CHW COU MXV USN VED XAD XBA XBB XBC XBD XSU XUA'),
              (4,false,false,'CLF UYW'),
              (0,false,false,'UYI')
            ) AS iso(digits,archived,quoted,codes)
            CROSS JOIN LATERAL unnest(string_to_array(codes,' ')) AS code
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO instruments(id,code,kind,name,scale,series,divisor,legacy,since) VALUES
              ('native:bitcoin','BTC','native','Bitcoin',8,'BTC',1,'BTC',null),
              ('native:stellar','XLM','native','Stellar',7,'XLM',1,'XLM',null),
              ('native:ton','GRAM','native','TON · Gram',9,'TON',1,'TON',null),
              ('native:ethereum','ETH','native','Ethereum',18,'ETH',1,'ETH',null),
              ('native:solana','SOL','native','Solana',9,'SOL',1,'SOL',null),
              ('native:xrpl','XRP','native','XRP Ledger',6,'XRP',1,'XRP',null),
              ('native:bsc','BNB','native','BNB Smart Chain',18,'BNB',1,'BNB',null),
              ('native:polkadot','DOT','native','Polkadot',10,'DOT',1,'DOT',null),
              ('native:tron','TRX','native','Tron',6,'TRX',1,'TRX',null),
              ('token:usdc','USDC','token','USDC · без сети',6,'USDC',1,'USDC',null),
              ('token:usdt','USDT','token','USDT · без сети',6,'USDT',1,'USDT',null),
              ('ethereum:0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48','USDC','token','USDC · Ethereum',6,'USDC',1,null,null),
              ('ethereum:0xdac17f958d2ee523a2206206994597c13d831ec7','USDT','token','USDT · Ethereum',6,'USDT',1,null,null),
              ('tron:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','USDT','token','USDT · Tron',6,'USDT',1,null,null),
              ('stellar:EURMTL:GACKTN5DAZGWXRWB2WLM6OPBDHAMT6SJNGLJZPQMEZBUR4JUGBX2UK7V','EURMTL','token','EURMTL · MTL Fund',7,'EUR',1,'EURMTL','2021-06-01'),
              ('stellar:AUMTL:GACKTN5DAZGWXRWB2WLM6OPBDHAMT6SJNGLJZPQMEZBUR4JUGBX2UK7V','AUMTL','token','AUMTL · MTL Fund · 1 г золота',7,'XAU',31.1034768,null,'2021-11-29'),
              ('stellar:MTL:GACKTN5DAZGWXRWB2WLM6OPBDHAMT6SJNGLJZPQMEZBUR4JUGBX2UK7V','MTL','token','MTL · MTL Fund',7,'MTL',1,'MTL',null),
              ('webmoney:WMG','WMG','unit','WebMoney · 1 г золота',2,'XAU',31.1034768,'WMG',null)
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE instruments SET bank=CASE code WHEN 'RUB' THEN 'CBR' WHEN 'UAH' THEN 'NBU' ELSE 'ECB' END
            WHERE kind='fiat' AND code=ANY(string_to_array(
                'RUB UAH AUD BRL CAD CHF CNY CZK DKK GBP HKD HUF IDR ILS INR ISK JPY KRW MXN MYR NOK NZD PHP PLN RON SEK SGD THB TRY USD ZAR',' '))
            SQL);
        $this->addSql('ALTER TABLE assets ADD COLUMN instrument text REFERENCES instruments');
        $this->addSql(<<<'SQL'
            UPDATE assets a SET instrument=i.id FROM instruments i
            WHERE (i.legacy=a.code OR (a.code='GRAM' AND i.id='native:ton')) AND a.crypto=(i.kind IN ('native','token'))
            SQL);
        $this->addSql('GRANT SELECT ON instruments TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE rate_rules (
                book text NOT NULL, asset text NOT NULL, day date NOT NULL,
                method text NOT NULL CHECK(method IN ('market','bank','manual','peg','none')),
                anchor text, factor numeric(38,18),
                CHECK(CASE WHEN method='peg' THEN anchor IS NOT NULL AND anchor<>asset AND factor IS NOT NULL AND factor>0
                           ELSE anchor IS NULL AND factor IS NULL END),
                PRIMARY KEY(book,asset,day),
                FOREIGN KEY (book,asset) REFERENCES assets(book,id),
                FOREIGN KEY (book,anchor) REFERENCES assets(book,id)
            )
            SQL);
        $this->addSql('ALTER TABLE rate_rules ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE rate_rules FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY book_scope ON rate_rules USING(book=current_setting('drengi.book',true))
            SQL);
        $this->addSql('GRANT SELECT,INSERT,UPDATE,DELETE ON rate_rules TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE INDEX exchange_price ON entries(book,asset,wall) WHERE kind IN ('exchange','transfer')
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE live_rates (
                code text PRIMARY KEY, observed timestamptz NOT NULL, n numeric(50,24) NOT NULL CHECK(n>0),
                d numeric(50,24) NOT NULL CHECK(d>0), source text NOT NULL
            )
            SQL);
        $this->addSql('ALTER TABLE market_rates ADD COLUMN received timestamptz');
        $this->addSql('CREATE TABLE rate_corrections (LIKE market_rates, replaced timestamptz NOT NULL DEFAULT now())');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION keep_rate() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO rate_corrections(code,day,n,d,source,received)
                VALUES(OLD.code,OLD.day,OLD.n,OLD.d,OLD.source,OLD.received);
                RETURN NEW;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER previous_rate BEFORE UPDATE ON market_rates FOR EACH ROW
              WHEN ((OLD.n,OLD.d,OLD.source) IS DISTINCT FROM (NEW.n,NEW.d,NEW.source)) EXECUTE FUNCTION keep_rate()
            SQL);
        $this->addSql('CREATE TABLE rate_sync (code text PRIMARY KEY, checked timestamptz NOT NULL)');
        $this->addSql('CREATE TABLE rate_version (id boolean PRIMARY KEY CHECK(id), revision bigint NOT NULL)');
        $this->addSql('INSERT INTO rate_version VALUES(true,0)');
        $this->addSql('GRANT SELECT ON live_rates,rate_version TO "www-data"');
        $this->addSql(<<<'SQL'
            -- Peer authentication. The downloader can see public series, never the books requesting them.
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='nobody') THEN
                    CREATE ROLE nobody LOGIN;
                END IF;
                EXECUTE format('GRANT CONNECT ON DATABASE %I TO nobody',current_database());
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW rate_plan WITH (security_barrier=true) AS
              WITH requested AS (
                SELECT i.series,i.kind,i.bank,a.auto_rate,a.id,a.book,
                  coalesce(r.method,CASE WHEN a.auto_rate THEN 'market' ELSE 'manual' END) AS method
                FROM assets a JOIN instruments i ON i.id=a.instrument JOIN books b ON b.book=a.book
                LEFT JOIN LATERAL (SELECT method FROM rate_rules
                  WHERE book=a.book AND asset=a.id AND day<=timezone(b.timezone,now())::date ORDER BY day DESC LIMIT 1) r ON true
                WHERE i.series<>'EUR'
              )
              SELECT series,CASE WHEN series='MTL' THEN 'stellar'
                     WHEN kind IN ('native','token') AND series<>'XAU' THEN 'crypto' ELSE 'fiat' END AS source
              FROM requested a WHERE method='market' OR (
                NOT EXISTS (SELECT FROM rate_sync s WHERE s.code=a.series) AND
                (a.auto_rate OR EXISTS (SELECT FROM rate_rules r WHERE r.book=a.book AND r.asset=a.id AND r.method='market')))
              UNION
              SELECT bank||':'||series,'fiat' FROM requested a WHERE method='bank' OR (
                NOT EXISTS (SELECT FROM rate_sync s WHERE s.code=a.bank||':'||a.series)
                AND EXISTS (SELECT FROM rate_rules r WHERE r.book=a.book AND r.asset=a.id AND r.method='bank'))
            SQL);
        $this->addSql('GRANT USAGE ON SCHEMA public TO nobody');
        $this->addSql('GRANT SELECT ON rate_plan,market_rates,live_rates,rate_sync,rate_version TO nobody');
        $this->addSql('GRANT INSERT,UPDATE ON market_rates,live_rates,rate_sync TO nobody');
        $this->addSql('GRANT INSERT ON rate_corrections TO nobody');
        $this->addSql('GRANT UPDATE(revision) ON rate_version TO nobody');
        $this->addSql('ALTER TABLE live_rates ENABLE ROW LEVEL SECURITY');
        $this->addSql('CREATE POLICY public_live ON live_rates FOR SELECT USING(true)');
        $this->addSql(<<<'SQL'
            CREATE POLICY update_live ON live_rates FOR ALL TO nobody
              USING (source IN ('fiat','crypto','stellar'))
              WITH CHECK (source IN ('fiat','crypto','stellar') AND code NOT IN ('EUR','EURMTL','WMG','BGN'))
            SQL);
        $this->addSql('ALTER TABLE market_rates ENABLE ROW LEVEL SECURITY');
        $this->addSql('CREATE POLICY public_prices ON market_rates FOR SELECT USING(true)');
        $this->addSql(<<<'SQL'
            CREATE POLICY update_prices ON market_rates FOR ALL TO nobody
              USING (source IN ('fiat','crypto','stellar'))
              WITH CHECK (source IN ('fiat','crypto','stellar') AND code NOT IN ('EUR','EURMTL','WMG'))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}
