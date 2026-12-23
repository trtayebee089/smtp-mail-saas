<?php

namespace Tests\Feature;

use App\Jobs\CheckPlacement;
use App\Services\Pilot;
use App\Services\Placement;
use App\Support\Actor;
use App\Support\Imap;
use App\Support\Passwords;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSeedInbox;
use Tests\TestCase;

/** Pilot: seed inboxes, placement tests and the go / no-go report. Same paths, JSON and rules as the Fastify routes. */
class PilotTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private const SEED_PASSWORD = 'Seed-Inbox-Secret-91';

    private const AUTH_OK = "Authentication-Results: mx.seed.test; spf=pass smtp.mailfrom=x; dkim=pass header.d=pilot.example; dmarc=pass header.from=pilot.example\r\n";

    private const AUTH_BAD = "Authentication-Results: mx.seed.test;\r\n spf=softfail smtp.mailfrom=x; dkim=none; dmarc=fail header.from=pilot.example\r\n";

    private string $orgId;

    private FakeSeedInbox $inbox;

    /** @var list<array{id: string, attempt: int, at: mixed}> what was handed to the sending engine's queue */
    private array $enqueued = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        Http::preventStrayRequests();
        config(['mailinfra.product_mode' => 'full']);
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
        $this->inbox = new FakeSeedInbox;
        $this->app->instance('pilot.seed_reader', $this->inbox);
        $this->app->instance('sending.enqueue_messages', function (array $list) {
            array_push($this->enqueued, ...$list);
        });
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

    private function actor(): Actor
    {
        return Actor::system($this->orgId);
    }

    /** A provider, a domain and one mailbox that may send. */
    private function sender(string $email, string $providerName = 'Pilot cohort', array $mailbox = []): string
    {
        $providerId = DB::table('providers')->where('org_id', $this->orgId)->where('name', $providerName)->value('id');
        if (! $providerId) {
            $providerId = (string) Str::uuid();
            DB::table('providers')->insert(['id' => $providerId, 'org_id' => $this->orgId, 'name' => $providerName, 'kind' => 'manual']);
        }
        $domain = explode('@', $email)[1];
        $domainId = DB::table('domains')->where('org_id', $this->orgId)->where('name', $domain)->value('id');
        if (! $domainId) {
            $domainId = (string) Str::uuid();
            DB::table('domains')->insert(['id' => $domainId, 'org_id' => $this->orgId, 'name' => $domain, 'provider_id' => $providerId]);
        }
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert([
            'id' => $id, 'org_id' => $this->orgId, 'domain_id' => $domainId, 'provider_id' => $providerId, 'email' => $email,
            'local_part' => explode('@', $email)[0], 'status' => 'active', 'sending_status' => 'enabled', 'auth_status' => 'ok', ...$mailbox,
        ]);

        return $id;
    }

    private function seedInbox(string $label, array $extra = []): string
    {
        return Placement::createSeed($this->actor(), [
            'email' => "$label@seed.test", 'providerLabel' => $label, 'imapHost' => 'imap.seed.test', 'imapPort' => 993, 'password' => self::SEED_PASSWORD, ...$extra,
        ])['id'];
    }

    private function probeInput(array $mailboxIds, array $seedIds, array $extra = []): array
    {
        return [
            'name' => 'Pilot seed run', 'mailboxIds' => $mailboxIds, 'seedIds' => $seedIds, 'fromName' => 'Pilot', 'subject' => 'Quick question',
            'text' => "Hi,\nPlacement probe.\n", 'physicalAddress' => '12 Example Street, Rajshahi', 'waitMinutes' => 0, 'timeoutMinutes' => 5, ...$extra,
        ];
    }

    /** What the sending engine and the receiving provider would do: accept the probe and file it in a folder. */
    private function deliver(string $testId, string $seedEmail, ?string $folder, string $authHeader = ''): void
    {
        $r = DB::table('placement_results as r')->join('seed_inboxes as s', 's.id', '=', 'r.seed_id')
            ->where('r.test_id', $testId)->where('s.email', $seedEmail)->first(['r.token', 'r.message_ref']);
        DB::table('messages')->where('id', $r->message_ref)->update(['status' => 'accepted', 'sent_at' => now()]);
        if ($folder !== null) {
            $this->inbox->deliver($seedEmail, $folder, $authHeader."Subject: Quick question\r\nX-MI-Seed-Token: {$r->token}\r\n");
        }
    }

    // ---------------- Product mode ----------------

    public function test_mailbox_mode_hides_every_pilot_route_and_full_mode_serves_them(): void
    {
        $id = (string) Str::uuid();
        $routes = [
            ['GET', '/api/pilot/seeds'], ['POST', '/api/pilot/seeds'], ['PATCH', "/api/pilot/seeds/$id"], ['POST', "/api/pilot/seeds/$id/check"],
            ['GET', '/api/pilot/placement-tests'], ['GET', "/api/pilot/placement-tests/$id"], ['POST', '/api/pilot/placement-tests'],
            ['POST', "/api/pilot/placement-tests/$id/check"], ['POST', "/api/pilot/placement-tests/$id/cancel"],
            ['GET', '/api/pilot/report'], ['GET', '/api/pilot/report.md'], ['GET', '/api/pilot/report.csv'],
        ];
        config(['mailinfra.product_mode' => 'mailboxes']);
        foreach ($routes as [$method, $url]) {                     // also without a session: the route does not exist
            $this->json($method, $url)->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Route not found']);
        }
        $owner = $this->actingAsRole('owner');
        foreach ($routes as [$method, $url]) {
            $owner->json($method, $url)->assertStatus(404)->assertJsonPath('message', 'Route not found');
        }

        config(['mailinfra.product_mode' => 'full']);
        $owner = $this->actingAsRole('owner');
        $owner->getJson('/api/pilot/report')->assertOk();
        $owner->getJson('/api/pilot/seeds')->assertOk()->assertExactJson([]);
        $owner->getJson('/api/pilot/placement-tests')->assertOk()->assertExactJson([]);
    }

    // ---------------- Seed inboxes ----------------

    public function test_seed_inboxes_are_admin_only_and_the_password_is_write_only(): void
    {
        $body = ['email' => 'Gmail-Seed@Seed.Test', 'providerLabel' => 'gmail', 'imapHost' => 'imap.seed.test', 'password' => self::SEED_PASSWORD, 'spamFolders' => ['Bulk stuff']];
        $this->actingAsRole('viewer')->postJson('/api/pilot/seeds', $body)->assertStatus(403);
        $this->actingAsRole('operator')->postJson('/api/pilot/seeds', $body)->assertStatus(403)->assertJsonPath('message', 'Requires admin role');

        $admin = $this->actingAsRole('admin');
        $admin->postJson('/api/pilot/seeds', [...$body, 'email' => 'not-an-email'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/pilot/seeds', [...$body, 'providerLabel' => 'aol'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/pilot/seeds', [...$body, 'imapPort' => '993'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/pilot/seeds', [...$body, 'imapHost' => 'not a host'])->assertStatus(400)
            ->assertExactJson(['error' => 'bad_request', 'message' => 'Invalid IMAP host']);

        $res = $admin->postJson('/api/pilot/seeds', $body)->assertOk();
        $id = $res->json('id');
        $this->assertSame(['id'], array_keys($res->json()));
        $admin->postJson('/api/pilot/seeds', [...$body, 'email' => 'GMAIL-seed@seed.test'])->assertStatus(409)
            ->assertExactJson(['error' => 'conflict', 'message' => 'Seed inbox already exists']);

        $row = DB::table('seed_inboxes')->where('id', $id)->first();
        $this->assertSame('gmail-seed@seed.test', $row->email);
        $this->assertSame('gmail-seed@seed.test', $row->imap_username);     // defaults to the address
        $this->assertSame(993, (int) $row->imap_port);                      // default port
        $this->assertSame(self::SEED_PASSWORD, Vault::fromConfig()->reveal($row->credential_id));
        $this->assertSame('imap_password', DB::table('credentials')->where('id', $row->credential_id)->value('kind'));

        $list = $this->actingAsRole('viewer')->getJson('/api/pilot/seeds')->assertOk();
        $this->assertSame(
            ['id', 'email', 'provider_label', 'imap_host', 'imap_port', 'imap_username', 'spam_folders', 'enabled', 'last_checked_at', 'last_error', 'created_at'],
            array_keys($list->json('0')),
        );
        $list->assertJsonPath('0.spam_folders', ['Bulk stuff'])->assertJsonPath('0.enabled', true)->assertJsonPath('0.last_checked_at', null);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $list->json('0.created_at'));
        $this->assertStringNotContainsString(self::SEED_PASSWORD, $list->getContent());

        // Update: operators may not, admins may; a new password replaces the stored one and is never logged.
        $this->actingAsRole('operator')->patchJson("/api/pilot/seeds/$id", ['enabled' => false])->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $admin->patchJson("/api/pilot/seeds/$id", ['enabled' => 'no'])->assertStatus(400);
        $admin->patchJson('/api/pilot/seeds/not-a-uuid', ['enabled' => false])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->patchJson('/api/pilot/seeds/'.Str::uuid(), ['enabled' => false])->assertStatus(404)->assertJsonPath('message', 'Seed inbox not found');
        $admin->patchJson("/api/pilot/seeds/$id", ['enabled' => false, 'spamFolders' => ['Junk E-mail'], 'password' => 'New-Seed-Secret-22', 'providerLabel' => 'outlook'])
            ->assertOk()->assertExactJson(['ok' => true]);
        $row = DB::table('seed_inboxes')->where('id', $id)->first();
        $this->assertSame(0, (int) $row->enabled);
        $this->assertSame('outlook', $row->provider_label);
        $this->assertSame(['Junk E-mail'], json_decode($row->spam_folders, true));
        $this->assertSame('New-Seed-Secret-22', Vault::fromConfig()->reveal($row->credential_id));
        $admin->patchJson("/api/pilot/seeds/$id", ['enabled' => true])->assertOk();      // the rest is kept
        $this->assertSame('outlook', DB::table('seed_inboxes')->where('id', $id)->value('provider_label'));

        $audit = DB::table('audit_logs')->whereIn('action', ['seed.create', 'seed.update'])->orderBy('id')->get();
        $this->assertSame(['seed.create', 'seed.update', 'seed.update'], $audit->pluck('action')->all());
        $this->assertSame(['email' => 'gmail-seed@seed.test', 'provider' => 'gmail'], json_decode($audit[0]->metadata, true));
        $this->assertSame('[redacted]', json_decode($audit[1]->metadata, true)['password']);
        $this->assertSame('seed', $audit[0]->target_type);
        foreach ($audit as $a) {
            $this->assertStringNotContainsString('Seed-Secret', $a->metadata);
        }
    }

    public function test_seed_connection_check_lists_the_folders_and_reports_a_failure_as_it_is(): void
    {
        $id = $this->seedInbox('outlook');
        $this->inbox->folders['outlook@seed.test'] = ['INBOX' => [], 'Junk' => [], 'Sent' => []];
        $this->actingAsRole('viewer')->postJson("/api/pilot/seeds/$id/check")->assertStatus(403);
        $operator = $this->actingAsRole('operator');
        $operator->postJson("/api/pilot/seeds/$id/check")->assertOk()
            ->assertExactJson(['ok' => true, 'inbox' => 'INBOX', 'spamFolders' => ['Junk'], 'allFolders' => ['INBOX', 'Junk', 'Sent']]);
        $this->assertSame(['host' => 'imap.seed.test', 'port' => 993, 'user' => 'outlook@seed.test', 'pass' => self::SEED_PASSWORD], $this->inbox->connections[0]);
        $this->assertSame(0, $this->inbox->open);
        $row = DB::table('seed_inboxes')->where('id', $id)->first();
        $this->assertNotNull($row->last_checked_at);
        $this->assertNull($row->last_error);

        // A folder marked \Junk by the server, or named by the owner, counts too.
        $this->inbox->folders['outlook@seed.test'] = ['INBOX' => [], 'Courrier indésirable' => [], 'Quarantine' => []];
        $this->inbox->specialUse['outlook@seed.test'] = ['Courrier indésirable' => '\\Junk'];
        DB::table('seed_inboxes')->where('id', $id)->update(['spam_folders' => json_encode(['quarantine'])]);
        $operator->postJson("/api/pilot/seeds/$id/check")->assertOk()->assertJsonPath('spamFolders', ['Courrier indésirable', 'Quarantine']);

        // No spam folder: still ok, with a hint stored on the seed.
        $this->inbox->folders['outlook@seed.test'] = ['INBOX' => []];
        $operator->postJson("/api/pilot/seeds/$id/check")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('spamFolders', []);
        $this->assertSame('No spam/junk folder detected; add its name to spam folders', DB::table('seed_inboxes')->where('id', $id)->value('last_error'));

        // The server refuses: nothing is invented, and the password never appears in the answer or the row.
        $this->inbox->failures['outlook@seed.test'] = 'LOGIN outlook@seed.test '.self::SEED_PASSWORD.' failed: Invalid credentials';
        $res = $operator->postJson("/api/pilot/seeds/$id/check")->assertOk()->assertJsonPath('ok', false);
        $this->assertSame('LOGIN outlook@seed.test [redacted] failed: Invalid credentials', $res->json('error'));
        $this->assertSame($res->json('error'), DB::table('seed_inboxes')->where('id', $id)->value('last_error'));
        $this->assertSame(['ok', 'error'], array_keys($res->json()));

        $operator->postJson('/api/pilot/seeds/'.Str::uuid().'/check')->assertStatus(404);
    }

    // ---------------- Placement tests ----------------

    public function test_placement_test_is_validated_before_anything_is_created(): void
    {
        $mailboxId = $this->sender('pilot@pilot.example');
        $paused = $this->sender('paused@pilot.example', 'Pilot cohort', ['sending_status' => 'paused']);
        $seedId = $this->seedInbox('gmail');
        $disabled = $this->seedInbox('yahoo');
        DB::table('seed_inboxes')->where('id', $disabled)->update(['enabled' => false]);

        $this->actingAsRole('viewer')->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId]))->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([], [$seedId]))->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/pilot/placement-tests', $this->probeInput(['nope'], [$seedId]))->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId], ['name' => ' x ']))->assertStatus(400);
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId], ['timeoutMinutes' => 2]))->assertStatus(400);
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId], ['physicalAddress' => 'short']))->assertStatus(400)
            ->assertExactJson(['error' => 'bad_request', 'message' => 'A postal address is required when the probe mirrors campaign mail (unsubscribe footer)']);
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId, $paused], [$seedId]))->assertStatus(400)
            ->assertJsonPath('message', 'Mailboxes must be active for sending: paused@pilot.example');
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId, (string) Str::uuid()], [$seedId]))->assertStatus(400)
            ->assertJsonPath('message', 'Mailboxes must be active for sending: unknown id');
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId, $disabled]))->assertStatus(400)
            ->assertJsonPath('message', 'Unknown or disabled seed inbox');

        $this->assertSame(0, DB::table('placement_tests')->count());
        $this->assertSame(0, DB::table('messages')->count());
        $this->assertSame([], $this->enqueued);

        // Without the footer no postal address is needed.
        $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId], ['includeUnsubscribe' => false, 'physicalAddress' => null]))
            ->assertOk()->assertJsonPath('include_unsubscribe', false)->assertJsonPath('physical_address', null);
    }

    public function test_placement_test_sends_probes_through_the_engine_and_finds_them_in_inbox_junk_or_nowhere(): void
    {
        config(['mailinfra.send.min_interval_seconds' => 60]);
        $mailboxId = $this->sender('pilot@pilot.example');
        $seeds = [$this->seedInbox('gmail'), $this->seedInbox('outlook'), $this->seedInbox('yahoo')];
        $this->inbox->folders['outlook@seed.test'] = ['INBOX' => [], 'Junk' => []];

        $op = $this->actingAsRole('operator');
        $res = $op->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], $seeds, ['subject' => " Quick\r\nquestion "]))->assertOk();
        $t = $res->json();
        $id = $t['id'];
        $this->assertSame(
            ['id', 'org_id', 'name', 'status', 'from_name', 'subject', 'text_body', 'include_unsubscribe', 'physical_address', 'wait_minutes',
                'timeout_minutes', 'created_by_label', 'created_at', 'completed_at', 'results', 'bySeedLabel'],
            array_keys($t),
        );
        $this->assertSame('running', $t['status']);
        $this->assertSame('Quick question', $t['subject']);                 // no line break can reach a header
        $this->assertSame('operator@test.local', $t['created_by_label']);
        $this->assertTrue($t['include_unsubscribe']);
        $this->assertCount(3, $t['results']);
        $this->assertSame(
            ['id', 'placement', 'folder', 'found_at', 'auth_spf', 'auth_dkim', 'auth_dmarc', 'note', 'mailbox', 'mailbox_id', 'provider', 'seed', 'provider_label', 'message_status'],
            array_keys($t['results'][0]),
        );
        $this->assertIsInt($t['results'][0]['id']);
        $this->assertSame(['gmail', 'outlook', 'yahoo'], array_column($t['results'], 'provider_label'));
        $this->assertSame(['inbox' => 0, 'spam' => 0, 'missing' => 0, 'send_failed' => 0, 'pending' => 1], $t['bySeedLabel']['gmail']);

        // The probes are ordinary queued messages of kind "seed", handed to the sending engine, spaced per mailbox.
        $messages = DB::table('messages')->orderBy('next_attempt_at')->get();
        $this->assertCount(3, $messages);
        foreach ($messages as $m) {
            $meta = json_decode($m->meta, true);
            $this->assertSame(['seed', 'queued', $mailboxId, 'Quick question'], [$m->kind, $m->status, $m->mailbox_id, $m->subject]);
            $this->assertEqualsCanonicalizing(['seedToken', 'fromName', 'includeUnsubscribe', 'physicalAddress', 'placementTest'], array_keys($meta));
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}$/', $meta['seedToken']);
            $this->assertSame([$id, 'Pilot', true, '12 Example Street, Rajshahi'], [$meta['placementTest'], $meta['fromName'], $meta['includeUnsubscribe'], $meta['physicalAddress']]);
            $this->assertSame($m->id, DB::table('placement_results')->where('token', $meta['seedToken'])->value('message_ref'));
        }
        $this->assertEqualsCanonicalizing($messages->pluck('id')->all(), array_column($this->enqueued, 'id'));
        $gaps = array_map(fn ($m) => (int) round(strtotime($m->next_attempt_at) - strtotime($messages[0]->next_attempt_at)), $messages->all());
        $this->assertSame([0, 60, 120], $gaps);
        $this->assertEquals(['mailboxes' => 1, 'seeds' => 3], json_decode(DB::table('audit_logs')->where('action', 'placement.create')->value('metadata'), true));

        // Nothing is sent yet, so nothing is found: every probe stays pending (never guessed).
        $op->postJson("/api/pilot/placement-tests/$id/check")->assertOk()->assertExactJson(['pending' => 3, 'done' => false, 'timedOut' => false]);

        // The engine sends; the receivers file the probes: Gmail in INBOX, Outlook in Junk, Yahoo drops it.
        $this->deliver($id, 'gmail@seed.test', 'INBOX', self::AUTH_OK);
        $this->deliver($id, 'outlook@seed.test', 'Junk', self::AUTH_BAD);
        $this->deliver($id, 'yahoo@seed.test', null);
        $this->inbox->deliver('gmail@seed.test', 'INBOX', "Subject: unrelated\r\nX-MI-Seed-Token: someone-elses-token\r\n");

        $this->actingAsRole('viewer')->postJson("/api/pilot/placement-tests/$id/check")->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson("/api/pilot/placement-tests/$id/check")->assertOk()->assertExactJson(['pending' => 1, 'done' => false, 'timedOut' => false]);
        $this->assertSame(0, $this->inbox->open);
        $this->assertSame('running', DB::table('placement_tests')->where('id', $id)->value('status'));

        $later = Placement::checkPlacement($id, now()->addMinutes(10));      // after the 5-minute timeout
        $this->assertSame(['pending' => 0, 'done' => true, 'timedOut' => true], $later);
        $this->assertSame(['pending' => 0, 'done' => true], Placement::checkPlacement($id));   // completed: nothing more to do

        $got = $this->actingAsRole('viewer')->getJson("/api/pilot/placement-tests/$id")->assertOk()->json();
        $this->assertSame('completed', $got['status']);
        $this->assertNotNull($got['completed_at']);
        $by = array_column($got['results'], null, 'provider_label');
        $this->assertSame(['inbox', 'INBOX', 'pass', 'pass', 'pass', 'accepted'], [$by['gmail']['placement'], $by['gmail']['folder'], $by['gmail']['auth_spf'], $by['gmail']['auth_dkim'], $by['gmail']['auth_dmarc'], $by['gmail']['message_status']]);
        $this->assertNotNull($by['gmail']['found_at']);
        $this->assertSame(['spam', 'Junk', 'softfail', 'none', 'fail'], [$by['outlook']['placement'], $by['outlook']['folder'], $by['outlook']['auth_spf'], $by['outlook']['auth_dkim'], $by['outlook']['auth_dmarc']]);
        $this->assertSame(['missing', 'Accepted for delivery but not found in INBOX or spam within the timeout'], [$by['yahoo']['placement'], $by['yahoo']['note']]);
        $this->assertSame(1, $got['bySeedLabel']['gmail']['inbox']);
        $this->assertSame(1, $got['bySeedLabel']['outlook']['spam']);
        $this->assertSame(1, $got['bySeedLabel']['yahoo']['missing']);

        $list = $this->getJson('/api/pilot/placement-tests')->assertOk();
        $this->assertSame(
            ['id', 'name', 'status', 'created_at', 'completed_at', 'created_by_label', 'total', 'inbox', 'spam', 'missing', 'send_failed', 'pending'],
            array_keys($list->json('0')),
        );
        $this->assertSame([3, 1, 1, 1, 0, 0], array_values(array_slice($list->json('0'), 6)));

        // The pilot report reflects these measurements and refuses a verdict on too little data.
        $range = ['from' => now()->subHour(), 'to' => now()->addMinute()];
        $report = Pilot::pilotReport($this->orgId, $range);
        $cohort = $report['cohorts'][0];
        $this->assertSame([3, 1, 1, 1], [$cohort['placement']['resolved'], $cohort['placement']['inbox'], $cohort['placement']['spam'], $cohort['placement']['missing']]);
        $this->assertSame(0.5, $cohort['placement']['authAtReceivers']['dmarcPass']);
        $this->assertSame('insufficient_data', $cohort['verdict']);
        $inboxCheck = array_column($cohort['checks'], null, 'key')['inbox'];
        $this->assertSame(['insufficient_data', 3, 30], [$inboxCheck['status'], $inboxCheck['sample'], $inboxCheck['minSample']]);
        $this->assertSame('insufficient_data', $report['comparison']['status']);
        $this->assertMatchesRegularExpression('/not enough data/', implode(' ', $report['scaling']['recommendations']));
        $this->assertSame([
            ['provider' => 'Pilot cohort', 'seed' => 'gmail', 'inbox' => 1, 'spam' => 0, 'missing' => 0],
            ['provider' => 'Pilot cohort', 'seed' => 'outlook', 'inbox' => 0, 'spam' => 1, 'missing' => 0],
            ['provider' => 'Pilot cohort', 'seed' => 'yahoo', 'inbox' => 0, 'spam' => 0, 'missing' => 1],
        ], $report['placementByLabel']);
        $md = Pilot::reportMarkdown($report);
        $this->assertStringContainsString('## Go / no-go checks', $md);
        $this->assertStringContainsString('| Seed inbox placement | ≥ 80% | 33.3% | 3 (min 30) | insufficient data |', $md);
        $csv = Pilot::toCsv(Pilot::mailboxRows($this->orgId, $range));
        $this->assertStringContainsString('pilot@pilot.example', explode("\n", $csv)[1]);
        $this->assertSame('pilot@pilot.example,Pilot cohort,pilot.example,active,ok,30,0,0,0,0,0,0,1,1,1', explode("\n", $csv)[1]);
    }

    public function test_failed_sends_and_unreadable_seeds_are_reported_as_they_are(): void
    {
        $mailboxId = $this->sender('pilot@pilot.example');
        $seeds = [$this->seedInbox('gmail'), $this->seedInbox('outlook'), $this->seedInbox('yahoo')];
        $id = Placement::createPlacementTest($this->actor(), $this->probeInput([$mailboxId], $seeds))['id'];
        $ref = fn (string $seed) => DB::table('placement_results as r')->join('seed_inboxes as s', 's.id', '=', 'r.seed_id')->where('r.test_id', $id)->where('s.email', $seed)->value('r.message_ref');

        // Gmail's probe bounced; Outlook's inbox cannot be opened; Yahoo's probe is still held by the engine.
        DB::table('messages')->where('id', $ref('gmail@seed.test'))->update(['status' => 'bounced', 'last_response' => '550 5.1.1 no such user']);
        $this->deliver($id, 'outlook@seed.test', 'INBOX', self::AUTH_OK);
        $this->inbox->failures['outlook@seed.test'] = 'Connection refused';
        DB::table('messages')->where('id', $ref('yahoo@seed.test'))->update(['status' => 'deferred', 'hold_reason' => 'Daily limit reached']);

        $this->assertSame(['pending' => 2, 'done' => false, 'timedOut' => false], Placement::checkPlacement($id));
        $this->assertSame('Connection refused', DB::table('seed_inboxes')->where('email', 'outlook@seed.test')->value('last_error'));
        $this->assertNull(DB::table('seed_inboxes')->where('email', 'yahoo@seed.test')->value('last_error'));
        $results = fn () => DB::table('placement_results as r')->join('seed_inboxes as s', 's.id', '=', 'r.seed_id')->where('r.test_id', $id)->get(['s.provider_label', 'r.placement', 'r.note'])->keyBy('provider_label');
        $this->assertSame(['send_failed', 'Message bounced: 550 5.1.1 no such user'], [$results()['gmail']->placement, $results()['gmail']->note]);
        $this->assertSame('pending', $results()['outlook']->placement);       // unreadable is not "missing"

        // The seed becomes readable again and its probe is found; the held one times out as not sent.
        unset($this->inbox->failures['outlook@seed.test']);
        $this->assertSame(['pending' => 0, 'done' => true, 'timedOut' => true], Placement::checkPlacement($id, now()->addMinutes(6)));
        $this->assertSame('inbox', $results()['outlook']->placement);
        $this->assertSame(['send_failed', 'Not sent before timeout (status deferred, Daily limit reached)'], [$results()['yahoo']->placement, $results()['yahoo']->note]);
        $this->assertNull(DB::table('seed_inboxes')->where('email', 'outlook@seed.test')->value('last_error'));
        $this->assertSame('completed', DB::table('placement_tests')->where('id', $id)->value('status'));
        $this->assertSame(1, Placement::getPlacementTest($this->orgId, $id)['bySeedLabel']['yahoo']['send_failed']);
    }

    public function test_cancel_stops_the_unsent_probes_and_only_a_running_test_can_be_cancelled(): void
    {
        $mailboxId = $this->sender('pilot@pilot.example');
        $seeds = [$this->seedInbox('gmail'), $this->seedInbox('yahoo')];
        $id = Placement::createPlacementTest($this->actor(), $this->probeInput([$mailboxId], $seeds))['id'];
        $this->deliver($id, 'gmail@seed.test', null);                         // already accepted: stays as it is

        $this->actingAsRole('viewer')->postJson("/api/pilot/placement-tests/$id/cancel")->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson("/api/pilot/placement-tests/$id/cancel")->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame('cancelled', DB::table('placement_tests')->where('id', $id)->value('status'));
        $this->assertEqualsCanonicalizing(['accepted', 'cancelled'], DB::table('messages')->pluck('status')->all());
        $this->assertSame('Placement test cancelled', DB::table('messages')->where('status', 'cancelled')->value('hold_reason'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'placement.cancel')->where('target_id', $id)->count());

        $op->postJson("/api/pilot/placement-tests/$id/cancel")->assertStatus(409)
            ->assertExactJson(['error' => 'conflict', 'message' => 'Only running tests can be cancelled']);
        $op->postJson("/api/pilot/placement-tests/$id/check")->assertOk()->assertExactJson(['pending' => 0, 'done' => true]);
        $op->postJson('/api/pilot/placement-tests/'.Str::uuid().'/check')->assertStatus(404)->assertJsonPath('message', 'Placement test not found');
        $op->getJson('/api/pilot/placement-tests/'.Str::uuid())->assertStatus(404);
    }

    public function test_another_organization_cannot_see_or_touch_a_test_or_a_seed(): void
    {
        $mailboxId = $this->sender('pilot@pilot.example');
        $seedId = $this->seedInbox('gmail');
        $testId = Placement::createPlacementTest($this->actor(), $this->probeInput([$mailboxId], [$seedId]))['id'];

        DB::table('organizations')->insert(['name' => 'Other org']);
        $this->orgId = DB::table('organizations')->where('name', 'Other org')->value('id');
        $other = $this->actingAsRole('owner');
        $other->getJson('/api/pilot/seeds')->assertOk()->assertExactJson([]);
        $other->getJson('/api/pilot/placement-tests')->assertOk()->assertExactJson([]);
        $other->getJson("/api/pilot/placement-tests/$testId")->assertStatus(404);
        $other->postJson("/api/pilot/placement-tests/$testId/check")->assertStatus(404);
        $other->postJson("/api/pilot/placement-tests/$testId/cancel")->assertStatus(409);
        $other->patchJson("/api/pilot/seeds/$seedId", ['enabled' => false])->assertStatus(404);
        $other->postJson("/api/pilot/seeds/$seedId/check")->assertStatus(404);
        $other->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId]))->assertStatus(400)
            ->assertJsonPath('message', 'Mailboxes must be active for sending: unknown id');
        $this->assertSame('running', DB::table('placement_tests')->where('id', $testId)->value('status'));
        $this->assertSame([], $other->getJson('/api/pilot/report')->assertOk()->json('cohorts'));
    }

    public function test_the_recheck_job_queues_itself_again_until_the_test_is_done(): void
    {
        $mailboxId = $this->sender('pilot@pilot.example');
        $seedId = $this->seedInbox('gmail');
        $id = Placement::createPlacementTest($this->actor(), $this->probeInput([$mailboxId], [$seedId]))['id'];

        config(['queue.default' => 'database']);
        Queue::fake();
        (new CheckPlacement($id))->handle();                                  // still pending: another pass in 2 minutes
        Queue::assertPushed(CheckPlacement::class, fn (CheckPlacement $job) => $job->testId === $id && $job->delay !== null
            && abs(now()->diffInSeconds($job->delay, false) - 120) < 5);
        $this->assertCount(1, Queue::pushed(CheckPlacement::class));

        $this->deliver($id, 'gmail@seed.test', 'INBOX', self::AUTH_OK);
        (new CheckPlacement($id))->handle();                                  // resolved: no further pass
        $this->assertCount(1, Queue::pushed(CheckPlacement::class));
        $this->assertSame('completed', DB::table('placement_tests')->where('id', $id)->value('status'));
    }

    public function test_a_test_is_refused_when_there_is_no_sending_engine_to_send_the_probes(): void
    {
        if (is_callable(['\\App\\Services\\Sending', 'enqueueMessages'])) {
            $this->markTestSkipped('the sending module is installed');
        }
        unset($this->app['sending.enqueue_messages']);
        $mailboxId = $this->sender('pilot@pilot.example');
        $seedId = $this->seedInbox('gmail');
        $this->actingAsRole('operator')->postJson('/api/pilot/placement-tests', $this->probeInput([$mailboxId], [$seedId]))
            ->assertStatus(501)->assertJsonPath('error', 'not_implemented');
        $this->assertSame(0, DB::table('placement_tests')->count());
        $this->assertSame(0, DB::table('messages')->count());
    }

    // ---------------- Report ----------------

    public function test_report_measures_each_cohort_and_compares_them(): void
    {
        config(['mailinfra.pilot.min_placement_sample' => 2, 'mailinfra.pilot.min_sent_sample' => 4, 'mailinfra.pilot.min_auth_sample' => 1]);
        $a = $this->sender('a@alpha.example', 'Alpha');
        $b = $this->sender('b@beta.example', 'Beta');
        $this->sender('off@beta.example', 'Beta', ['status' => 'disabled']);
        DB::table('domains')->where('name', 'alpha.example')->update(['readiness_score' => 95]);
        DB::table('domains')->where('name', 'beta.example')->update(['readiness_score' => 60]);
        $domainOf = fn (string $mailboxId) => DB::table('mailboxes')->where('id', $mailboxId)->value('domain_id');
        $event = fn (string $mailboxId, string $type, int $n, $at = null) => DB::table('email_events')->insert(array_map(fn () => [
            'org_id' => $this->orgId, 'mailbox_id' => $mailboxId, 'domain_id' => $domainOf($mailboxId), 'type' => $type, 'source' => 'smtp_session', 'occurred_at' => $at ?? now()->subMinutes(5),
        ], range(1, $n)));
        $event($a, 'accepted', 10);
        $event($a, 'accepted', 7, now()->subDays(60));                         // outside the range
        $event($b, 'accepted', 8);
        $event($b, 'hard_bounce', 2);
        $event($b, 'unsubscribe', 1);
        foreach ([$a, $b] as $m) {
            DB::table('smtp_tests')->insert(['mailbox_id' => $m, 'kind' => 'auth', 'connected' => true, 'auth' => 'ok', 'duration_ms' => 10]);
        }
        DB::table('smtp_tests')->insert(['mailbox_id' => $b, 'kind' => 'connect', 'connected' => false, 'auth' => 'not_attempted', 'duration_ms' => 10]);

        $seeds = [$this->seedInbox('gmail'), $this->seedInbox('outlook')];
        $id = Placement::createPlacementTest($this->actor(), $this->probeInput([$a, $b], $seeds))['id'];
        $place = function (string $mailboxId, string $seed, string $placement, ?string $dmarc) use ($id) {
            DB::table('placement_results')->where('test_id', $id)->where('mailbox_id', $mailboxId)
                ->where('seed_id', DB::table('seed_inboxes')->where('email', $seed)->value('id'))
                ->update(['placement' => $placement, 'auth_dmarc' => $dmarc, 'auth_spf' => $dmarc, 'auth_dkim' => $dmarc]);
        };
        $place($a, 'gmail@seed.test', 'inbox', 'pass');
        $place($a, 'outlook@seed.test', 'inbox', 'pass');
        $place($b, 'gmail@seed.test', 'inbox', 'pass');
        $place($b, 'outlook@seed.test', 'spam', 'fail');

        $res = $this->actingAsRole('viewer')->getJson('/api/pilot/report')->assertOk();
        $r = $res->json();
        $this->assertSame(['range', 'thresholds', 'cohorts', 'placementByLabel', 'comparison', 'scaling'], array_keys($r));
        $this->assertSame([
            'minAuthSuccess' => 0.98, 'maxHardBounce' => 0.02, 'maxComplaint' => 0.001, 'maxRejection' => 0.02, 'minInbox' => 0.8, 'minDmarcPass' => 0.95,
            'minReadiness' => 80, 'minSentSample' => 4, 'minPlacementSample' => 2, 'parityPoints' => 5,
        ], $r['thresholds']);
        $this->assertStringContainsString('"parityPoints":5}', $res->getContent());           // whole numbers without ".0"
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r['range']['from']);

        [$alpha, $beta] = $r['cohorts'];
        $this->assertSame(
            ['id', 'name', 'kind', 'mailboxes', 'active', 'dailyCapacity', 'domains', 'sending', 'placement', 'readiness', 'checks', 'verdict'],
            array_keys($alpha),
        );
        $this->assertSame(['Alpha', 'manual', 1, 1, 30, 1, 95, 'go'], [$alpha['name'], $alpha['kind'], $alpha['mailboxes'], $alpha['active'], $alpha['dailyCapacity'], $alpha['domains'], $alpha['readiness'], $alpha['verdict']]);
        $this->assertSame(['accepted' => 10, 'deferred' => 0, 'hardBounces' => 0, 'softBounces' => 0, 'complaints' => 0, 'unsubscribes' => 0, 'rejected' => 0], $alpha['sending']);
        $this->assertSame(
            ['resolved' => 2, 'inbox' => 2, 'spam' => 0, 'missing' => 0, 'inboxRate' => 1, 'authAtReceivers' => ['found' => 2, 'spfPass' => 1, 'dkimPass' => 1, 'dmarcPass' => 1]],
            $alpha['placement'],
        );
        $this->assertSame(
            ['key' => 'auth', 'label' => 'SMTP authentication success', 'threshold' => '≥ 98%', 'value' => 1, 'display' => '100.0%', 'sample' => 1, 'minSample' => 1, 'status' => 'pass'],
            $alpha['checks'][0],
        );
        $this->assertSame(['auth', 'hard_bounce', 'complaint', 'rejection', 'inbox', 'dmarc', 'readiness'], array_column($alpha['checks'], 'key'));
        $this->assertSame(['≥ 98%', '≤ 2.0%', '≤ 0.10%', '≤ 2.0%', '≥ 80%', '≥ 95%', '≥ 80/100'], array_column($alpha['checks'], 'threshold'));
        $this->assertSame(['100.0%', '0.00%', '0.000%', '0.00%', '100.0%', '100.0%', '95/100'], array_column($alpha['checks'], 'display'));

        $this->assertSame(['Beta', 1, 1, 60, 'no_go'], [$beta['name'], $beta['mailboxes'], $beta['active'], $beta['readiness'], $beta['verdict']]);
        $this->assertSame([8, 2, 1], [$beta['sending']['accepted'], $beta['sending']['hardBounces'], $beta['sending']['unsubscribes']]);
        $this->assertSame(0.5, $beta['placement']['inboxRate']);
        $betaChecks = array_column($beta['checks'], null, 'key');
        $this->assertSame(['pass', 'fail', 'pass', 'pass', 'fail', 'fail', 'fail'], array_column($beta['checks'], 'status'));
        $this->assertSame(['25.00%', 0.25, 8], [$betaChecks['hard_bounce']['display'], $betaChecks['hard_bounce']['value'], $betaChecks['hard_bounce']['sample']]);
        $this->assertSame(1, $betaChecks['auth']['sample']);                    // the connect-only test did not attempt AUTH

        $this->assertSame([
            'status' => 'ok', 'note' => "Parity = within 5 points of the best cohort's inbox rate.",
            'cohorts' => [
                ['name' => 'Alpha', 'inboxRate' => 1, 'gapPoints' => 0, 'parity' => true],
                ['name' => 'Beta', 'inboxRate' => 0.5, 'gapPoints' => 50, 'parity' => false],
            ],
        ], $r['comparison']);

        $s = $r['scaling'];
        $this->assertSame(['inventory', 'provisioning', 'sending', 'targets', 'recommendations'], array_keys($s));
        $this->assertSame(['mailboxes' => 2, 'active' => 2, 'daily_capacity' => 60, 'slots' => 20, 'per_domain' => 10], $s['inventory']);
        $this->assertSame(['finished' => 0, 'peak_per_hour' => null, 'avg_job_seconds' => null], $s['provisioning']);
        $this->assertSame(18, $s['sending']['acceptedTotal']);
        $this->assertSame(0.6, $s['sending']['avgPerDay']);
        $this->assertSame(['target' => 300, 'additionalMailboxes' => 298, 'additionalDomains' => 28, 'provisioningHours' => null], $s['targets'][0]);
        $this->assertSame([
            'Do not scale Beta: Hard-bounce rate 25.00% (target ≤ 2.0%); Seed inbox placement 50.0% (target ≥ 80%); DMARC pass at receivers 50.0% (target ≥ 95%); Average DNS readiness 60/100 (target ≥ 80/100). Fix these first.',
            'Alpha meets every threshold. Scale in steps (e.g. ×2 mailboxes), re-running placement tests after each step, rather than jumping straight to the target.',
            'Measured volume: 18 accepted over 30 days (≈ 0.6/day) against 60/day of configured capacity (1% used). Volume, not mailbox count, is the constraint right now.',
            'No provisioning runs in this range, so provisioning throughput is not yet measured.',
        ], $s['recommendations']);

        // A range that holds nothing measures nothing.
        $old = $this->getJson('/api/pilot/report?from=2020-01-01&to=2020-02-01T00:00:00.000Z')->assertOk()->json();
        $this->assertSame(['from' => '2020-01-01T00:00:00.000Z', 'to' => '2020-02-01T00:00:00.000Z'], $old['range']);
        $this->assertSame([0, 0, null], [$old['cohorts'][0]['sending']['accepted'], $old['cohorts'][0]['placement']['resolved'], $old['cohorts'][0]['placement']['inboxRate']]);
        $this->assertSame('insufficient_data', $old['cohorts'][0]['verdict']);
        $this->assertSame(['insufficient_data', []], [$old['comparison']['status'], $old['comparison']['cohorts']]);
        $this->assertSame([], $old['placementByLabel']);
        $this->getJson('/api/pilot/report?from=not-a-date')->assertStatus(400)->assertJsonPath('error', 'validation_error');
    }

    public function test_report_downloads_as_markdown_and_csv(): void
    {
        $a = $this->sender('a@alpha.example', 'Alpha');
        DB::table('domains')->where('name', 'alpha.example')->update(['readiness_score' => 95, 'mx_status' => 'pass']);
        DB::table('provisioning_jobs')->insert(array_map(fn (int $i) => [
            'org_id' => $this->orgId, 'mailbox_id' => $this->sender("p$i@alpha.example", 'Alpha'), 'mode' => 'create', 'status' => 'succeeded',
            'started_at' => now()->startOfHour()->subHours(2), 'finished_at' => now()->startOfHour()->subHours(2)->addSeconds(30),
        ], [1, 2]));
        DB::table('email_events')->insert(['org_id' => $this->orgId, 'mailbox_id' => $a, 'domain_id' => DB::table('mailboxes')->where('id', $a)->value('domain_id'), 'type' => 'accepted', 'source' => 'smtp_session', 'occurred_at' => now()->subMinutes(5)]);
        $today = gmdate('Y-m-d');

        $this->getJson('/api/pilot/report.md')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');
        $md = $viewer->get('/api/pilot/report.md')->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=utf-8')
            ->assertHeader('Content-Disposition', "attachment; filename=\"pilot-report-$today.md\"")->getContent();
        $lines = explode("\n", $md);
        $this->assertSame('# Pilot report', $lines[0]);
        $this->assertMatchesRegularExpression('/^Range: \d{4}-\d\d-\d\d → '.$today.' · generated \d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $lines[2]);
        $this->assertSame('> Every figure is computed from recorded events, SMTP tests and seed-inbox checks. "Accepted" means accepted by the sending server; inbox placement comes only from our own seed inboxes.', $lines[4]);
        $this->assertSame(['## Cohorts', '', '| Cohort | Active / total | Accepted | Hard bounce | Complaints | Rejected | Seed inbox | Verdict |', '|---|---|---|---|---|---|---|---|',
            '| Alpha (manual) | 3 / 3 | 1 | 0 | 0 | 0 | — (0) | **insufficient data** |', '', '## Go / no-go checks', '', '### Alpha', '',
            '| Check | Target | Measured | Sample | Result |', '|---|---|---|---|---|',
            '| SMTP authentication success | ≥ 98% | — | 0 (min 20) | insufficient data |',
            '| Hard-bounce rate | ≤ 2.0% | 0.00% | 1 (min 200) | insufficient data |',
            '| Complaint rate | ≤ 0.10% | 0.000% | 1 (min 200) | insufficient data |',
            '| SMTP rejection rate | ≤ 2.0% | 0.00% | 1 (min 200) | insufficient data |',
            '| Seed inbox placement | ≥ 80% | — | 0 (min 30) | insufficient data |',
            '| DMARC pass at receivers | ≥ 95% | — | 0 (min 30) | insufficient data |',
            '| Average DNS readiness | ≥ 80/100 | 95/100 | 1 (min 1) | pass |',
            '', '## Cohort comparison', '', 'Needs at least two cohorts with ≥ 30 resolved placement probes each.', '', '', '## Scaling', '',
        ], array_slice($lines, 6, 27));
        $this->assertStringContainsString('- Measured provisioning throughput peaks at 2 mailboxes/hour; reaching 2,000 mailboxes needs about 998.5h of provisioning plus 199 more domains at 10/domain.', $md);
        $this->assertSame(['| Target | More mailboxes | More domains | Provisioning time (measured rate) |', '|---|---|---|---|',
            '| 300 | 297 | 29 | 148.5 h |', '| 1000 | 997 | 99 | 498.5 h |', '| 2000 | 1997 | 199 | 998.5 h |', ''], array_slice($lines, -6));
        $json = $viewer->getJson('/api/pilot/report')->json('scaling');
        $this->assertSame(['finished' => 2, 'peak_per_hour' => 2, 'avg_job_seconds' => 30], $json['provisioning']);
        $this->assertSame(['peak_per_hour' => 1, 'avg_per_active_hour' => 1, 'active_hours' => 1, 'acceptedTotal' => 1, 'avgPerDay' => 0], $json['sending']);

        $csv = $viewer->get('/api/pilot/report.csv')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
            ->assertHeader('Content-Disposition', "attachment; filename=\"pilot-mailboxs-$today.csv\"")->getContent();     // "mailboxs": the file name the Node API gives
        $this->assertSame([
            'email,provider,domain,status,auth_status,daily_limit,accepted,deferred,hard_bounces,complaints,rejected,unsubscribes,seed_inbox,seed_spam,seed_missing',
            'a@alpha.example,Alpha,alpha.example,active,ok,30,1,0,0,0,0,0,0,0,0',
            'p1@alpha.example,Alpha,alpha.example,active,ok,30,0,0,0,0,0,0,0,0,0',
            'p2@alpha.example,Alpha,alpha.example,active,ok,30,0,0,0,0,0,0,0,0,0',
            '',
        ], explode("\n", $csv));

        $csv = $viewer->get('/api/pilot/report.csv?level=domain')->assertOk()
            ->assertHeader('Content-Disposition', "attachment; filename=\"pilot-domains-$today.csv\"")->getContent();
        $this->assertSame([
            'domain,provider,status,readiness_score,mx_status,spf_status,dkim_status,dmarc_status,active_mailboxes,accepted,hard_bounces,complaints,rejected',
            'alpha.example,Alpha,pending,95,pass,unknown,unknown,unknown,3,1,0,0,0',
            '',
        ], explode("\n", $csv));
        $viewer->get('/api/pilot/report.csv?level=campaign')->assertStatus(400)->assertJsonPath('error', 'validation_error');

        // Nothing to export: a single "empty" header, as before.
        DB::table('organizations')->insert(['name' => 'Empty org']);
        $this->orgId = DB::table('organizations')->where('name', 'Empty org')->value('id');
        $this->assertSame("empty\n", $this->actingAsRole('owner')->get('/api/pilot/report.csv')->assertOk()->getContent());
    }

    // ---------------- Real IMAP (GreenMail) ----------------

    /**
     * Against the GreenMail container of docker-compose (IMAP on greenmail:3143, any login accepted).
     * Skipped when it is not running.
     */
    public function test_real_imap_reader_finds_probes_in_inbox_and_junk_without_marking_them_read(): void
    {
        $socket = @fsockopen('greenmail', 3143, $errno, $errstr, 2);
        if (! $socket) {
            $this->markTestSkipped('GreenMail is not running');
        }
        fclose($socket);
        unset($this->app['pilot.seed_reader']);                               // the real webklex reader
        $host = gethostbyname('greenmail');                                   // an IMAP host must be a full name or an address
        $run = bin2hex(random_bytes(4));                                      // GreenMail keeps state between runs
        $gm = fn (string $user) => Imap::client(['host' => $host, 'port' => 3143, 'user' => $user, 'pass' => 'x']);
        $append = function (string $user, string $folder, string $raw) use ($gm) {
            $c = $gm($user);
            $c->connect();
            if ($folder !== 'INBOX') {
                try {
                    $c->getConnection()->createFolder($folder);
                } catch (\Throwable) {
                    // exists
                }
            }
            $c->getConnection()->appendMessage($folder, $raw);
            $c->disconnect();
        };

        $mailboxId = $this->sender("pilot-$run@pilot.example");
        $seeds = [];
        foreach (['gmail', 'outlook', 'yahoo'] as $label) {
            $seeds[$label] = Placement::createSeed($this->actor(), ['email' => "$label-$run@seed.test", 'providerLabel' => $label, 'imapHost' => $host, 'imapPort' => 3143, 'password' => 'seed-pass'])['id'];
        }
        $append("outlook-$run@seed.test", 'Junk', "From: x@y.z\r\nSubject: old\r\n\r\nold");
        $check = Placement::checkSeedConnection($this->actor(), $seeds['outlook']);
        $this->assertTrue($check['ok'], json_encode($check));
        $this->assertSame(['Junk'], $check['spamFolders']);
        $this->assertContains('INBOX', $check['allFolders']);

        $id = Placement::createPlacementTest($this->actor(), $this->probeInput([$mailboxId], array_values($seeds)))['id'];
        $probe = function (string $label, ?string $folder, string $auth) use ($id, $run, $append) {
            $r = DB::table('placement_results as r')->join('seed_inboxes as s', 's.id', '=', 'r.seed_id')->where('r.test_id', $id)
                ->where('s.email', "$label-$run@seed.test")->first(['r.token', 'r.message_ref']);
            DB::table('messages')->where('id', $r->message_ref)->update(['status' => 'accepted', 'sent_at' => now()]);
            if ($folder) {
                $append("$label-$run@seed.test", $folder, $auth."From: Pilot <pilot-$run@pilot.example>\r\nTo: $label-$run@seed.test\r\nSubject: Quick question\r\nX-MI-Seed-Token: {$r->token}\r\n\r\nHi,\r\nPlacement probe.\r\n");
            }
        };
        $probe('gmail', 'INBOX', self::AUTH_OK);
        $probe('outlook', 'Junk', self::AUTH_BAD);
        $probe('yahoo', null, '');
        $append("gmail-$run@seed.test", 'INBOX', "From: friend@x.example\r\nSubject: Re: hello\r\n\r\nThanks!\r\n");

        $this->assertSame(['pending' => 1, 'done' => false, 'timedOut' => false], Placement::checkPlacement($id));
        $this->assertSame(['pending' => 0, 'done' => true, 'timedOut' => true], Placement::checkPlacement($id, now()->addMinutes(10)));
        $res = Placement::getPlacementTest($this->orgId, $id);
        $by = array_column($res['results'], null, 'provider_label');
        $this->assertSame(['inbox', 'INBOX', 'pass', 'pass', 'pass'], [$by['gmail']['placement'], $by['gmail']['folder'], $by['gmail']['auth_spf'], $by['gmail']['auth_dkim'], $by['gmail']['auth_dmarc']]);
        $this->assertSame(['spam', 'Junk', 'softfail', 'none', 'fail'], [$by['outlook']['placement'], $by['outlook']['folder'], $by['outlook']['auth_spf'], $by['outlook']['auth_dkim'], $by['outlook']['auth_dmarc']]);
        $this->assertSame('missing', $by['yahoo']['placement']);
        $this->assertNull(DB::table('seed_inboxes')->where('id', $seeds['gmail'])->value('last_error'));

        // Read-only: both messages are still in the Gmail seed's INBOX and still unread.
        $c = $gm("gmail-$run@seed.test");
        $c->connect();
        $c->getConnection()->examineFolder('INBOX');
        $flags = $c->getConnection()->flags([1, 2], \Webklex\PHPIMAP\IMAP::ST_MSGN)->validatedData();
        $c->disconnect();
        $this->assertCount(2, $flags);
        foreach ($flags as $f) {
            $this->assertNotContains('\\Seen', (array) $f);
        }

        // A server that cannot be reached is reported, not guessed around.
        DB::table('seed_inboxes')->where('id', $seeds['yahoo'])->update(['imap_port' => 3999]);
        $down = Placement::checkSeedConnection($this->actor(), $seeds['yahoo']);
        $this->assertFalse($down['ok']);
        $this->assertNotSame('', $down['error']);
        $this->assertStringNotContainsString('seed-pass', $down['error']);
        $this->assertSame(mb_substr($down['error'], 0, 500), DB::table('seed_inboxes')->where('id', $seeds['yahoo'])->value('last_error'));
    }
}
