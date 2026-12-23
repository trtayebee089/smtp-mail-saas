<?php

namespace Tests\Support;

use App\Support\Actor;
use App\Support\Passwords;
use Illuminate\Support\Facades\DB;

/** Shared by the DNS module's feature tests: an organization, role sign-in and service-level actors. */
trait SignsIn
{
    protected string $orgId;

    protected function makeOrg(): void
    {
        $this->withCredentials();
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
    }

    /** Signs in as a user with this role; later requests carry its cookie and CSRF token. */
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

    protected function actor(string $role = 'owner'): Actor
    {
        return new Actor($this->orgId, "$role@example.com", $role, 'system');
    }
}
