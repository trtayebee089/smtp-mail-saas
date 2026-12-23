<?php

namespace Tests\Feature;

use App\Support\Passwords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Auth, CSRF, roles, users and API tokens: same behaviour and JSON as the Fastify routes. */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private string $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();                              // JSON test requests only send cookies with this
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
    }

    private function makeUser(string $email, string $role, ?string $hash = null): string
    {
        DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => $hash ?? Passwords::hash(self::PASSWORD)]);

        return DB::table('users')->where('email', $email)->value('id');
    }

    /** @return array{cookie: string, csrf: string} */
    private function login(string $email): array
    {
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk();

        return ['cookie' => $res->getCookie('mi_session', false)->getValue(), 'csrf' => $res->json('csrfToken')];
    }

    public function test_login_sets_an_http_only_strict_cookie_and_returns_the_csrf_token(): void
    {
        $id = $this->makeUser('owner@test.local', 'owner');
        $res = $this->postJson('/api/auth/login', ['email' => 'OWNER@test.local', 'password' => self::PASSWORD]);
        $res->assertOk()->assertExactJson([
            'user' => ['id' => $id, 'email' => 'owner@test.local', 'name' => 'Owner', 'role' => 'owner'],
            'csrfToken' => $res->json('csrfToken'),
            'mode' => 'mailboxes',
        ]);
        $cookie = $res->getCookie('mi_session', false);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        // Only the hash of the cookie is stored.
        $this->assertTrue(DB::table('sessions')->where('id', hash('sha256', $cookie->getValue()))->exists());
        $this->assertFalse(DB::table('sessions')->where('id', $cookie->getValue())->exists());
        $this->assertSame('auth.login', DB::table('audit_logs')->value('action'));
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        // Symfony always appends "private"; "no-store" is what matters.
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_wrong_password_unknown_user_and_disabled_user_get_the_same_answer(): void
    {
        $this->makeUser('a@test.local', 'admin');
        $disabled = $this->makeUser('d@test.local', 'admin');
        DB::table('users')->where('id', $disabled)->update(['disabled_at' => now()]);
        foreach ([['a@test.local', 'wrong password!'], ['nobody@test.local', self::PASSWORD], ['d@test.local', self::PASSWORD]] as [$email, $pw]) {
            $this->postJson('/api/auth/login', ['email' => $email, 'password' => $pw])
                ->assertStatus(401)->assertExactJson(['error' => 'invalid_credentials', 'message' => 'Invalid email or password']);
        }
    }

    public function test_legacy_scrypt_hashes_from_the_node_api_are_refused(): void
    {
        $this->makeUser('old@test.local', 'owner', 'scrypt$32768$8$1$c2FsdA==$aGFzaA==');
        $this->postJson('/api/auth/login', ['email' => 'old@test.local', 'password' => self::PASSWORD])->assertStatus(401);
    }

    public function test_validation_errors_use_the_old_error_shape(): void
    {
        $res = $this->postJson('/api/auth/login', ['email' => 'not-an-email']);
        $res->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertStringContainsString('email:', $res->json('message'));
        $this->assertStringContainsString('password:', $res->json('message'));
    }

    public function test_me_requires_a_session_and_returns_the_csrf_token(): void
    {
        $this->getJson('/api/auth/me')->assertStatus(401)->assertExactJson(['error' => 'unauthorized', 'message' => 'Authentication required']);
        $this->withUnencryptedCookie('mi_session', 'garbage')->getJson('/api/auth/me')
            ->assertStatus(401)->assertJsonPath('message', 'Session expired');

        $this->makeUser('v@test.local', 'viewer');
        $s = $this->login('v@test.local');
        $this->withUnencryptedCookie('mi_session', $s['cookie'])->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('user.email', 'v@test.local')->assertJsonPath('csrfToken', $s['csrf'])->assertJsonPath('mode', 'mailboxes');
    }

    public function test_writes_need_the_csrf_header_and_roles_are_enforced(): void
    {
        $this->makeUser('admin@test.local', 'admin');
        $this->makeUser('viewer@test.local', 'viewer');
        $admin = $this->login('admin@test.local');
        $body = ['name' => 'runner', 'role' => 'operator'];

        $this->withUnencryptedCookie('mi_session', $admin['cookie'])->postJson('/api/api-tokens', $body)
            ->assertStatus(403)->assertJsonPath('message', 'Missing or invalid CSRF token');
        $this->withUnencryptedCookie('mi_session', $admin['cookie'])->withHeader('X-CSRF-Token', 'wrong')->postJson('/api/api-tokens', $body)
            ->assertStatus(403);
        $this->withUnencryptedCookie('mi_session', $admin['cookie'])->withHeader('X-CSRF-Token', $admin['csrf'])->postJson('/api/api-tokens', $body)
            ->assertOk()->assertJsonStructure(['id', 'token', 'note']);

        $viewer = $this->login('viewer@test.local');
        $this->withUnencryptedCookie('mi_session', $viewer['cookie'])->getJson('/api/users')
            ->assertStatus(403)->assertExactJson(['error' => 'forbidden', 'message' => 'Requires admin role']);
        $this->withUnencryptedCookie('mi_session', $viewer['cookie'])->getJson('/api/system')
            ->assertOk()->assertJsonPath('provisioning.concurrency', 3)->assertJsonPath('requiredDnsChecks', ['mx', 'spf']);
    }

    public function test_api_tokens_work_as_bearer_tokens_without_csrf_and_can_be_revoked(): void
    {
        $this->makeUser('owner@test.local', 'owner');
        $s = $this->login('owner@test.local');
        $created = $this->withUnencryptedCookie('mi_session', $s['cookie'])->withHeader('X-CSRF-Token', $s['csrf'])
            ->postJson('/api/api-tokens', ['name' => 'ci', 'role' => 'admin'])->assertOk()->json();
        $this->assertStringStartsWith('mi_', $created['token']);
        $this->assertSame(hash('sha256', $created['token']), DB::table('api_tokens')->value('token_hash'));

        $this->flushHeaders();
        $this->withToken($created['token'])->getJson('/api/users')->assertOk()->assertJsonCount(1);
        $this->withToken($created['token'])->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.email', 'token:ci')->assertJsonPath('csrfToken', null);
        $this->withToken($created['token'])->postJson('/api/api-tokens', ['name' => 'by-token', 'role' => 'viewer'])->assertOk();

        $list = $this->withToken($created['token'])->getJson('/api/api-tokens')->assertOk()->json();
        $this->assertArrayNotHasKey('token_hash', $list[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $list[0]['created_at']);

        $this->withToken($created['token'])->deleteJson("/api/api-tokens/{$created['id']}")->assertOk();
        $this->withToken($created['token'])->getJson('/api/users')->assertStatus(401)->assertJsonPath('message', 'Invalid API token');
    }

    public function test_admins_manage_operators_but_only_owners_manage_admins(): void
    {
        $this->makeUser('admin@test.local', 'admin');
        $ownerId = $this->makeUser('owner@test.local', 'owner');
        $a = $this->login('admin@test.local');
        $as = fn () => $this->withUnencryptedCookie('mi_session', $a['cookie'])->withHeader('X-CSRF-Token', $a['csrf']);

        $as()->postJson('/api/users', ['email' => 'new@test.local', 'name' => 'New', 'role' => 'admin', 'password' => self::PASSWORD])
            ->assertStatus(403)->assertJsonPath('message', 'Only owners can create admins or owners');
        $op = $as()->postJson('/api/users', ['email' => 'Op@Test.local', 'name' => 'Op', 'role' => 'operator', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('email', 'op@test.local')->json();
        $as()->postJson('/api/users', ['email' => 'op@test.local', 'name' => 'Op', 'role' => 'operator', 'password' => self::PASSWORD])
            ->assertStatus(400)->assertJsonPath('message', 'A user with that email exists');
        $as()->patchJson("/api/users/$ownerId", ['disabled' => true])->assertStatus(403);
        $as()->patchJson('/api/users/not-a-uuid', ['disabled' => true])->assertStatus(400)->assertJsonPath('error', 'validation_error');

        // Disabling a user ends their sessions.
        $opSession = $this->login('op@test.local');
        $as()->patchJson("/api/users/{$op['id']}", ['disabled' => true])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNotNull(DB::table('users')->where('id', $op['id'])->value('disabled_at'));
        $this->withUnencryptedCookie('mi_session', $opSession['cookie'])->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_logout_deletes_the_session(): void
    {
        $this->makeUser('v@test.local', 'viewer');
        $s = $this->login('v@test.local');
        $this->withUnencryptedCookie('mi_session', $s['cookie'])->postJson('/api/auth/logout')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_health_and_unknown_routes(): void
    {
        $this->getJson('/health/live')->assertOk()->assertExactJson(['ok' => true]);
        $this->getJson('/api/no-such-route')->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Route not found']);
    }
}
