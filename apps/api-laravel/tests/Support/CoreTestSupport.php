<?php

namespace Tests\Support;

use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\Passwords;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Shared set-up of the core module's tests: one organization, a fake SMTP client, sign-in by role. */
trait CoreTestSupport
{
    protected string $orgId;

    protected FakeProber $prober;

    protected FakeImapProber $imapProber;

    /** @var list<Closure> */
    private array $restores = [];

    protected function setUpCore(): void
    {
        $this->withCredentials();
        Http::preventStrayRequests();                          // no test may reach a real provider
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
        $this->prober = new FakeProber;
        $this->app->instance('smtp.probe', $this->prober);     // no test opens an SMTP connection
        $this->imapProber = new FakeImapProber;
        $this->app->instance('imap.probe', $this->imapProber); // nor an IMAP connection
        FakeProvider::reset($this->prober);
    }

    protected function tearDown(): void
    {
        foreach ($this->restores as $restore) {
            $restore();
        }
        $this->restores = [];
        parent::tearDown();
    }

    /** The "maildoso" kind answers with the in-memory provider until the test ends. */
    protected function useFakeProvider(): void
    {
        $this->restores[] = Registry::override('maildoso', fn () => new FakeProvider);
    }

    protected function actor(string $role = 'admin'): Actor
    {
        return new Actor($this->orgId, 'tester@example.com', $role, 'session');
    }

    /** Signs in as a new user with this role; later requests carry its cookie and CSRF token. */
    protected function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        $password = 'correct horse battery staple';
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash($password)]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    protected function rowCount(string $table, array $where = []): int
    {
        return DB::table($table)->where($where)->count();
    }
}
