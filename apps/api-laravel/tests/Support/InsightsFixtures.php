<?php

namespace Tests\Support;

use App\Support\Actor;
use App\Support\Passwords;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Rows the insights tests need, written straight to the tables so they do not depend on other modules. */
trait InsightsFixtures
{
    protected string $orgId;

    protected function makeOrg(): void
    {
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
    }

    /** Signs in as a new user with this role; later requests carry its cookie and CSRF token. */
    protected function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash('correct horse battery staple')]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'correct horse battery staple'])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    protected function ownerActor(): Actor
    {
        return new Actor($this->orgId, 'owner@example.com', 'owner', 'session');
    }

    protected function makeProvider(string $name = 'Existing', string $kind = 'manual', array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('providers')->insert(['id' => $id, 'org_id' => $this->orgId, 'name' => $name, 'kind' => $kind,
            'smtp_host' => 'smtp.p.example', 'smtp_port' => 587, 'smtp_security' => 'starttls', 'imap_host' => 'imap.p.example', 'imap_port' => 993, ...$over]);

        return $id;
    }

    protected function makeDomain(string $name, string $providerId, array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $id, 'org_id' => $this->orgId, 'name' => $name, 'provider_id' => $providerId, 'mailbox_capacity' => 50, ...$over]);

        return $id;
    }

    protected function makeMailbox(string $email, string $domainId, string $providerId, array $over = [], ?string $password = 'Secret-pass-1'): string
    {
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert(['id' => $id, 'org_id' => $this->orgId, 'domain_id' => $domainId, 'provider_id' => $providerId, 'email' => $email,
            'local_part' => explode('@', $email)[0], 'smtp_username' => $email,
            'credential_id' => $password === null ? null : Vault::fromConfig()->store($this->orgId, 'smtp_password', $password), ...$over]);

        return $id;
    }
}
