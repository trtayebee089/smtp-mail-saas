<?php

namespace Tests\Feature;

use App\Providers\Mail\DovecotSqlAdapter;
use App\Providers\Mail\MaildosoAdapter;
use App\Providers\Mail\ManualAdapter;
use App\Providers\Mail\NotSupportedError;
use App\Providers\Mail\ProviderError;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * The provider adapters on their own. Port of apps/api/test/adapters.test.ts.
 * Maildoso runs against a faked HTTP API. The own mail server runs against real scratch databases that hold the
 * mail server schema of docs/mailserver, once on PostgreSQL and once on MySQL (the adapter supports both). They are
 * databases of their own, so the Node tests, the dev data and other test runs are never disturbed.
 */
class ProviderAdaptersTest extends TestCase
{
    private const PAT = 'mdo_pat_0123456789abcdef';

    /** @return array<string, mixed> */
    private static function row(array $over = []): array
    {
        return [
            'id' => 'p1', 'org_id' => 'o1', 'name' => 'P', 'kind' => 'manual', 'config' => [], 'secret_credential_id' => 'cred-1',
            'smtp_host' => 'smtp.mail.example', 'smtp_port' => 587, 'smtp_security' => 'starttls', 'imap_host' => 'imap.mail.example', 'imap_port' => 993,
            ...$over,
        ];
    }

