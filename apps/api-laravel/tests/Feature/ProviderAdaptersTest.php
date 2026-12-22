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
use Tests\TestCase;
use Throwable;

/**
 * The provider adapters on their own. Port of apps/api/test/adapters.test.ts.
 * Maildoso runs against a faked HTTP API. The own mail server runs against a real PostgreSQL scratch database
 * that holds docs/mailserver/mailserver-schema.sql (its own database, so the Node tests are never disturbed).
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

    // ---- Own mail server (Postfix + Dovecot) against a real PostgreSQL mail-server schema ----

    private function mailDb(): array
    {
        $url = (string) env('LARAVEL_MAILSERVER_TEST_DB_URL', 'postgres://mailinfra:mailinfra_dev@postgres:5432/mailserver_laravel_test');
        if (! preg_match('/_test(\?|$)/', $url)) {
            $this->fail("Refusing to drop mail tables in non-test database: $url");
        }
        $schema = '/mailserver-docs/mailserver-schema.sql';
        if (! extension_loaded('pdo_pgsql') || ! is_file($schema)) {
            $this->markTestSkipped('Needs pdo_pgsql and the mail server schema (rebuild the image: npm run dev:api-laravel).');
        }
        $p = parse_url($url);
        $dsn = fn (string $db) => "pgsql:host={$p['host']};port=".($p['port'] ?? 5432).";dbname=$db";
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
        $name = ltrim($p['path'], '/');
        try {
            $admin = new PDO($dsn('postgres'), $p['user'], $p['pass'], $opts);
            if (! $admin->query('SELECT 1 FROM pg_database WHERE datname = '.$admin->quote($name))->fetch()) {
                $admin->exec('CREATE DATABASE "'.$name.'"');
            }
            $pdo = new PDO($dsn($name), $p['user'], $p['pass'], $opts);
        } catch (Throwable $e) {
            $this->markTestSkipped('PostgreSQL is not reachable from the test container: '.$e->getMessage());
        }
        $pdo->exec('DROP TABLE IF EXISTS mail_transport_state; DROP TABLE IF EXISTS mail_aliases; DROP TABLE IF EXISTS mail_users; DROP TABLE IF EXISTS mail_domains;');
        $pdo->exec(file_get_contents($schema));

        return [$url, $pdo];
    }

    public function test_dovecot_creates_idempotently_and_never_overwrites_an_existing_password(): void
    {
        [$url, $pdo] = $this->mailDb();
        $a = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql']), fn () => $url);

        $r1 = $a->createMailbox(['email' => 'Ops@Own-Infra.example', 'firstName' => 'O', 'lastName' => 'P', 'password' => 'First-Password-1']);
        $this->assertSame(['ops@own-infra.example', 'active', 'ops@own-infra.example'], [$r1['email'], $r1['state'], $r1['username']]);
        $this->assertSame(['host' => 'smtp.mail.example', 'port' => 587, 'security' => 'starttls'], $r1['smtp']);
        $this->assertArrayNotHasKey('password', $r1);
        $a->createMailbox(['email' => 'ops@own-infra.example', 'firstName' => 'O', 'lastName' => 'P', 'password' => 'Second-Password-2']);

        $rows = $pdo->query('SELECT email, password_hash, quota_mb FROM mail_users')->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('/^\{BLF-CRYPT\}\$2y\$12\$/', $rows[0]['password_hash']);
        $this->assertTrue(password_verify('First-Password-1', substr($rows[0]['password_hash'], 11)));
        $this->assertFalse(password_verify('Second-Password-2', substr($rows[0]['password_hash'], 11)));
        $this->assertSame(1024, (int) $rows[0]['quota_mb']);

        $health = $a->healthCheck();
        $this->assertSame([true, 'Connected to mail-server DB: 1 users, 1 domains.', ['users' => 1, 'domains' => 1]], [$health['ok'], $health['message'], $health['details']]);
        $this->assertNull($a->lookupMailbox('nobody@own-infra.example'));
        $this->assertSame('active', $a->lookupMailbox('OPS@own-infra.example')['state']);
        $this->assertSame(['ops@own-infra.example'], array_column($a->listMailboxes(), 'email'));
        $this->assertSame([['externalId' => 'own-infra.example', 'name' => 'own-infra.example', 'rawStatus' => 'present']], $a->listDomains());
    }

    public function test_dovecot_writes_the_domain_sending_ip_pool_and_never_clears_it_with_an_empty_one(): void
    {
        [$url, $pdo] = $this->mailDb();
        $a = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql']), fn () => $url);
        $domain = fn () => $pdo->query("SELECT transport, array_to_json(transports)::text AS pool FROM mail_domains WHERE domain = 'ip-bound.example'")->fetch();

        $a->createMailbox(['email' => 'a@ip-bound.example', 'firstName' => 'A', 'lastName' => 'B', 'password' => 'Pw-aaaaaaaa-1', 'domainTransports' => ['ip2', 'ip3']]);
        $this->assertSame(['transport' => 'ip2', 'pool' => '["ip2","ip3"]'], $domain());
        $a->createMailbox(['email' => 'b@ip-bound.example', 'firstName' => 'B', 'lastName' => 'C', 'password' => 'Pw-bbbbbbbb-1', 'domainTransports' => []]);
        $this->assertSame(['transport' => 'ip2', 'pool' => '["ip2","ip3"]'], $domain());
        $a->setDomainTransports('IP-Bound.example', ['ip1']);
        $this->assertSame(['transport' => 'ip1', 'pool' => '["ip1"]'], $domain());
        $a->setDomainTransports('ip-bound.example', []);
        $this->assertSame(['transport' => null, 'pool' => '[]'], $domain());

        foreach ([[['bad name'], 'Invalid transport'], [['a', 'b', 'c', 'd', 'e'], 'at most 4'], [['ip1},{x'], 'Invalid transport']] as [$pool, $message]) {
            try {
                $a->setDomainTransports('ip-bound.example', $pool);
                $this->fail('Expected a refusal');
            } catch (ProviderError $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertTrue($e->permanent);
            }
        }

        $state = fn () => $pdo->query('SELECT transport, paused FROM mail_transport_state ORDER BY transport')->fetchAll();
        $a->setTransportPaused('ip1', true);
        $this->assertSame([['transport' => 'ip1', 'paused' => true]], $state());
        $a->setTransportPaused('ip1', false);
        $this->assertSame([['transport' => 'ip1', 'paused' => false]], $state());
    }

    public function test_dovecot_reports_missing_setup_and_database_trouble_without_leaking_the_url(): void
    {
        $noSecret = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', 'secret_credential_id' => null]), fn () => null);
        $this->assertSame('Mail-server database URL is not configured for this provider.', $noSecret->createBlockedReason());
        $this->assertSame(['ok' => false, 'message' => 'Mail-server database URL not configured'], $noSecret->healthCheck());
        $noSmtp = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql', 'smtp_host' => null]), fn () => null);
        $this->assertSame('Provider SMTP host/port are not configured.', $noSmtp->createBlockedReason());
        $this->assertStringStartsWith('{BLF-CRYPT}$2y$12$', DovecotSqlAdapter::passwordHash('whatever-123'));

        [$url] = $this->mailDb();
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
        $badLogin = new DovecotSqlAdapter(self::row(['kind' => 'dovecot_sql']), fn () => str_replace(':mailinfra_dev@', ':Wrong-Secret-Pw@', $url));
        $health = $badLogin->healthCheck();
        $this->assertFalse($health['ok']);
        $this->assertStringNotContainsString('Wrong-Secret-Pw', $health['message']);
    }
}
