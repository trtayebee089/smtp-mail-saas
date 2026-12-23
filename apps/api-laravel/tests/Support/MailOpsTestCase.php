<?php

namespace Tests\Support;

use App\Providers\Mail\Registry;
use App\Services\Domains;
use App\Services\Providers;
use App\Services\SendingIps;
use App\Support\Actor;
use App\Support\Passwords;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Shared set-up of the mail operations tests: one organisation, a fake own mail server, sign-in by role. */
abstract class MailOpsTestCase extends TestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'correct horse battery staple';

    protected string $orgId;

    private ?Closure $restoreAdapter = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        Http::preventStrayRequests();
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
        FakeMailServerAdapter::reset();
        $this->restoreAdapter = Registry::override('dovecot_sql', fn () => new FakeMailServerAdapter);
    }

    protected function tearDown(): void
    {
        ($this->restoreAdapter)();
        parent::tearDown();
    }

    protected function owner(): Actor
    {
        return new Actor($this->orgId, 'owner@example.com', 'owner', 'session');
    }

    /** Signs in as a new user with this role; later requests carry its cookie and CSRF token. */
    protected function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash(self::PASSWORD)]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    /**
     * Own mail server "Own MTA" with two named IPs.
     *
     * @return array{p: string, ip1: string, ip2: string}
     */
    protected function mta(array $provider = []): array
    {
        $p = Providers::create($this->owner(), ['name' => 'Own MTA', 'kind' => 'dovecot_sql', 'config' => [], 'spfInclude' => '_spf.mail.example', ...$provider])['id'];
        $ip1 = SendingIps::addSendingIp($this->owner(), $p, ['ip' => '203.0.113.10', 'transport' => 'ip1', 'expectedPtr' => 'mail1.example.com'])['id'];
        usleep(2000);                                              // IPs are ordered by creation time
        $ip2 = SendingIps::addSendingIp($this->owner(), $p, ['ip' => '203.0.113.11', 'transport' => 'ip2', 'expectedPtr' => 'mail2.example.com.'])['id'];

        return ['p' => $p, 'ip1' => $ip1, 'ip2' => $ip2];
    }

    protected function domain(string $name, ?string $providerId): string
    {
        return Domains::create($this->owner(), ['name' => $name, 'providerId' => $providerId])['id'];
    }

    /** @return list<string> the domain's pool, in order */
    protected function pool(string $domainId): array
    {
        return DB::table('domain_sending_ips as x')->join('sending_ips as s', 's.id', '=', 'x.sending_ip_id')
            ->where('x.domain_id', $domainId)->orderBy('x.position')->pluck('s.ip')->all();
    }

    /** @return array<string, mixed>|null metadata of the newest audit entry with this action */
    protected function audit(string $action): ?array
    {
        $row = DB::table('audit_logs')->where('action', $action)->orderByDesc('id')->first();

        return $row ? (array) json_decode($row->metadata, true) : null;
    }
}
