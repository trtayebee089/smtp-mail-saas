<?php

namespace Tests\Feature;

use App\Providers\Mail\ManualAdapter;
use App\Providers\Mail\NotSupportedError;
use App\Providers\Mail\ProviderAdapter;
use App\Providers\Mail\ProviderError;
use App\Providers\Mail\Registry;
use App\Support\Passwords;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Mail servers (providers): same paths, JSON and rules as the Fastify routes. */
class ProvidersTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private const PAT = 'mdo_pat_0123456789abcdef';

    private string $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        Http::preventStrayRequests();                          // no test may reach a real provider
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
    }

    /** Signs in as a new user with this role; later requests carry its cookie and CSRF token. */
    private function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash(self::PASSWORD)]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    public function test_kinds_are_listed_for_any_signed_in_user(): void
    {
        $this->getJson('/api/provider-kinds')->assertStatus(401);
        $this->actingAsRole('viewer')->getJson('/api/provider-kinds')->assertOk()
            ->assertJsonCount(3)->assertJsonPath('0.kind', 'manual')->assertJsonPath('2.kind', 'dovecot_sql');
    }

    public function test_only_owners_change_mail_servers_and_operators_may_run_the_health_check(): void
    {
        $id = $this->actingAsRole('owner')->postJson('/api/providers', ['name' => 'Hand made', 'kind' => 'manual'])->assertOk()->json('id');

        $admin = $this->actingAsRole('admin');
        $admin->postJson('/api/providers', ['name' => 'Second', 'kind' => 'manual'])->assertStatus(403)->assertJsonPath('message', 'Requires owner role');
        $admin->patchJson("/api/providers/$id", ['name' => 'Renamed'])->assertStatus(403);
        $admin->putJson("/api/providers/$id/secret", ['secret' => 'some-long-secret'])->assertStatus(403);
        $admin->deleteJson("/api/providers/$id")->assertStatus(403);
        $admin->getJson('/api/providers')->assertOk()->assertJsonCount(1);

        $this->actingAsRole('viewer')->postJson("/api/providers/$id/health")->assertStatus(403);
        $this->actingAsRole('operator')->postJson("/api/providers/$id/health")->assertOk()->assertJsonPath('ok', true);
        $row = DB::table('providers')->where('id', $id)->first();
        $this->assertSame(1, (int) $row->last_health_ok);
        $this->assertNotNull($row->last_health_at);
        $this->assertStringContainsString('Manual provider', $row->last_health_message);
    }

    public function test_create_returns_the_same_json_shape_as_before(): void
    {
        $res = $this->actingAsRole('owner')->postJson('/api/providers', [
            'name' => '  Own server  ', 'kind' => 'dovecot_sql', 'config' => ['quotaMb' => 2048, 'mailHostname' => 'MX1.Mail.Example', 'somethingElse' => 'dropped'],
            'smtpHost' => 'smtp.mail.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'imapHost' => 'imap.mail.example', 'imapPort' => 993,
            'expectedMx' => ['MX1.mail.example'], 'spfInclude' => '_SPF.mail.example', 'dkimSelectors' => ['mi1'], 'maxMailboxesPerDomain' => 5,
        ])->assertOk();

        $res->assertJson([
            'name' => 'Own server', 'kind' => 'dovecot_sql', 'org_id' => $this->orgId,
            'config' => ['passwordScheme' => 'BLF-CRYPT', 'quotaMb' => 2048, 'mailHostname' => 'mx1.mail.example'],
            'smtp_host' => 'smtp.mail.example', 'smtp_port' => 587, 'smtp_security' => 'starttls', 'imap_host' => 'imap.mail.example', 'imap_port' => 993,
            'connect_timeout_ms' => 10000, 'auth_timeout_ms' => 10000, 'default_daily_limit' => 30, 'domain_daily_limit' => null,
            'max_mailboxes_per_domain' => 5, 'expected_mx' => ['mx1.mail.example'], 'spf_include' => '_spf.mail.example', 'dkim_selectors' => ['mi1'],
            'enabled' => true, 'is_default' => true, 'has_secret' => false, 'sending_pool_size' => 1,
            'last_health_at' => null, 'last_health_ok' => null, 'server_check' => null,
            'capabilities' => ['createMailbox' => true, 'lookupMailbox' => true, 'listMailboxes' => true, 'listDomains' => true, 'asyncCreation' => false, 'returnsPasswords' => false],
            'create_blocked_reason' => 'Mail-server database URL is not configured for this provider.',
        ]);
        $body = $res->json();
        $this->assertArrayNotHasKey('somethingElse', $body['config']);
        $this->assertArrayNotHasKey('secret_credential_id', $body);
        $this->assertArrayNotHasKey('default_org_id', $body);
        $this->assertTrue(Str::isUuid($body['id']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $body['created_at']);

        $audit = DB::table('audit_logs')->where('action', 'provider.create')->first();
        $this->assertSame($body['id'], $audit->target_id);
        $this->assertSame('Own server', json_decode($audit->metadata, true)['name']);

        // The list adds the counts; an empty config is {} and never [].
        $this->postJson('/api/providers', ['name' => 'Hand made', 'kind' => 'manual'])->assertOk();
        $list = $this->getJson('/api/providers')->assertOk();
        $list->assertJsonCount(2)->assertJsonPath('0.name', 'Own server')->assertJsonPath('0.mailbox_count', 0)->assertJsonPath('0.domain_count', 0);
        $this->assertStringContainsString('"config":{}', $list->getContent());
        $this->getJson("/api/providers/{$body['id']}")->assertOk()->assertJsonPath('name', 'Own server')->assertJsonMissingPath('mailbox_count');
    }

    public function test_bad_input_is_refused_with_the_old_error_shape(): void
    {
        $owner = $this->actingAsRole('owner');
        $bad = fn (array $over) => $owner->postJson('/api/providers', ['name' => 'P', 'kind' => 'manual', ...$over]);

        $bad([])->assertStatus(400)->assertJsonPath('error', 'validation_error');                                  // name shorter than 2
        $bad(['name' => 'Fine', 'kind' => 'gmail'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $bad(['name' => 'Fine', 'smtpHost' => 'not a host'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $bad(['name' => 'Fine', 'smtpPort' => '587'])->assertStatus(400)->assertJsonPath('error', 'validation_error'); // a string is not a number
        $bad(['name' => 'Fine', 'smtpPort' => 70000])->assertStatus(400);
        $bad(['name' => 'Fine', 'smtpSecurity' => 'tls'])->assertStatus(400);
        $bad(['name' => 'Fine', 'expectedMx' => ['ok.example.com', 'bad host']])->assertStatus(400);
        $bad(['name' => 'Fine', 'dkimSelectors' => ['has space']])->assertStatus(400);
        $bad(['name' => 'Fine', 'enabled' => 'yes'])->assertStatus(400);

        $owner->postJson('/api/providers', ['name' => 'Doso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'http://api.maildoso.test']])
            ->assertStatus(400)->assertExactJson(['error' => 'bad_request', 'message' => 'config.baseUrl must use https']);
        $owner->postJson('/api/providers', ['name' => 'Doso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'nonsense']])
            ->assertStatus(400)->assertJsonPath('message', 'config.baseUrl must be a valid URL');
        $owner->postJson('/api/providers', ['name' => 'Own', 'kind' => 'dovecot_sql', 'config' => ['usersTable' => 'users; DROP TABLE x']])
            ->assertStatus(400)->assertJsonPath('message', 'config.usersTable is not a valid table name');
        $this->assertSame(0, DB::table('providers')->count());

        $owner->postJson('/api/providers', ['name' => 'Twice', 'kind' => 'manual'])->assertOk();
        $owner->postJson('/api/providers', ['name' => 'Twice', 'kind' => 'manual'])
            ->assertStatus(409)->assertExactJson(['error' => 'conflict', 'message' => 'A provider with that name already exists']);
        $owner->getJson('/api/providers/not-a-uuid')->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->getJson('/api/providers/'.Str::uuid())->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Provider not found']);
    }

    public function test_update_changes_only_what_was_sent_and_null_clears_optional_fields(): void
    {
        $owner = $this->actingAsRole('owner');
        $id = $owner->postJson('/api/providers', [
            'name' => 'Doso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'https://api.maildoso.test/', 'allowCreate' => true],
            'smtpHost' => 'smtp.maildoso.test', 'smtpPort' => 465, 'smtpSecurity' => 'ssl', 'domainDailyLimit' => 150, 'spfInclude' => 'spf.maildoso.test',
        ])->assertOk()->assertJsonPath('config.baseUrl', 'https://api.maildoso.test')->assertJsonPath('config.allowCreate', true)->json('id');

        $owner->patchJson("/api/providers/$id", ['defaultDailyLimit' => 15, 'smtpHost' => null, 'domainDailyLimit' => null, 'config' => ['allowCreate' => false]])
            ->assertOk()->assertJson([
                'name' => 'Doso', 'default_daily_limit' => 15, 'smtp_host' => null, 'smtp_port' => 465, 'smtp_security' => 'ssl',
                'domain_daily_limit' => null, 'spf_include' => 'spf.maildoso.test',
                'config' => ['baseUrl' => 'https://api.maildoso.test', 'allowCreate' => false],     // merged: the base URL stays
            ]);
        $owner->patchJson("/api/providers/$id", ['kind' => 'manual'])
            ->assertStatus(400)->assertJsonPath('message', 'Provider kind cannot be changed; create a new provider instead');
        $owner->patchJson("/api/providers/$id", ['enabled' => false, 'expectedMx' => ['MX.Maildoso.Test']])
            ->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('expected_mx', ['mx.maildoso.test']);

        $meta = json_decode(DB::table('audit_logs')->where('action', 'provider.update')->orderBy('id')->value('metadata'), true);
        $this->assertSame(15, $meta['defaultDailyLimit']);
    }

    public function test_one_default_per_organization(): void
    {
        $owner = $this->actingAsRole('owner');
        $a = $owner->postJson('/api/providers', ['name' => 'Aa', 'kind' => 'manual', 'enabled' => false])->assertOk()->assertJsonPath('is_default', false)->json('id');
        $b = $owner->postJson('/api/providers', ['name' => 'Bb', 'kind' => 'manual'])->assertOk()->assertJsonPath('is_default', true)->json('id');
        $c = $owner->postJson('/api/providers', ['name' => 'Cc', 'kind' => 'manual'])->assertOk()->assertJsonPath('is_default', false)->json('id');

        $owner->patchJson("/api/providers/$c", ['isDefault' => true])->assertOk()->assertJsonPath('is_default', true);
        $this->assertSame([$c], DB::table('providers')->where('is_default', true)->pluck('id')->all());
        $owner->postJson('/api/providers', ['name' => 'Dd', 'kind' => 'manual', 'isDefault' => true])->assertOk()->assertJsonPath('is_default', true);
        $this->assertSame(1, DB::table('providers')->where('is_default', true)->count());
        $owner->getJson("/api/providers/$b")->assertJsonPath('is_default', false);
        $this->assertNotNull($a);
    }

    public function test_the_secret_is_write_only_encrypted_and_can_be_rotated(): void
    {
        $owner = $this->actingAsRole('owner');
        $manual = $owner->postJson('/api/providers', ['name' => 'Hand made', 'kind' => 'manual'])->json('id');
        $own = $owner->postJson('/api/providers', ['name' => 'Own', 'kind' => 'dovecot_sql'])->json('id');
        $doso = $owner->postJson('/api/providers', ['name' => 'Doso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'https://api.maildoso.test']])->json('id');

        $owner->putJson("/api/providers/$manual/secret", ['secret' => 'long-enough-secret'])->assertStatus(400)->assertJsonPath('message', 'Manual providers have no API secret');
        $owner->putJson("/api/providers/$doso/secret", ['secret' => 'short'])->assertStatus(400)->assertJsonPath('message', 'Secret looks too short');
        $owner->putJson("/api/providers/$doso/secret", [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->putJson("/api/providers/$own/secret", ['secret' => 'mysql://user:pw@host/db'])->assertStatus(400)->assertJsonPath('message', 'Expected a postgres:// connection URL');
        $this->assertSame(0, DB::table('credentials')->count());

        $owner->putJson("/api/providers/$doso/secret", ['secret' => self::PAT])->assertOk()->assertExactJson(['ok' => true]);
        $cred = DB::table('credentials')->first();
        $this->assertSame('provider_api_token', $cred->kind);
        $this->assertStringNotContainsString(self::PAT, $cred->ciphertext);
        $this->assertSame(self::PAT, Vault::fromConfig()->reveal($cred->id));
        $this->assertSame($cred->id, DB::table('providers')->where('id', $doso)->value('secret_credential_id'));

        // Nothing the API returns, and nothing in the audit log, contains the secret or its reference.
        $shown = $owner->getJson("/api/providers/$doso")->assertOk()->assertJsonPath('has_secret', true)->getContent()
            .$owner->getJson('/api/providers')->getContent().json_encode(DB::table('audit_logs')->get());
        $this->assertStringNotContainsString(self::PAT, $shown);
        $this->assertStringNotContainsString($cred->id, $shown);
        $this->assertFalse(json_decode(DB::table('audit_logs')->where('action', 'provider.secret_set')->value('metadata'), true)['rotated']);

        // Rotation keeps the same credential row.
        $owner->putJson("/api/providers/$doso/secret", ['secret' => 'mdo_pat_rotated_9876543210'])->assertOk();
        $this->assertSame(1, DB::table('credentials')->count());
        $this->assertSame('mdo_pat_rotated_9876543210', Vault::fromConfig()->reveal($cred->id));
        $this->assertNotNull(DB::table('credentials')->value('rotated_at'));

        $owner->putJson("/api/providers/$own/secret", ['secret' => 'postgres://user:pw@db.internal:5432/mailserver'])->assertOk();
        $this->assertSame('provider_db_url', DB::table('credentials')->orderByDesc('created_at')->value('kind'));
    }

    public function test_maildoso_health_check_calls_the_stats_endpoint_with_the_stored_token(): void
    {
        $owner = $this->actingAsRole('owner');
        $id = $owner->postJson('/api/providers', ['name' => 'Doso', 'kind' => 'maildoso'])->assertOk()
            ->assertJsonPath('create_blocked_reason', "Maildoso base URL is not configured (it is not stated in Maildoso's OpenAPI spec; confirm it with Maildoso).")->json('id');

        // Nothing configured: honest "not configured", and no request leaves.
        $owner->postJson("/api/providers/$id/health")->assertOk()->assertExactJson(['ok' => false, 'message' => 'Base URL not configured']);
        $owner->patchJson("/api/providers/$id", ['config' => ['baseUrl' => 'https://api.maildoso.test']])->assertOk();
        $owner->postJson("/api/providers/$id/health")->assertOk()->assertExactJson(['ok' => false, 'message' => 'API token not configured']);
        $owner->putJson("/api/providers/$id/secret", ['secret' => self::PAT])->assertOk();
        $owner->getJson("/api/providers/$id")->assertJsonPath('create_blocked_reason', 'Mailbox creation on Maildoso is disabled for this provider (allowCreate=false). It uses paid plan quota; enable it explicitly.');

        Http::fake(['https://api.maildoso.test/v1/user/stats' => Http::response(['maildoso_accounts' => ['total' => 300, 'in_use' => 297]])]);
        $owner->postJson("/api/providers/$id/health")->assertOk()->assertJson([
            'ok' => true, 'message' => 'Connected. Maildoso mailboxes in use: 297 of 300.', 'details' => ['quotas' => ['maildoso_accounts' => ['total' => 300]]],
        ]);
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer '.self::PAT));
        $this->assertSame(1, (int) DB::table('providers')->where('id', $id)->value('last_health_ok'));
    }

    public function test_a_failing_maildoso_api_is_reported_as_unhealthy_never_as_success(): void
    {
        $owner = $this->actingAsRole('owner');
        $id = $owner->postJson('/api/providers', ['name' => 'Doso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'https://api.maildoso.test']])->json('id');
        $owner->putJson("/api/providers/$id/secret", ['secret' => self::PAT])->assertOk();

        Http::fake(['*' => Http::response(['detail' => 'Invalid token'], 401)]);
        $res = $owner->postJson("/api/providers/$id/health")->assertOk()->assertJsonPath('ok', false);
        $this->assertSame('Maildoso GET /v1/user/stats → HTTP 401: "Invalid token"', $res->json('message'));
        $this->assertStringNotContainsString(self::PAT, $res->getContent());
        $row = DB::table('providers')->where('id', $id)->first();
        $this->assertSame(0, (int) $row->last_health_ok);
        $this->assertStringContainsString('HTTP 401', $row->last_health_message);
    }

    public function test_a_provider_with_domains_cannot_be_deleted(): void
    {
        $owner = $this->actingAsRole('owner');
        $used = $owner->postJson('/api/providers', ['name' => 'Used', 'kind' => 'manual'])->json('id');
        $free = $owner->postJson('/api/providers', ['name' => 'Free', 'kind' => 'manual'])->json('id');
        DB::table('domains')->insert(['org_id' => $this->orgId, 'name' => 'kept.example', 'provider_id' => $used]);

        $owner->deleteJson("/api/providers/$used")->assertStatus(409)
            ->assertExactJson(['error' => 'conflict', 'message' => 'Provider still has domains or mailboxes; disable it instead']);
        $owner->getJson('/api/providers')->assertJsonPath('0.domain_count', 1);
        $owner->deleteJson("/api/providers/$free")->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame([$used], DB::table('providers')->pluck('id')->all());
        $this->assertSame('Free', json_decode(DB::table('audit_logs')->where('action', 'provider.delete')->value('metadata'), true)['name']);
    }

    public function test_another_organizations_provider_is_not_found(): void
    {
        DB::table('organizations')->insert(['name' => 'Other org']);
        $other = DB::table('organizations')->where('name', 'Other org')->value('id');
        $id = (string) Str::uuid();
        DB::table('providers')->insert(['id' => $id, 'org_id' => $other, 'name' => 'Theirs', 'kind' => 'manual']);

        $owner = $this->actingAsRole('owner');
        $owner->getJson('/api/providers')->assertOk()->assertJsonCount(0);
        $owner->getJson("/api/providers/$id")->assertStatus(404);
        $owner->patchJson("/api/providers/$id", ['name' => 'Mine now'])->assertStatus(404);
        $owner->putJson("/api/providers/$id/secret", ['secret' => 'long-enough-secret'])->assertStatus(404);
        $owner->deleteJson("/api/providers/$id")->assertStatus(404);
        $this->assertSame('Theirs', DB::table('providers')->where('id', $id)->value('name'));
    }

    public function test_provider_errors_are_rendered_as_422_or_502(): void
    {
        Route::get('/_test/provider-error/{kind}', fn (string $kind) => throw match ($kind) {
            'unsupported' => new NotSupportedError('Manual providers have no remote inventory to list.'),
            default => new ProviderError('Maildoso request failed: timeout', false),
        });
        $this->getJson('/_test/provider-error/unsupported')->assertStatus(422)
            ->assertExactJson(['error' => 'provider_error', 'message' => 'Manual providers have no remote inventory to list.']);
        $this->getJson('/_test/provider-error/temporary')->assertStatus(502)->assertJsonPath('error', 'provider_error');
    }

    public function test_the_adapter_factory_can_be_swapped_for_a_fake(): void
    {
        $restore = Registry::override('manual', fn () => new class implements ProviderAdapter
        {
            public function kind(): string
            {
                return 'manual';
            }

            public function capabilities(): array
            {
                return (new ManualAdapter)->capabilities();
            }

            public function createBlockedReason(): ?string
            {
                return 'fake';
            }

            public function healthCheck(): array
            {
                return ['ok' => false, 'message' => 'fake says no'];
            }

            public function lookupMailbox(string $email): ?array
            {
                return null;
            }

            public function createMailbox(array $req): array
            {
                return [];
            }

            public function listMailboxes(): array
            {
                return [];
            }

            public function listDomains(): array
            {
                return [];
            }
        });
        try {
            $owner = $this->actingAsRole('owner');
            $id = $owner->postJson('/api/providers', ['name' => 'Faked', 'kind' => 'manual'])->assertJsonPath('create_blocked_reason', 'fake')->json('id');
            $owner->postJson("/api/providers/$id/health")->assertOk()->assertExactJson(['ok' => false, 'message' => 'fake says no']);
        } finally {
            $restore();
        }
        $owner->getJson("/api/providers/$id")->assertJsonPath('create_blocked_reason', (new ManualAdapter)->createBlockedReason());
    }
}
