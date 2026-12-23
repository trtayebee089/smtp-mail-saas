<?php

namespace Tests\Feature;

use App\Jobs\RunToolPush;
use App\Services\ToolExport;
use App\Support\SendingTools;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\InsightsFixtures;
use Tests\TestCase;

/** Sending tools: accounts, API push and CSV files. Ports the tool cases of apps/api/test/connect.test.ts. */
class InsightsToolsTest extends TestCase
{
    use InsightsFixtures, RefreshDatabase;

    private const PASSWORD = 'Super-Secret-pass-77';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->makeOrg();
    }

    /** m0 and m1 are ready, m2 has no names, m3 is not verified. @return list<string> */
    private function mailboxes(): array
    {
        $p = $this->makeProvider('Maildoso');
        $d = $this->makeDomain('send.example', $p);
        $ids = [];
        foreach ([['Anna', 'X'], ['Mark', 'Turner'], [null, null], ['Jo', 'Kim']] as $i => [$first, $last]) {
            $ids[] = $this->makeMailbox("m$i@send.example", $d, $p, ['first_name' => $first, 'last_name' => $last,
                'auth_status' => $i < 3 ? 'ok' : 'unknown', 'status' => $i < 3 ? 'active' : 'pending'], self::PASSWORD);
        }

        return $ids;
    }

    public function test_instantly_previews_blockers_pushes_verified_mailboxes_once_and_never_leaks_the_password(): void
    {
        $ids = $this->mailboxes();
        $created = [];
        Http::fake(function (HttpRequest $r) use (&$created) {
            if (! $r->hasHeader('Authorization', 'Bearer inst-key-123456')) {
                return Http::response(['statusCode' => 401, 'error' => 'Unauthorized', 'message' => 'Invalid API key'], 401);
            }
            if ($r->method() === 'GET') {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $items = array_values(array_filter($created, fn ($c) => empty($q['search']) || $c['email'] === $q['search']));

                return Http::response(['items' => array_map(fn ($c) => ['email' => $c['email']], $items)]);
            }
            $b = $r->data();
            if ($b['email'] === 'm1@send.example') {
                return Http::response(['statusCode' => 400, 'error' => 'Bad Request', 'message' => "SMTP login failed for password {$b['smtp_password']}"], 400);
            }
            $created[] = $b;

            return Http::response(['email' => $b['email'], 'provider_code' => 1]);
        });

        $admin = $this->actingAsRole('admin');
        $this->actingAsRole('operator')->postJson('/api/tool-accounts', ['kind' => 'instantly', 'name' => 'Instantly main', 'apiKey' => 'inst-key-123456'])->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $admin->postJson('/api/tool-accounts', ['kind' => 'mailchimp', 'name' => 'Nope', 'apiKey' => 'inst-key-123456'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/tool-accounts', ['kind' => 'instantly', 'name' => 'Short key', 'apiKey' => 'short'])->assertStatus(400);
        $acc = $admin->postJson('/api/tool-accounts', ['kind' => 'instantly', 'name' => 'Instantly main', 'apiKey' => 'inst-key-123456'])->assertOk()->json('id');
        $this->assertTrue(Str::isUuid($acc));
        $cred = DB::table('credentials')->where('kind', 'tool_api_key')->first();
        $this->assertSame('inst-key-123456', Vault::fromConfig()->reveal($cred->id));

        $admin->postJson("/api/tool-accounts/$acc/verify")->assertOk()->assertExactJson(['ok' => true, 'status' => 'API key accepted']);

        $prev = $admin->postJson('/api/tool-push/preview', ['toolAccountId' => $acc, 'mailboxIds' => $ids])->assertOk();
        $prev->assertJsonPath('summary', ['total' => 4, 'ready' => 2, 'already' => 0, 'blocked' => 2])
            ->assertJsonPath('account', ['id' => $acc, 'kind' => 'instantly', 'name' => 'Instantly main']);
        $byEmail = collect($prev->json('items'))->keyBy('email');
        $this->assertStringContainsString('first and last name', $byEmail['m2@send.example']['reason']);
        $this->assertStringContainsString('login not verified', $byEmail['m3@send.example']['reason']);
        $this->assertSame(['id' => $ids[0], 'email' => 'm0@send.example', 'state' => 'ready', 'reason' => null], $byEmail['m0@send.example']);

        $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => $ids])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/tool-push/preview', ['toolAccountId' => $acc])->assertStatus(400)->assertExactJson(['error' => 'bad_request', 'message' => 'Choose mailboxes or a provider']);
        $run = $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => $ids, 'confirm' => true])->assertOk();
        $run->assertJson(['queued' => 2, 'skipped' => 2, 'mode' => 'inline']);
        $runId = $run->json('runId');

        $r = $admin->getJson("/api/tool-push/$runId")->assertOk();
        $r->assertJson(['status' => 'done', 'pushed' => 1, 'failed' => 1, 'total' => 2, 'skipped' => 2, 'account_name' => 'Instantly main', 'kind' => 'instantly', 'started_by' => 'admin@test.local']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r->json('finished_at'));
        $this->assertCount(1, $created);
        $this->assertSame(['email' => 'm0@send.example', 'first_name' => 'Anna', 'last_name' => 'X', 'provider_code' => 1,
            'imap_username' => 'm0@send.example', 'imap_password' => self::PASSWORD, 'imap_host' => 'imap.p.example', 'imap_port' => 993,
            'smtp_username' => 'm0@send.example', 'smtp_password' => self::PASSWORD, 'smtp_host' => 'smtp.p.example', 'smtp_port' => 587, 'daily_limit' => 30], $created[0]);
        $failed = collect($r->json('items'))->firstWhere('email', 'm1@send.example');
        $this->assertSame('failed', $failed['status']);
        $this->assertStringContainsString('[redacted]', $failed['error']);

        // The password and the key are nowhere in our database, audit log or responses.
        $dump = json_encode([DB::table('tool_pushes')->get(), DB::table('tool_push_runs')->get(), DB::table('audit_logs')->get(), DB::table('tool_accounts')->get()])
            .$r->getContent().$admin->getJson('/api/tool-accounts')->getContent().$admin->getJson('/api/tool-push')->getContent().$admin->getJson('/api/audit-logs')->getContent();
        $this->assertStringNotContainsString(self::PASSWORD, $dump);
        $this->assertStringNotContainsString('inst-key-123456', $dump);
        $this->assertSame(['tool_account.create', 'tool_push.start', 'tool_push.finish'], DB::table('audit_logs')->where('action', 'like', 'tool%')->orderBy('id')->pluck('action')->all());
        $finish = json_decode(DB::table('audit_logs')->where('action', 'tool_push.finish')->value('metadata'), true);
        $this->assertEquals(['run' => $runId, 'pushed' => 1, 'already' => 0, 'failed' => 1, 'skipped' => 0, 'pending' => 0], $finish);

        // A second run skips what is already there.
        $admin->postJson('/api/tool-push/preview', ['toolAccountId' => $acc, 'mailboxIds' => $ids])->assertJsonPath('summary.ready', 1)->assertJsonPath('summary.already', 1);
        $admin->getJson('/api/tool-accounts')->assertOk()->assertJsonCount(1)->assertJsonPath('0.mailboxes', 1)->assertJsonPath('0.last_verify_ok', true)
            ->assertJsonPath('0.last_verify_message', 'API key accepted')->assertJsonMissingPath('0.credential_id');
        $admin->getJson('/api/tool-push')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $runId)->assertJsonPath('0.status', 'done');
        $this->assertSame(['skipped' => 'run not found or finished'], ToolExport::runPush($runId));
    }

    public function test_smartlead_keeps_warm_up_off_recognises_duplicates_and_does_not_echo_the_key(): void
    {
        $ids = $this->mailboxes();
        $seen = [];
        Http::fake(function (HttpRequest $r) use (&$seen) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (($q['api_key'] ?? '') !== 'sl-key-abcdef') {
                return Http::response(['message' => 'Invalid API key sl-key-wrong-1'], 401);
            }
            if ($r->method() === 'GET') {
                return Http::response([]);
            }
            $b = $r->data();
            $seen[] = $b;
            if ($b['from_email'] === 'm1@send.example') {
                return Http::response(['error' => 'ACCOUNT_ALREADY_EXIST', 'message' => 'Email account already exists', 'emailAccountId' => 991], 400);
            }

            return Http::response(['ok' => true, 'message' => 'Email account added/updated successfully!', 'emailAccountId' => 1234, 'warmupKey' => 'apple-river-cloud']);
        });
        $admin = $this->actingAsRole('admin');
        $acc = $admin->postJson('/api/tool-accounts', ['kind' => 'smartlead', 'name' => 'Smartlead', 'apiKey' => 'sl-key-abcdef'])->assertOk()->json('id');
        $runId = $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => $ids, 'confirm' => true])->assertOk()->json('runId');
        $items = $admin->getJson("/api/tool-push/$runId")->assertOk()->assertJson(['status' => 'done', 'pushed' => 1, 'already' => 1])->json('items');
        $this->assertSame(['m0@send.example:pushed:1234', 'm1@send.example:exists:991'], array_map(fn ($i) => "{$i['email']}:{$i['status']}:{$i['remote_id']}", $items));
        $this->assertSame(['from_name' => 'Anna X', 'from_email' => 'm0@send.example', 'user_name' => 'm0@send.example', 'password' => self::PASSWORD,
            'smtp_host' => 'smtp.p.example', 'smtp_port' => 587, 'imap_host' => 'imap.p.example', 'imap_port' => 993, 'max_email_per_day' => 30, 'warmup_enabled' => false], $seen[0]);

        // A wrong key: verify says no, stores the reason, and never echoes the key.
        $admin->putJson("/api/tool-accounts/$acc/key", ['apiKey' => 'sl-key-wrong-1'])->assertOk()->assertExactJson(['ok' => true]);
        $bad = $admin->postJson("/api/tool-accounts/$acc/verify")->assertOk()->assertJsonPath('ok', false);
        $this->assertSame('Smartlead rejected the API key (401)', $bad->json('error'));
        $this->assertStringNotContainsString('sl-key', $bad->getContent().$admin->getJson('/api/tool-accounts')->getContent());
        $this->assertSame(0, (int) DB::table('tool_accounts')->value('last_verify_ok'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'tool_account.key_rotate')->count());

        // Deleting the account removes its key from the vault and its runs.
        $this->actingAsRole('operator')->deleteJson("/api/tool-accounts/$acc")->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $admin->deleteJson("/api/tool-accounts/$acc")->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, DB::table('credentials')->where('kind', 'tool_api_key')->count());
        $this->assertSame(0, DB::table('tool_push_runs')->count());
        $admin->deleteJson("/api/tool-accounts/$acc")->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Tool account not found']);
        $admin->postJson('/api/tool-accounts/'.Str::uuid().'/verify')->assertStatus(404);
        $admin->getJson('/api/tool-push/'.Str::uuid())->assertStatus(404)->assertJsonPath('message', 'Push run not found');
        $admin->getJson('/api/tool-push/nope')->assertStatus(400);
    }

    public function test_a_run_of_more_than_five_mailboxes_is_queued_and_nothing_ready_is_refused(): void
    {
        $p = $this->makeProvider();
        $d = $this->makeDomain('big.example', $p);
        for ($i = 0; $i < 6; $i++) {
            $this->makeMailbox("b$i@big.example", $d, $p, ['first_name' => 'A', 'last_name' => 'B', 'auth_status' => 'ok', 'status' => 'active']);
        }
        $blocked = $this->makeMailbox('nopw@big.example', $d, $p, ['first_name' => 'A', 'last_name' => 'B', 'auth_status' => 'ok', 'status' => 'active'], null);
        $admin = $this->actingAsRole('admin');
        $acc = $admin->postJson('/api/tool-accounts', ['kind' => 'instantly', 'name' => 'Main', 'apiKey' => 'inst-key-123456'])->json('id');

        $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => [$blocked], 'confirm' => true])->assertStatus(400)
            ->assertJsonPath('message', 'None of these mailboxes can be sent: see the reasons in the preview');
        $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => [(string) Str::uuid()], 'confirm' => true])->assertStatus(400)->assertJsonPath('message', 'No mailboxes match');
        $admin->postJson('/api/tool-push/preview', ['toolAccountId' => (string) Str::uuid(), 'providerId' => $p])->assertStatus(404);

        Queue::fake();
        $run = $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'providerId' => $p, 'confirm' => true])->assertOk()->assertJson(['queued' => 6, 'skipped' => 1, 'mode' => 'queued']);
        Queue::assertPushed(RunToolPush::class, fn (RunToolPush $j) => $j->runId === $run->json('runId') && $j->tries === 3);
        $admin->getJson('/api/tool-push/'.$run->json('runId'))->assertJson(['status' => 'queued', 'total' => 6, 'pushed' => 0, 'finished_at' => null]);
        Http::assertNothingSent();
    }

    public function test_without_a_reachable_tool_nothing_is_reported_as_pushed(): void
    {
        $ids = $this->mailboxes();
        Http::fake(fn () => Http::failedConnection('cURL error 6: Could not resolve host for https://api.instantly.ai/api/v2/accounts?search=x'));
        $admin = $this->actingAsRole('admin');
        $acc = $admin->postJson('/api/tool-accounts', ['kind' => 'instantly', 'name' => 'Main', 'apiKey' => 'inst-key-123456'])->json('id');
        $v = $admin->postJson("/api/tool-accounts/$acc/verify")->assertOk()->assertJsonPath('ok', false)->json('error');
        $this->assertStringStartsWith('Instantly request failed: ', $v);
        $this->assertStringNotContainsString('https://', $v);
        $runId = $admin->postJson('/api/tool-push', ['toolAccountId' => $acc, 'mailboxIds' => $ids, 'confirm' => true])->assertOk()->json('runId');
        $admin->getJson("/api/tool-push/$runId")->assertJson(['status' => 'done', 'pushed' => 0, 'failed' => 2]);
    }

    public function test_a_429_is_retried_after_the_wait_the_tool_asks_for(): void
    {
        Http::fake(['*' => Http::sequence()->push(['message' => 'slow down'], 429, ['Retry-After' => '2'])->push(['items' => []], 200)]);
        $this->assertSame('API key accepted', SendingTools::defaultToolFactory('instantly', 'inst-key-123456')->verify());
        Sleep::assertSleptTimes(1);
        Http::assertSentCount(2);
        $this->assertSame('a [redacted] b', SendingTools::scrub('a secret-value b', ['secret-value', 'abc']));
        $this->assertSame(500, strlen(SendingTools::scrub(str_repeat('x', 900), [])));
    }

    public function test_csv_layouts_match_the_files_maildoso_produces_with_passwords_empty_by_default(): void
    {
        $ids = $this->mailboxes();
        $inst = ToolExport::exportToolCsv($this->orgId, 'instantly', ['mailboxIds' => $ids]);
        $lines = explode("\n", trim($inst['csv']));
        $this->assertSame('Email,First Name,Last Name,IMAP Username,IMAP Password,IMAP Host,IMAP Port,SMTP Username,SMTP Password,SMTP Host,SMTP Port,Daily Limit,Warmup Enabled,Warmup Limit,Warmup Increment', $lines[0]);
        $this->assertSame('m0@send.example,Anna,X,m0@send.example,,imap.p.example,993,m0@send.example,,smtp.p.example,587,30,FALSE,80,4', $lines[1]);
        $this->assertSame('m2@send.example,,,m2@send.example,,imap.p.example,993,m2@send.example,,smtp.p.example,587,30,FALSE,80,4', $lines[3]);
        $sl = ToolExport::exportToolCsv($this->orgId, 'smartlead', []);
        $this->assertSame('from_name,from_email,user_name,password,smtp_host,smtp_port,imap_user_name,imap_password,imap_host,imap_port,custom_tracking_url,max_email_per_day,warmup_enabled,total_warmup_per_day,daily_rampup,reply_rate_percentage,bcc,signature,different_reply_to_address', explode("\n", $sl['csv'])[0]);
        $this->assertSame('Anna X,m0@send.example,m0@send.example,,smtp.p.example,587,m0@send.example,,imap.p.example,993,,30,FALSE,50,50,30,,,', explode("\n", $sl['csv'])[1]);
        $this->assertCount(15, ToolExport::TOOL_CSV_HEADERS['instantly']);
        $this->assertCount(19, ToolExport::TOOL_CSV_HEADERS['smartlead']);
        $this->assertSame(4, $sl['count']);
        $this->assertStringNotContainsString("\r", $inst['csv']);
        $this->assertStringNotContainsString(self::PASSWORD, $inst['csv'].$sl['csv']);
        $this->assertSame(0, $inst['withPassword'] + $sl['withPassword']);
    }

    public function test_passwords_are_included_only_when_asked_in_both_password_columns(): void
    {
        $ids = $this->mailboxes();
        DB::table('mailboxes')->where('id', $ids[1])->update(['status' => 'disabled']);
        $sl = ToolExport::exportToolCsv($this->orgId, 'smartlead', ['mailboxIds' => array_slice($ids, 0, 2)], ['includePasswords' => true]);
        $row = explode(',', explode("\n", trim($sl['csv']))[1]);
        $this->assertSame(['Anna X', 'm0@send.example', 'm0@send.example', self::PASSWORD], array_slice($row, 0, 4));
        $this->assertSame(self::PASSWORD, $row[7]);
        $this->assertSame(1, $sl['withPassword']);
        $this->assertSame(1, $sl['count']);                        // a disabled mailbox is left out of the file with passwords
    }

    public function test_the_password_export_route_is_owner_only_needs_the_typed_confirmation_is_not_cached_and_logs_no_password(): void
    {
        $ids = $this->mailboxes();
        $url = '/api/mailboxes/export/instantly.csv';
        $this->postJson($url, ['confirm' => 'INCLUDE PASSWORDS'])->assertStatus(401);
        $this->actingAsRole('admin')->postJson($url, ['confirm' => 'INCLUDE PASSWORDS'])->assertStatus(403)->assertJsonPath('message', 'Requires owner role');
        $owner = $this->actingAsRole('owner');
        $owner->postJson($url, ['confirm' => 'yes'])->assertStatus(400)->assertExactJson(['error' => 'bad_request', 'message' => 'Type "INCLUDE PASSWORDS" to include passwords']);
        $owner->postJson($url, [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->postJson('/api/mailboxes/export/mailchimp.csv', ['confirm' => 'INCLUDE PASSWORDS'])->assertStatus(404);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'like', 'mailbox.export%')->count());

        $ok = $owner->postJson($url, ['confirm' => 'INCLUDE PASSWORDS', 'ids' => array_slice($ids, 0, 3)])->assertOk();
        $this->assertSame('no-store, private', $ok->headers->get('Cache-Control'));   // Symfony appends "private"; still never stored
        $this->assertSame('text/csv; charset=utf-8', strtolower($ok->headers->get('Content-Type')));
        $this->assertSame('attachment; filename="mailboxes-instantly-with-passwords-'.gmdate('Y-m-d').'.csv"', $ok->headers->get('Content-Disposition'));
        $this->assertStringContainsString('m0@send.example,Anna,X,m0@send.example,'.self::PASSWORD.',imap.p.example,993,m0@send.example,'.self::PASSWORD.',smtp.p.example,587,30,FALSE,80,4', $ok->getContent());

        $plain = $this->actingAsRole('viewer')->get("$url?status=active&ids={$ids[0]},junk")->assertOk();
        $this->assertStringNotContainsString(self::PASSWORD, $plain->getContent());
        $this->assertCount(2, explode("\n", trim($plain->getContent())));
        $this->assertSame('attachment; filename="mailboxes-instantly-'.gmdate('Y-m-d').'.csv"', $plain->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $plain->headers->get('Cache-Control'));
        $this->get('/api/mailboxes/export/smartlead.csv')->assertOk();
        $this->get('/api/mailboxes/export/other.csv')->assertStatus(404);

        $logs = DB::table('audit_logs')->where('action', 'like', 'mailbox.export%')->orderBy('id')->get();
        $this->assertSame(['mailbox.export_with_passwords', 'mailbox.export', 'mailbox.export'], $logs->pluck('action')->all());
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($logs));
        $this->assertEquals(['format' => 'instantly', 'rows' => 3, 'withPassword' => '[redacted]', 'filter' => ['providerId' => null, 'status' => null, 'ids' => 3]], json_decode($logs[0]->metadata, true));
        $this->assertEquals(['format' => 'instantly', 'rows' => 1, 'passwords' => '[redacted]'], json_decode($logs[1]->metadata, true));
    }

    public function test_the_password_export_is_limited_to_ten_requests_per_hour(): void
    {
        $this->mailboxes();
        $owner = $this->actingAsRole('owner');
        for ($i = 0; $i < 10; $i++) {
            $owner->postJson('/api/mailboxes/export/smartlead.csv', ['confirm' => 'INCLUDE PASSWORDS'])->assertOk();
        }
        $owner->postJson('/api/mailboxes/export/smartlead.csv', ['confirm' => 'INCLUDE PASSWORDS'])->assertStatus(429)
            ->assertExactJson(['error' => 'request_error', 'message' => 'Rate limit exceeded, retry in 1 hour']);
        $this->assertSame(10, DB::table('audit_logs')->where('action', 'mailbox.export_with_passwords')->count());
        $owner->get('/api/mailboxes/export/smartlead.csv')->assertOk();           // the file without passwords is not limited by it
    }
}
