<?php

namespace Tests\Feature;

use App\Support\Passwords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The suppression list routes: same paths, JSON, roles and audit entries as the Fastify routes. Full mode only. */
class SuppressionsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private string $orgId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        config(['mailinfra.product_mode' => 'full']);
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
    }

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

    public function test_add_list_check_and_export(): void
    {
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/suppressions', ['entries' => [
            ['email' => ' Ana@Rcpt.example ', 'reason' => 'complaint'], ['email' => 'bo@rcpt.example', 'source' => 'ignored'], ['email' => 'ana@rcpt.example'],
            ['email' => 'not-an-email'], ['email' => 'cy@rcpt.example', 'reason' => 'made-up'],
        ]])->assertOk()->assertExactJson(['added' => 3, 'existing' => 1, 'invalid' => 1]);
        $rows = DB::table('suppressions')->orderBy('email')->get();
        $this->assertSame(['ana@rcpt.example', 'bo@rcpt.example', 'cy@rcpt.example'], $rows->pluck('email')->all());
        $this->assertSame(['complaint', 'manual', 'manual'], $rows->pluck('reason')->all());
        $this->assertSame(['manual', 'manual', 'manual'], $rows->pluck('source')->all());
        $this->assertSame(DB::table('users')->where('email', 'operator@test.local')->value('id'), $rows[0]->created_by);
        $audit = DB::table('audit_logs')->where('action', 'suppression.add')->first();
        $this->assertEquals(['suppression', ['added' => 3, 'existing' => 1, 'invalid' => 1]], [$audit->target_type, json_decode($audit->metadata, true)]);

        $op->postJson('/api/suppressions', ['entries' => []])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/suppressions', ['entries' => [['reason' => 'manual']]])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/suppressions', [])->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $list = $op->getJson('/api/suppressions')->assertOk();
        $list->assertJsonPath('total', 3)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 50)->assertJsonCount(3, 'items');
        $item = collect($list->json('items'))->firstWhere('email', 'ana@rcpt.example');
        $this->assertSame(['id', 'email', 'reason', 'source', 'created_at'], array_keys($item));
        $this->assertSame((string) $rows[0]->id, $item['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $item['created_at']);
        $op->getJson('/api/suppressions?search=ANA')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.email', 'ana@rcpt.example');
        $op->getJson('/api/suppressions?reason=manual&pageSize=1&page=2')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'items')->assertJsonPath('page', 2);
        $op->getJson('/api/suppressions?reason=nothing')->assertOk()->assertJsonPath('total', 0)->assertJsonPath('items', []);
        $op->getJson('/api/suppressions?pageSize=500')->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $op->postJson('/api/suppressions/check', ['emails' => ['ANA@rcpt.example', 'free@rcpt.example', 'bo@rcpt.example']])->assertOk()
            ->assertExactJson(['suppressed' => ['ana@rcpt.example' => 'complaint', 'bo@rcpt.example' => 'manual']]);
        $none = $op->postJson('/api/suppressions/check', ['emails' => ['free@rcpt.example']])->assertOk();
        $this->assertSame('{"suppressed":{}}', $none->getContent());            // an empty object, not a list
        $op->postJson('/api/suppressions/check', ['emails' => []])->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $csv = $op->get('/api/suppressions/export.csv')->assertOk();
        $csv->assertHeader('Content-Type', 'text/csv; charset=utf-8')->assertHeader('Content-Disposition', 'attachment; filename="suppressions.csv"');
        $lines = explode("\n", trim($csv->getContent()));
        $this->assertSame('email,reason,source,created_at', $lines[0]);
        $this->assertCount(4, $lines);
        $this->assertMatchesRegularExpression('/^ana@rcpt\.example,complaint,manual,\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $lines[1]);
    }

    public function test_csv_import(): void
    {
        $op = $this->actingAsRole('operator');
        $csv = "\xEF\xBB\xBF Email , Reason ,Source\nA@rcpt.example,unsubscribe,old-tool\n\nb@rcpt.example,nonsense,\nbroken,manual,x\na@rcpt.example,manual,x\n";
        $op->postJson('/api/suppressions/import', ['csv' => $csv])->assertOk()->assertExactJson(['added' => 2, 'existing' => 1, 'invalid' => 1]);
        $rows = DB::table('suppressions')->orderBy('email')->get();
        $this->assertSame([['a@rcpt.example', 'unsubscribe', 'old-tool'], ['b@rcpt.example', 'manual', '']], $rows->map(fn ($r) => [$r->email, $r->reason, $r->source])->all());

        // The address may be in an "email_address" column; without a source column the source is "csv_import".
        $op->postJson('/api/suppressions/import', ['csv' => "email_address\nc@rcpt.example\n"])->assertOk()->assertExactJson(['added' => 1, 'existing' => 0, 'invalid' => 0]);
        $c = DB::table('suppressions')->where('email', 'c@rcpt.example')->first();
        $this->assertSame(['manual', 'csv_import'], [$c->reason, $c->source]);

        $op->postJson('/api/suppressions/import', ['csv' => "email,reason\na@b.example\n"])->assertStatus(400)->assertJsonPath('error', 'bad_request');
        $op->postJson('/api/suppressions/import', ['csv' => ''])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/suppressions/import', ['csv' => "name\nsomeone\n"])->assertOk()->assertExactJson(['added' => 0, 'existing' => 0, 'invalid' => 1]);
    }

    public function test_removing_needs_an_admin_and_a_justification_and_is_audited(): void
    {
        $this->actingAsRole('operator')->postJson('/api/suppressions', ['entries' => [['email' => 'ana@rcpt.example', 'reason' => 'unsubscribe']]])->assertOk();
        $id = DB::table('suppressions')->value('id');

        $this->actingAsRole('operator')->deleteJson("/api/suppressions/$id", ['justification' => 'asked to be re-added by email'])
            ->assertStatus(403)->assertExactJson(['error' => 'forbidden', 'message' => 'Requires admin role']);
        $admin = $this->actingAsRole('admin');
        $admin->deleteJson("/api/suppressions/$id", ['justification' => 'too short'])->assertStatus(400)
            ->assertExactJson(['error' => 'bad_request', 'message' => 'A justification of at least 10 characters is required']);
        $admin->deleteJson("/api/suppressions/$id", [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->deleteJson('/api/suppressions/abc', ['justification' => 'asked to be re-added by email'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertSame(1, DB::table('suppressions')->count());

        $admin->deleteJson('/api/suppressions/999999', ['justification' => 'asked to be re-added by email'])->assertOk()->assertExactJson(['removed' => false]);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'suppression.remove')->count());
        $admin->deleteJson("/api/suppressions/$id", ['justification' => 'asked to be re-added by email'])->assertOk()->assertExactJson(['removed' => true]);
        $this->assertSame(0, DB::table('suppressions')->count());
        $audit = DB::table('audit_logs')->where('action', 'suppression.remove')->first();
        $this->assertSame((string) $id, $audit->target_id);
        $this->assertSame(['email' => 'ana@rcpt.example', 'reason' => 'unsubscribe', 'justification' => 'asked to be re-added by email'], json_decode($audit->metadata, true));
    }

    public function test_roles_and_organizations(): void
    {
        $this->getJson('/api/suppressions')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');
        $viewer->getJson('/api/suppressions')->assertOk();
        $viewer->get('/api/suppressions/export.csv')->assertOk();
        $viewer->postJson('/api/suppressions/check', ['emails' => ['a@b.example']])->assertOk();
        $viewer->postJson('/api/suppressions', ['entries' => [['email' => 'a@b.example']]])->assertStatus(403)->assertJsonPath('message', 'Requires operator role');
        $viewer->postJson('/api/suppressions/import', ['csv' => "email\na@b.example\n"])->assertStatus(403);
        $this->assertSame(0, DB::table('suppressions')->count());

        // Another organization's list is separate.
        DB::table('organizations')->insert(['name' => 'Other org']);
        $other = DB::table('organizations')->where('name', 'Other org')->value('id');
        DB::table('suppressions')->insert(['org_id' => $other, 'email' => 'theirs@rcpt.example', 'reason' => 'manual']);
        $theirId = DB::table('suppressions')->value('id');
        $admin = $this->actingAsRole('admin');
        $admin->getJson('/api/suppressions')->assertOk()->assertJsonPath('total', 0);
        $admin->postJson('/api/suppressions/check', ['emails' => ['theirs@rcpt.example']])->assertOk()->assertJsonPath('suppressed', []);
        $admin->deleteJson("/api/suppressions/$theirId", ['justification' => 'asked to be re-added by email'])->assertOk()->assertExactJson(['removed' => false]);
        $this->assertSame("email,reason,source,created_at\n", $admin->get('/api/suppressions/export.csv')->getContent());
        $this->assertSame(1, DB::table('suppressions')->count());
    }

    public function test_mailbox_mode_hides_the_list(): void
    {
        $owner = $this->actingAsRole('owner');
        config(['mailinfra.product_mode' => 'mailboxes']);
        $owner->getJson('/api/suppressions')->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Route not found']);
        $owner->postJson('/api/suppressions', ['entries' => [['email' => 'a@b.example']]])->assertStatus(404);
        $this->assertSame(0, DB::table('suppressions')->count());
    }
}