    private static function maildoso(array $config = ['baseUrl' => 'https://api.maildoso.test', 'allowCreate' => false], ?string $cred = 'cred-1'): MaildosoAdapter
    {
        return new MaildosoAdapter(self::row(['kind' => 'maildoso', 'config' => $config, 'secret_credential_id' => $cred]), fn () => self::PAT);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_manual_adapter_never_creates_or_lists(): void
    {
        $a = new ManualAdapter;
        $this->assertFalse($a->capabilities()['createMailbox']);
        $this->assertNull($a->lookupMailbox('a@b.example'));
        $this->assertTrue($a->healthCheck()['ok']);
        foreach ([fn () => $a->createMailbox(['email' => 'a@b.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'x']), fn () => $a->listMailboxes(), fn () => $a->listDomains()] as $call) {
            try {
                $call();
                $this->fail('Expected NotSupportedError');
            } catch (NotSupportedError $e) {
                $this->assertTrue($e->permanent);
            }
        }
    }

    public function test_maildoso_accounts_are_mapped_like_before(): void
    {
        $this->assertSame([
            'externalId' => '42', 'email' => 'ana@brand.example', 'state' => 'active', 'rawStatus' => 'Active', 'username' => 'Ana@Brand.example',
            'domainExternalId' => '7', 'firstName' => 'Ana', 'lastName' => null,
            'smtp' => ['host' => 'smtp.maildoso.test', 'port' => 465, 'security' => 'ssl', 'securityInferred' => true],
            'imap' => ['host' => 'imap.maildoso.test', 'port' => 993],
            'password' => 'From-Provider-1',
        ], MaildosoAdapter::mapAccount([
            'id' => 42, 'email_account' => 'Ana@Brand.example', 'status' => 'Active', 'domain_id' => 7, 'first_name' => ' Ana ', 'last_name' => '  ',
            'smtp' => ['smtp_host' => 'smtp.maildoso.test', 'port' => 465], 'imap' => ['imap_host' => 'imap.maildoso.test', 'port' => 993],
            'password' => 'From-Provider-1',
        ]));
        $state = fn (?string $s) => MaildosoAdapter::mapAccount(['id' => 1, 'email_account' => 'a@b.example', 'status' => $s])['state'];
        $this->assertSame(['pending', 'pending', 'failed', 'inactive', 'unknown'], array_map($state, ['setup_awaiting', 'setup_processing', 'failed', 'suspended', null]));
        $this->assertSame('starttls', MaildosoAdapter::mapAccount(['id' => 1, 'email_account' => 'a@b.example', 'smtp' => ['smtp_host' => 'h', 'port' => 587]])['smtp']['security']);
    }

    public function test_maildoso_lists_every_page_and_all_domains(): void
    {
        $account = fn (int $i) => ['id' => $i, 'email_account' => "u$i@brand.example", 'status' => 'active', 'smtp' => ['smtp_host' => 'smtp.maildoso.test', 'port' => 587]];
        Http::fake(function (HttpRequest $r) use ($account) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (str_contains($r->url(), '/v1/user/domains')) {
                return Http::response([['id' => 9, 'domain_name' => 'Brand.Example', 'domain_status' => 'active', 'accounts_limit' => 10, 'linked_accounts' => 3]]);
            }
            $offset = (int) $q['offset'];
            $items = array_map($account, range($offset + 1, min($offset + 500, 620)));

            return Http::response(['items' => $offset >= 620 ? [] : $items, 'meta' => ['total' => 620]]);
        });
        $a = self::maildoso();
        $boxes = $a->listMailboxes();
        $this->assertCount(620, $boxes);
        $this->assertSame('u620@brand.example', $boxes[619]['email']);
        Http::assertSentCount(2);
        $this->assertSame([['externalId' => '9', 'name' => 'brand.example', 'rawStatus' => 'active', 'accountsLimit' => 10, 'linkedAccounts' => 3]], $a->listDomains());
    }

    public function test_maildoso_creation_is_refused_unless_explicitly_allowed_and_adopts_existing_accounts(): void
    {
        // One fake for the whole test: Laravel answers from the first fake registered, so later ones would be ignored.
        Http::fake(['*accounts-lookup*' => Http::response(['items' => [['id' => 5, 'email_account' => 'new@brand.example', 'status' => 'active', 'password' => 'Existing-Pw-1']]])]);
        $req = ['email' => 'new@brand.example', 'firstName' => 'New', 'lastName' => 'Box', 'password' => 'Generated-Pw-123'];
        try {
            self::maildoso()->createMailbox($req);
            $this->fail('Creation must be refused while allowCreate is false');
        } catch (NotSupportedError $e) {
            $this->assertStringContainsString('allowCreate=false', $e->getMessage());
        }
        Http::assertNothingSent();                                 // paid quota is never touched

        // Allowed, and the account already exists: adopted, nothing is created.
        $allowed = self::maildoso(['baseUrl' => 'https://api.maildoso.test', 'allowCreate' => true]);
        $this->assertSame('Existing-Pw-1', $allowed->createMailbox($req)['password']);
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST');
    }

    public function test_maildoso_creates_when_allowed_and_the_account_is_new(): void
    {
        Http::fake([
            '*accounts-lookup*' => Http::response(['items' => []]),
            '*/v1/user/accounts' => Http::response(['results' => [['id' => 77, 'email_account' => 'new@brand.example', 'status' => 'setup_awaiting']], 'task_id' => 't1'], 202),
        ]);
        $req = ['email' => 'new@brand.example', 'firstName' => 'New', 'lastName' => 'Box', 'password' => 'Generated-Pw-123'];
        $res = self::maildoso(['baseUrl' => 'https://api.maildoso.test', 'allowCreate' => true])->createMailbox($req);
        $this->assertSame(['77', 'pending', 'Generated-Pw-123'], [$res['externalId'], $res['state'], $res['password']]);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->data() === [['email_account' => 'new@brand.example', 'first_name' => 'New', 'last_name' => 'Box', 'password' => 'Generated-Pw-123']]);
    }

    public function test_maildoso_errors_say_whether_a_retry_can_help(): void
    {
        $a = self::maildoso();
        $status = 200;
        Http::fake(function () use (&$status) {
            return Http::response(['detail' => 'nope'], $status);
        });
        foreach ([[400, true], [401, true], [404, true], [408, false], [429, false], [500, false], [503, false]] as [$status, $permanent]) {
            try {
                $a->lookupMailbox('a@brand.example');
                $this->fail("HTTP $status must raise");
            } catch (ProviderError $e) {
                $this->assertSame($permanent, $e->permanent, "HTTP $status");
                $this->assertSame($status, $e->httpStatus);
                $this->assertStringNotContainsString(self::PAT, $e->getMessage());
            }
        }
        $this->assertSame('Base URL not configured', self::maildoso([])->healthCheck()['message']);
        $this->assertSame('API token not configured', self::maildoso(['baseUrl' => 'https://api.maildoso.test'], null)->healthCheck()['message']);
    }

    // ---- Own mail server (Postfix + Dovecot) against a real mail-server schema, on PostgreSQL and on MySQL ----

    /** @return array<string, array{string}> */
    public static function engines(): array
    {
        return ['postgres' => ['pgsql'], 'mysql' => ['mysql']];
    }

    /** A tag of this test run's own, so two runs at the same time (MI_TEST_DB) never share a scratch database. */
    private static function runTag(): string
    {
        return preg_match('/_(w\d+)_test$/', (string) getenv('MI_TEST_DB'), $m) ? $m[1] : '';
    }

    /** The scratch database URL for an engine. Only names made for tests are ever accepted. */
    private function mailDbUrl(string $engine): string
    {
        $tag = self::runTag();
        if ($engine === 'mysql') {
            // root: the scratch database is created and dropped by this test (password from docker-compose.yml, dev only).
            $url = (string) env('LARAVEL_MAILSERVER_TEST_MYSQL_URL', 'mysql://root:mailinfra_root_dev@mysql:3306/mailserver_scratch_'.($tag ?: 'test'));
            $ok = preg_match('~/mailserver_scratch_[a-z0-9]+$~', $url);
        } else {
            $url = (string) env('LARAVEL_MAILSERVER_TEST_DB_URL', 'postgres://mailinfra:mailinfra_dev@postgres:5432/mailserver_laravel'.($tag ? "_$tag" : '').'_test');
            $ok = preg_match('~/mailserver_[a-z0-9_]+_test$~', $url);
        }
        if (! $ok) {
            $this->fail("Refusing to drop mail tables in a database that is not a test scratch database: $engine");
        }

        return $url;
    }

    /** @return array{string, PDO} the URL for the adapter and a direct connection, on a freshly loaded schema */
    private function mailDb(string $engine): array
    {
        $url = $this->mailDbUrl($engine);
        $schema = '/mailserver-docs/'.($engine === 'mysql' ? 'mailserver-schema.mysql.sql' : 'mailserver-schema.sql');
        if (! extension_loaded('pdo_'.$engine) || ! is_file($schema)) {
            $this->markTestSkipped("Needs pdo_$engine and the mail server schema (rebuild the image: npm run dev:api-laravel).");
        }
        $p = parse_url($url);
        $name = ltrim($p['path'], '/');
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
        try {
            if ($engine === 'mysql') {
                $dsn = "mysql:host={$p['host']};port=".($p['port'] ?? 3306).';charset=utf8mb4';
                $pdo = new PDO($dsn, $p['user'], $p['pass'], $opts);
                $pdo->exec("DROP DATABASE IF EXISTS `$name`");
                $pdo->exec("CREATE DATABASE `$name`");
                $pdo->exec("USE `$name`");
            } else {
                $dsn = fn (string $db) => "pgsql:host={$p['host']};port=".($p['port'] ?? 5432).";dbname=$db";
                $admin = new PDO($dsn('postgres'), $p['user'], $p['pass'], $opts);
                if (! $admin->query('SELECT 1 FROM pg_database WHERE datname = '.$admin->quote($name))->fetch()) {
                    $admin->exec('CREATE DATABASE "'.$name.'"');
                }
                $pdo = new PDO($dsn($name), $p['user'], $p['pass'], $opts);
                $pdo->exec('DROP TABLE IF EXISTS mail_send_counters; DROP TABLE IF EXISTS mail_transport_state; DROP TABLE IF EXISTS mail_aliases; DROP TABLE IF EXISTS mail_users; DROP TABLE IF EXISTS mail_domains;');
            }
        } catch (Throwable $e) {
            $this->markTestSkipped("The $engine server is not reachable from the test container: ".$e->getMessage());
        }
        // One statement at a time (the files hold no semicolon inside a statement except in comments, which are removed first).
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($schema));
        $sql = preg_replace('/\s--\s.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }

        return [$url, $pdo];
    }

    protected function tearDown(): void
    {
        // The MySQL scratch database is this test's own: remove it again. (The Postgres one is kept, as before.)
        if ($this->mysqlScratchUsed) {
            try {
                $p = parse_url($this->mailDbUrl('mysql'));
                $pdo = new PDO("mysql:host={$p['host']};port=".($p['port'] ?? 3306), $p['user'], $p['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
                $pdo->exec('DROP DATABASE IF EXISTS `'.ltrim($p['path'], '/').'`');
            } catch (Throwable) {
                // Nothing to clean when the server is not reachable.
            }
            $this->mysqlScratchUsed = false;
        }
        parent::tearDown();
    }

    private bool $mysqlScratchUsed = false;

    /** @return array{DovecotSqlAdapter, PDO, string} */
    private function dovecot(string $engine, array $over = []): array
    {
        [$url, $pdo] = $this->mailDb($engine);
        $this->mysqlScratchUsed = $this->mysqlScratchUsed || $engine === 'mysql';

        return [new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', ...$over]), fn () => $url), $pdo, $url];
    }

    #[DataProvider('engines')]
    public function test_dovecot_creates_idempotently_and_never_overwrites_an_existing_password(string $engine): void
    {
        [$a, $pdo] = $this->dovecot($engine);

        $r1 = $a->createMailbox(['email' => 'Ops@Own-Infra.example', 'firstName' => 'O', 'lastName' => 'P', 'password' => 'First-Password-1']);
        $this->assertSame(['ops@own-infra.example', 'active', 'ops@own-infra.example'], [$r1['email'], $r1['state'], $r1['username']]);
        $this->assertSame(['host' => 'smtp.mail.example', 'port' => 587, 'security' => 'starttls'], $r1['smtp']);
        $this->assertArrayNotHasKey('password', $r1);
        $a->createMailbox(['email' => 'ops@own-infra.example', 'firstName' => 'O', 'lastName' => 'P', 'password' => 'Second-Password-2']);

        $rows = $pdo->query('SELECT email, password_hash, quota_mb, daily_limit FROM mail_users')->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('/^\{BLF-CRYPT\}\$2y\$12\$/', $rows[0]['password_hash']);
        $this->assertTrue(password_verify('First-Password-1', substr($rows[0]['password_hash'], 11)));
        $this->assertFalse(password_verify('Second-Password-2', substr($rows[0]['password_hash'], 11)));
        $this->assertSame(1024, (int) $rows[0]['quota_mb']);
        $this->assertNull($rows[0]['daily_limit']);                 // no limit given: none is invented

        $health = $a->healthCheck();
        $this->assertSame([true, 'Connected to mail-server DB: 1 users, 1 domains.', ['users' => 1, 'domains' => 1]], [$health['ok'], $health['message'], $health['details']]);
        $this->assertNull($a->lookupMailbox('nobody@own-infra.example'));
        $this->assertSame('active', $a->lookupMailbox('OPS@own-infra.example')['state']);
        $pdo->exec("UPDATE mail_users SET active = false WHERE email = 'ops@own-infra.example'");
        $this->assertSame(['inactive', 'inactive'], [$a->lookupMailbox('ops@own-infra.example')['state'], $a->lookupMailbox('ops@own-infra.example')['rawStatus']]);
        $this->assertSame(['ops@own-infra.example'], array_column($a->listMailboxes(), 'email'));
        $this->assertSame([['externalId' => 'own-infra.example', 'name' => 'own-infra.example', 'rawStatus' => 'present']], $a->listDomains());
    }

    #[DataProvider('engines')]
    public function test_dovecot_writes_the_domain_sending_ip_pool_and_never_clears_it_with_an_empty_one(string $engine): void
    {
        [$a, $pdo] = $this->dovecot($engine);
        $poolSql = $engine === 'mysql' ? 'CAST(transports AS CHAR)' : 'array_to_json(transports)::text';
        $domain = function () use ($pdo, $poolSql) {
            $r = $pdo->query("SELECT transport, $poolSql AS pool FROM mail_domains WHERE domain = 'ip-bound.example'")->fetch();

            return ['transport' => $r['transport'], 'pool' => json_decode($r['pool'], true)];
        };

        $a->createMailbox(['email' => 'a@ip-bound.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Pw-aaaaaaaa-1', 'domainTransports' => ['ip2', 'ip3']]);
        $this->assertSame(['transport' => 'ip2', 'pool' => ['ip2', 'ip3']], $domain());
        $a->createMailbox(['email' => 'b@ip-bound.example', 'firstName' => 'B', 'lastName' => 'C', 'password' => 'Pw-bbbbbbbb-1', 'domainTransports' => []]);
        $this->assertSame(['transport' => 'ip2', 'pool' => ['ip2', 'ip3']], $domain());
        $a->setDomainTransports('IP-Bound.example', ['ip1']);
        $this->assertSame(['transport' => 'ip1', 'pool' => ['ip1']], $domain());
        $a->setDomainTransports('ip-bound.example', []);
        $this->assertSame(['transport' => null, 'pool' => []], $domain());

        foreach ([[['bad name'], 'Invalid transport'], [['a', 'b', 'c', 'd', 'e'], 'at most 4'], [['ip1},{x'], 'Invalid transport'], [['ip1","x'], 'Invalid transport']] as [$pool, $message]) {
            try {
                $a->setDomainTransports('ip-bound.example', $pool);
                $this->fail('Expected a refusal');
            } catch (ProviderError $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertTrue($e->permanent);
            }
        }

        $state = fn () => array_map(fn ($r) => [$r['transport'], (bool) $r['paused']], $pdo->query('SELECT transport, paused FROM mail_transport_state ORDER BY transport')->fetchAll());
        $a->setTransportPaused('ip1', true);
        $this->assertSame([['ip1', true]], $state());
        $a->setTransportPaused('ip1', false);
        $this->assertSame([['ip1', false]], $state());
    }

    #[DataProvider('engines')]
    public function test_dovecot_writes_the_daily_sending_limit_the_mail_server_enforces(string $engine): void
    {
        [$a, $pdo] = $this->dovecot($engine);
        $limit = fn (string $email) => $pdo->query('SELECT daily_limit FROM mail_users WHERE email = '.$pdo->quote($email))->fetch()['daily_limit'];

        $a->createMailbox(['email' => 'a@limits.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Pw-aaaaaaaa-1', 'dailyLimit' => 15]);
        $this->assertSame(15, (int) $limit('a@limits.example'));
        // A retry refreshes the limit it was given and leaves the password alone.
        $a->createMailbox(['email' => 'a@limits.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Other-Password-2', 'dailyLimit' => 20]);
        $this->assertSame(20, (int) $limit('a@limits.example'));
        $hash = $pdo->query("SELECT password_hash FROM mail_users WHERE email = 'a@limits.example'")->fetch()['password_hash'];
        $this->assertTrue(password_verify('Pw-aaaaaaaa-1', substr($hash, 11)));
        // A retry without a limit keeps the stored one.
        $a->createMailbox(['email' => 'a@limits.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Pw-aaaaaaaa-1']);
        $this->assertSame(20, (int) $limit('a@limits.example'));

        $a->setMailboxDailyLimit('A@Limits.example', 0);              // 0 = may not send; it is stored as 0, not as "no limit"
        $this->assertSame(0, (int) $limit('a@limits.example'));
        $this->assertNotNull($limit('a@limits.example'));
        $a->setMailboxDailyLimit('a@limits.example', null);
        $this->assertNull($limit('a@limits.example'));
        $a->setMailboxDailyLimit('a@limits.example', 2);

        $this->assertSame(['sentToday' => 0, 'dailyLimit' => 2], $a->mailboxSendingToday('a@limits.example'));
        $today = gmdate('Y-m-d');
        $pdo->exec("INSERT INTO mail_send_counters (email, day, sent) VALUES ('a@limits.example', '$today', 2), ('a@limits.example', '2001-01-01', 9)");
        $this->assertSame(['sentToday' => 2, 'dailyLimit' => 2], $a->mailboxSendingToday('A@limits.example'));
        $this->assertNull($a->mailboxSendingToday('nobody@limits.example'));

        foreach ([fn () => $a->setMailboxDailyLimit('a@limits.example', -1), fn () => $a->createMailbox(['email' => 'c@limits.example', 'firstName' => 'C', 'lastName' => 'D', 'password' => 'Pw-cccccccc-1', 'dailyLimit' => '15; DROP'])] as $call) {
            try {
                $call();
                $this->fail('Expected a refusal');
            } catch (ProviderError $e) {
                $this->assertTrue($e->permanent);
                $this->assertStringContainsString('daily sending limit', $e->getMessage());
            }
        }
        $this->assertNull($a->lookupMailbox('c@limits.example'));
    }

    #[DataProvider('engines')]
    public function test_dovecot_reports_missing_setup_and_database_trouble_without_leaking_the_url(string $engine): void
    {
        $noSecret = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', 'secret_credential_id' => null]), fn () => null);
        $this->assertSame('Mail-server database URL is not configured for this provider.', $noSecret->createBlockedReason());
        $this->assertSame(['ok' => false, 'message' => 'Mail-server database URL not configured'], $noSecret->healthCheck());
        $noSmtp = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', 'smtp_host' => null]), fn () => null);
        $this->assertSame('Provider SMTP host/port are not configured.', $noSmtp->createBlockedReason());
        $this->assertStringStartsWith('{BLF-CRYPT}$2y$12$', DovecotSqlAdapter::passwordHash('whatever-123'));

        [, , $url] = $this->dovecot($engine);
        // A table that does not exist is a permanent error; the health check turns it into "unhealthy".
        $wrongTable = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', 'config' => ['usersTable' => 'no_such_table']]), fn () => $url);
        $this->assertFalse($wrongTable->healthCheck()['ok']);
        try {
            $wrongTable->lookupMailbox('a@b.example');
            $this->fail('Expected a database error');
        } catch (ProviderError $e) {
            $this->assertTrue($e->permanent);
        }
        // A wrong password is temporary (connectivity), and the URL with its password stays out of the message.
        $badUrl = preg_replace('~^(\w+://[^:]+):[^@]*@~', '$1:Wrong-Secret-Pw@', $url);
        $this->assertStringContainsString('Wrong-Secret-Pw', $badUrl);
        $badLogin = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql']), fn () => $badUrl);
        $health = $badLogin->healthCheck();
        $this->assertFalse($health['ok']);
        $this->assertStringNotContainsString('Wrong-Secret-Pw', $health['message']);
        try {
            $badLogin->lookupMailbox('a@b.example');
            $this->fail('Expected a connection error');
        } catch (ProviderError $e) {
            $this->assertFalse($e->permanent);
        }
    }

    public function test_dovecot_refuses_a_database_url_of_another_kind(): void
    {
        foreach (['sqlite:///tmp/x.db', 'mysql://u:p@host/db;unix_socket=/x', 'not a url', 'mysql://u:p@host'] as $url) {
            $a = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql']), fn () => $url);
            try {
                $a->lookupMailbox('a@b.example');
                $this->fail("Expected a refusal for $url");
            } catch (NotSupportedError $e) {
                $this->assertStringContainsString('postgres:// or mysql://', $e->getMessage());
                $this->assertStringNotContainsString('u:p', $e->getMessage());
            }
        }
    }

    #[DataProvider('engines')]
    public function test_dovecot_forwards_a_copy_and_keeps_the_mailbox_copy(string $engine): void
    {
        [$a, $pdo] = $this->dovecot($engine);
        $alias = function (string $source) use ($pdo) {
            $r = $pdo->query('SELECT destination, active FROM mail_aliases WHERE source = '.$pdo->quote($source))->fetch();

            return $r ? [$r['destination'], (bool) $r['active']] : null;
        };
        $a->createMailbox(['email' => 'a@fwd.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Pw-aaaaaaaa-1']);

        $a->setMailboxForward('A@Fwd.example', 'Boss@Elsewhere.example');
        $this->assertSame(['a@fwd.example, boss@elsewhere.example', true], $alias('a@fwd.example'));
        $a->setMailboxForward('a@fwd.example', 'other@elsewhere.example');          // a change replaces the address
        $this->assertSame(['a@fwd.example, other@elsewhere.example', true], $alias('a@fwd.example'));
        $this->assertSame(1, (int) $pdo->query('SELECT count(*) AS n FROM mail_aliases')->fetch()['n']);
        $a->setMailboxForward('a@fwd.example', null);                               // off: the row is switched off, not deleted
        $this->assertSame(['a@fwd.example, other@elsewhere.example', false], $alias('a@fwd.example'));
        $a->setMailboxForward('a@fwd.example', null);                               // again: nothing to do
        $a->setMailboxForward('never@fwd.example', null);
        $this->assertNull($alias('never@fwd.example'));
        $a->setMailboxForward('a@fwd.example', 'boss@elsewhere.example');           // and on again
        $this->assertSame(['a@fwd.example, boss@elsewhere.example', true], $alias('a@fwd.example'));

        // An active alias somebody wrote by hand (it does not deliver to the mailbox itself) is never touched.
        $pdo->exec("INSERT INTO mail_aliases (source, destination) VALUES ('hand@fwd.example', 'someone@else.example')");
        foreach (['boss@elsewhere.example', null] as $to) {
            try {
                $a->setMailboxForward('hand@fwd.example', $to);
                $this->fail('Expected a refusal');
            } catch (ProviderError $e) {
                $this->assertTrue($e->permanent);
                $this->assertStringContainsString('its own forwarding rule', $e->getMessage());
            }
        }
        $this->assertSame(['someone@else.example', true], $alias('hand@fwd.example'));
        // Once it is switched off by hand, the address can be used.
        $pdo->exec("UPDATE mail_aliases SET active = false WHERE source = 'hand@fwd.example'");
        $a->setMailboxForward('hand@fwd.example', 'boss@elsewhere.example');
        $this->assertSame(['hand@fwd.example, boss@elsewhere.example', true], $alias('hand@fwd.example'));

        foreach (['x@y.example, z@y.example', 'x y@y.example', "x@y.example\nz", '', 'a@fwd.example'] as $bad) {
            try {
                $a->setMailboxForward('a@fwd.example', $bad);
                $this->fail("Expected a refusal for \"$bad\"");
            } catch (ProviderError $e) {
                $this->assertTrue($e->permanent);
            }
        }
        $this->assertSame(['a@fwd.example, boss@elsewhere.example', true], $alias('a@fwd.example'));
    }

    #[DataProvider('engines')]
    public function test_dovecot_reports_the_sending_history_of_many_mailboxes_in_one_query(string $engine): void
    {
        [$a, $pdo] = $this->dovecot($engine);
        $day = fn (int $ago) => gmdate('Y-m-d', time() - $ago * 86400);
        $pdo->exec("INSERT INTO mail_send_counters (email, day, sent) VALUES
            ('a@hist.example', '{$day(0)}', 4), ('a@hist.example', '{$day(2)}', 6), ('a@hist.example', '{$day(7)}', 9),
            ('b@hist.example', '{$day(1)}', 1), ('c@hist.example', '{$day(0)}', 8)");

        $this->assertSame([
            ['email' => 'a@hist.example', 'day' => $day(2), 'sent' => 6], ['email' => 'a@hist.example', 'day' => $day(0), 'sent' => 4],
            ['email' => 'b@hist.example', 'day' => $day(1), 'sent' => 1],
        ], $a->mailboxSendingHistory(['A@Hist.example', 'b@hist.example', 'nobody@hist.example'], 7));
        $this->assertSame([['email' => 'a@hist.example', 'day' => $day(0), 'sent' => 4]], $a->mailboxSendingHistory(['a@hist.example'], 1));
        $this->assertCount(3, $a->mailboxSendingHistory(['a@hist.example'], 8));
        $this->assertSame([], $a->mailboxSendingHistory([], 7));
        $this->assertSame([], $a->mailboxSendingHistory(["x' OR '1'='1"], 7));
    }
}
