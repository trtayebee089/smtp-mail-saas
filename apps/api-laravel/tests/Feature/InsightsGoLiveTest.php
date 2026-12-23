<?php

namespace Tests\Feature;

use App\Jobs\WarmupSweep;
use App\Services\Readiness;
use App\Services\Warmup;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\InsightsFixtures;
use Tests\TestCase;

/** Go-live checklist and warm-up ramp. Ports apps/api/test/golive.test.ts and the go-live part of productMode.test.ts. */
class InsightsGoLiveTest extends TestCase
{
    use InsightsFixtures, RefreshDatabase;

    private string $providerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        Http::preventStrayRequests();
        $this->makeOrg();
    }

    /** @return list<string> ids of n active, verified mailboxes on a manual provider */
    private function setupMailboxes(int $n = 2): array
    {
        $this->providerId = $this->makeProvider('Existing');
        $d = $this->makeDomain('ramp.example', $this->providerId);
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->makeMailbox("s$i@ramp.example", $d, $this->providerId, ['status' => 'active', 'sending_status' => 'enabled', 'auth_status' => 'ok']);
        }

        return $ids;
    }

    private function events(string $mailboxId, string $type, int $n, int $daysAgo = 1): void
    {
        DB::table('email_events')->insert(array_fill(0, $n, ['org_id' => $this->orgId, 'mailbox_id' => $mailboxId, 'type' => $type, 'source' => 'smtp_session', 'occurred_at' => now('UTC')->subDays($daysAgo)]));
    }

    private function makeDue(array $ids): void
    {
        DB::table('mailboxes')->whereIn('id', $ids)->update(['warmup_last_step_date' => DB::raw('UTC_DATE() - INTERVAL 1 DAY')]);
    }

    private function mb(string $id): array
    {
        return (array) DB::table('mailboxes')->where('id', $id)->first(['daily_limit', 'warmup_status']);
    }

    // ---------- warm-up decision rules ----------

    public function test_warm_up_decision_rules(): void
    {
        $m = ['status' => 'active', 'sending_status' => 'enabled', 'daily_limit' => 10, 'warmup_increment' => 5, 'warmup_target' => 30];
        $h = fn (array $o = []) => ['accepted' => 40, 'hard' => 0, 'complaints' => 0, 'peakDay' => 8, ...$o];

        $step = Warmup::decideStep($m, $h());
        $this->assertSame(['action' => 'step', 'next' => 15, 'note' => 'Raised 10 → 15/day (7d: 40 accepted, 0 hard bounces, 0 complaints)'], $step);
        $done = Warmup::decideStep([...$m, 'daily_limit' => 28], $h(['peakDay' => 20]));
        $this->assertSame(['complete', 30], [$done['action'], $done['next']]);                       // never overshoots
        $this->assertSame('Held: hard bounces 7.5% over 7 days (limit 2.0%)', Warmup::decideStep($m, $h(['hard' => 3]))['note']);
        $this->assertSame('Held: complaints 2.50% over 7 days (limit 0.10%)', Warmup::decideStep($m, $h(['complaints' => 1]))['note']);
        // Rates are ignored until there is a sample, but real use is still needed.
        $this->assertSame('step', Warmup::decideStep($m, $h(['accepted' => 5, 'hard' => 2, 'peakDay' => 5]))['action']);
        $this->assertSame('Held: busiest day since last step was 4, under half of the 10/day limit', Warmup::decideStep($m, $h(['peakDay' => 4]))['note']);
        $this->assertSame(['action' => 'hold', 'note' => 'Held: sending is paused'], Warmup::decideStep([...$m, 'sending_status' => 'paused'], $h()));
        $this->assertSame(['action' => 'hold', 'note' => 'Held: mailbox is warning'], Warmup::decideStep([...$m, 'status' => 'warning'], $h()));
    }

    public function test_the_ramp_starts_low_steps_once_per_day_on_healthy_use_holds_on_bounces_and_stops(): void
    {
        [$good, $bad] = $this->setupMailboxes();
        $a = $this->ownerActor();
        $this->assertSame(['updated' => 2, 'skipped' => 0], Warmup::startWarmup($a, ['mailboxIds' => [$good, $bad], 'startLimit' => 5, 'increment' => 5, 'target' => 12]));
        $this->assertSame(['daily_limit' => 5, 'warmup_status' => 'ramping'], $this->mb($good));
        $this->assertSame('Started at 5/day', DB::table('mailboxes')->where('id', $good)->value('warmup_note'));

        // Started today → not due yet.
        $this->assertSame(['stepped' => 0, 'completed' => 0, 'held' => 0], Warmup::runWarmupSweep());

        $this->makeDue([$good, $bad]);
        $this->events($good, 'accepted', 3);                         // 3 ≥ half of 5
        $this->events($bad, 'accepted', 25);
        $this->events($bad, 'hard_bounce', 3);                       // 12% > 2%
        $this->assertSame(['stepped' => 1, 'completed' => 0, 'held' => 1], Warmup::runWarmupSweep());
        $this->assertSame(['daily_limit' => 10, 'warmup_status' => 'ramping'], $this->mb($good));
        $this->assertSame(['daily_limit' => 5, 'warmup_status' => 'held'], $this->mb($bad));
        $this->assertStringContainsString('hard bounces 12.0%', DB::table('mailboxes')->where('id', $bad)->value('warmup_note'));

        // Same day again: idempotent. The queued job does the same thing.
        $this->assertSame(['stepped' => 0, 'completed' => 0, 'held' => 0], Warmup::runWarmupSweep());

        // Next day: good reaches the target (10 + 5 capped at 12).
        $this->makeDue([$good]);
        $this->events($good, 'accepted', 6, 0);
        WarmupSweep::dispatch();
        $this->assertSame(['daily_limit' => 12, 'warmup_status' => 'complete'], $this->mb($good));
        $steps = DB::table('audit_logs')->where('action', 'warmup.step')->orderBy('id')->get();
        $this->assertCount(2, $steps);
        $this->assertSame(['system', $good], [$steps[0]->actor_label, $steps[0]->target_id]);
        $this->assertSame(12, json_decode($steps[1]->metadata, true)['to']);

        $this->assertSame(['updated' => 1], Warmup::stopWarmup($a, [$bad]));
        $this->assertSame('Stopped by operator; limit kept at 5/day', DB::table('mailboxes')->where('id', $bad)->value('warmup_note'));
        $o = Warmup::warmupOverview($this->orgId);
        $this->assertEquals(['complete' => 1, 'stopped' => 1], (array) $o['counts']);
        $this->assertCount(1, $o['mailboxes']);
        $this->assertSame(['s0@ramp.example', 'complete', 12, 12, 5, 1, 'Existing'], [$o['mailboxes'][0]['email'], $o['mailboxes'][0]['warmup_status'], $o['mailboxes'][0]['daily_limit'],
            $o['mailboxes'][0]['warmup_target'], $o['mailboxes'][0]['warmup_increment'], $o['mailboxes'][0]['warmup_every_days'], $o['mailboxes'][0]['provider']]);
        $this->assertSame(gmdate('Y-m-d').'T00:00:00.000Z', $o['mailboxes'][0]['warmup_last_step_date']);
    }

    public function test_the_plan_is_validated(): void
    {
        $ids = $this->setupMailboxes(1);
        $a = $this->ownerActor();
        $msg = function (array $in) use ($a, $ids) {
            try {
                Warmup::startWarmup($a, ['mailboxIds' => $ids, 'startLimit' => 5, 'increment' => 5, 'target' => 10, ...$in]);
            } catch (ApiError $e) {
                return $e->getMessage();
            }

            return null;
        };
        $this->assertSame('Target must be between the start limit and 2000', $msg(['startLimit' => 20]));
        $this->assertSame('Start limit must be at least 1', $msg(['startLimit' => 0]));
        $this->assertSame('Increment must be at least 1', $msg(['increment' => 0]));
        $this->assertSame('Step interval must be 1–30 days', $msg(['everyDays' => 31]));
        $this->assertSame('Select at least one mailbox', $msg(['mailboxIds' => []]));
        $this->assertSame('none', DB::table('mailboxes')->value('warmup_status'));
    }

    // ---------- routes and product mode ----------

    public function test_mailbox_mode_hides_go_live_and_warm_up_and_keeps_the_tool_and_dashboard_routes(): void
    {
        foreach (['/api/golive', '/api/warmup'] as $url) {
            $this->getJson($url)->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Route not found']);   // before any sign-in check
        }
        $owner = $this->actingAsRole('owner');
        foreach (['/api/golive', '/api/warmup'] as $url) {
            $owner->getJson($url)->assertStatus(404);
        }
        $owner->postJson('/api/warmup/start', ['startLimit' => 5, 'increment' => 5, 'target' => 10])->assertStatus(404);
        $owner->postJson('/api/warmup/stop', ['mailboxIds' => [(string) Str::uuid()]])->assertStatus(404);
        foreach (['/api/tool-accounts', '/api/tool-push', '/api/audit-logs', '/api/capacity', '/api/mailboxes/export/instantly.csv'] as $url) {
            $owner->get($url)->assertStatus(200);
        }

        config(['mailinfra.product_mode' => 'full']);
        $owner = $this->actingAsRole('owner');
        $owner->getJson('/api/golive')->assertStatus(200);
        $owner->getJson('/api/warmup')->assertStatus(200)->assertExactJson(['counts' => [], 'mailboxes' => []]);
        $this->assertStringContainsString('"counts":{}', $owner->getJson('/api/warmup')->getContent());
    }

    public function test_warm_up_routes_need_an_operator_and_start_by_mailboxes_or_by_provider(): void
    {
        config(['mailinfra.product_mode' => 'full']);
        [$one, $two] = $this->setupMailboxes();
        $plan = ['startLimit' => 5, 'increment' => 5, 'target' => 20];
        $this->actingAsRole('viewer')->postJson('/api/warmup/start', [...$plan, 'mailboxIds' => [$one]])->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/warmup/start', [...$plan, 'startLimit' => '5', 'mailboxIds' => [$one]])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/warmup/start', [...$plan, 'increment' => 501, 'mailboxIds' => [$one]])->assertStatus(400);
        $op->postJson('/api/warmup/start', [...$plan, 'mailboxIds' => ['nope']])->assertStatus(400);
        $op->postJson('/api/warmup/start', $plan)->assertStatus(400)->assertExactJson(['error' => 'bad_request', 'message' => 'Select at least one mailbox']);
        $op->postJson('/api/warmup/start', [...$plan, 'target' => 2, 'mailboxIds' => [$one]])->assertStatus(400)->assertJsonPath('message', 'Target must be between the start limit and 2000');

        $op->postJson('/api/warmup/start', [...$plan, 'mailboxIds' => [$one, (string) Str::uuid()], 'everyDays' => 2])->assertOk()->assertExactJson(['updated' => 1, 'skipped' => 1]);
        $this->assertSame(2, (int) DB::table('mailboxes')->where('id', $one)->value('warmup_every_days'));
        // By provider: every active mailbox without a ramp, so only the second one.
        $op->postJson('/api/warmup/start', [...$plan, 'providerId' => $this->providerId])->assertOk()->assertExactJson(['updated' => 1, 'skipped' => 0]);
        $op->postJson('/api/warmup/start', [...$plan, 'providerId' => $this->providerId])->assertStatus(400)->assertJsonPath('message', 'This provider has no active mailboxes without a ramp');
        $meta = json_decode(DB::table('audit_logs')->where('action', 'warmup.start')->orderBy('id')->value('metadata'), true);
        $this->assertEquals(['mailboxes' => 1, 'startLimit' => 5, 'increment' => 5, 'target' => 20, 'everyDays' => 2], $meta);

        $list = $this->actingAsRole('viewer')->getJson('/api/warmup')->assertOk()->assertJsonPath('counts', ['ramping' => 2])->assertJsonCount(2, 'mailboxes');
        $this->assertSame(['id', 'email', 'status', 'daily_limit', 'warmup_status', 'warmup_target', 'warmup_increment', 'warmup_every_days', 'warmup_started_at', 'warmup_last_step_date', 'warmup_note', 'provider'], array_keys($list->json('mailboxes.0')));
        $this->postJson('/api/warmup/stop', ['mailboxIds' => [$one]])->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/warmup/stop', ['mailboxIds' => []])->assertStatus(400);
        $op->postJson('/api/warmup/stop', ['mailboxIds' => [$one, $two]])->assertOk()->assertExactJson(['updated' => 2]);
        $op->postJson('/api/warmup/stop', ['mailboxIds' => [$one]])->assertOk()->assertExactJson(['updated' => 0]);
    }

    // ---------- go-live checklist ----------

    /** @return array<string, string> item id => status */
    private function statuses(array $r): array
    {
        $out = [];
        foreach ($r['groups'] as $g) {
            foreach ($g['items'] as $i) {
                $out[$i['id']] = $i['status'];
            }
        }

        return $out;
    }

    private function item(array $r, string $id): array
    {
        return collect($r['groups'])->flatMap(fn ($g) => $g['items'])->firstWhere('id', $id);
    }

    public function test_an_empty_setup_is_not_ready_and_says_why_from_real_data_only(): void
    {
        config(['mailinfra.product_mode' => 'full']);
        $this->getJson('/api/golive')->assertStatus(401);
        $this->getJson('/api/warmup')->assertStatus(401);
        $r = $this->actingAsRole('viewer')->getJson('/api/golive')->assertOk()->json();
        $this->assertFalse($r['ready']);
        $s = $this->statuses($r);
        foreach (['public_url' => 'fail', 'cohort_existing' => 'fail', 'cohort_own' => 'fail', 'auth' => 'fail', 'dns' => 'fail', 'seeds' => 'fail', 'worker' => 'fail', 'suppressions' => 'warn', 'blocklists' => 'warn', 'prod_mode' => 'warn'] as $id => $status) {
            $this->assertSame($status, $s[$id], $id);
        }
        $this->assertSame(['public', 'cohorts', 'dns', 'measurement', 'ops'], array_column($r['groups'], 'id'));
        $this->assertEquals(array_count_values($s), array_filter($r['counts']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r['checkedAt']);
        $this->assertStringStartsWith('PUBLIC_BASE_URL is http://localhost', $this->item($r, 'public_url')['detail']);
        $this->assertSame(['label' => 'Add provider', 'href' => '/providers'], $this->item($r, 'cohort_own')['action']);
        // No worker heartbeat yet: reported as not running, never as passing.
        $this->assertStringStartsWith('No queue worker has run a job in the last 5 minutes', $this->item($r, 'worker')['detail']);
        Http::assertNothingSent();
    }

    public function test_it_checks_the_public_host_answers_and_does_not_expose_the_admin_api(): void
    {
        $calls = [];
        $ok = Readiness::goLiveReadiness($this->orgId, ['publicBaseUrl' => 'https://unsub.example.com', 'sendWorkers' => fn () => 2,
            'httpStatus' => function (string $u) use (&$calls) {
                $calls[] = $u;

                return str_ends_with($u, '/health/live') ? 200 : 404;
            }]);
        $s = $this->statuses($ok);
        $this->assertSame(['pass', 'pass', 'pass'], [$s['public_url'], $s['public_admin_hidden'], $s['worker']]);
        $this->assertSame(['https://unsub.example.com/health/live', 'https://unsub.example.com/api/auth/me'], $calls);
        $this->assertSame('https://unsub.example.com answers over HTTPS.', $this->item($ok, 'public_url')['detail']);

        $exposed = Readiness::goLiveReadiness($this->orgId, ['publicBaseUrl' => 'https://unsub.example.com', 'sendWorkers' => fn () => 1, 'httpStatus' => fn ($u) => str_ends_with($u, '/health/live') ? 200 : 401]);
        $this->assertSame('warn', $this->statuses($exposed)['public_admin_hidden']);
        $down = Readiness::goLiveReadiness($this->orgId, ['publicBaseUrl' => 'https://unsub.example.com', 'sendWorkers' => fn () => throw new RuntimeException('cache down'), 'httpStatus' => fn () => throw new RuntimeException('ECONNREFUSED')]);
        $this->assertSame('fail', $this->statuses($down)['public_url']);
        $this->assertSame('https://unsub.example.com/health/live did not answer 200 (ECONNREFUSED). Unsubscribe links would fail.', $this->item($down, 'public_url')['detail']);
        $this->assertSame(['fail', 'Could not read the worker heartbeat.'], [$this->item($down, 'worker')['status'], $this->item($down, 'worker')['detail']]);

        // The real probe goes through Laravel's HTTP client, without following redirects.
        Http::fake(['https://unsub.example.com/health/live' => Http::response(['ok' => true]), 'https://unsub.example.com/api/auth/me' => Http::response('', 403)]);
        config(['mailinfra.public_base_url' => 'https://unsub.example.com', 'mailinfra.unsubscribe_secret' => str_repeat('s', 32)]);
        $real = $this->statuses(Readiness::goLiveReadiness($this->orgId));
        $this->assertSame(['pass', 'warn', 'pass'], [$real['public_url'], $real['public_admin_hidden'], $real['unsub_secret']]);
        Http::assertSentCount(2);
    }

    public function test_it_reflects_cohorts_the_own_mail_server_check_and_blocklist_listings(): void
    {
        $this->setupMailboxes(2);
        $own = $this->makeProvider('Own MTA', 'dovecot_sql', ['smtp_host' => 'mail1.example.com',
            'server_check' => json_encode(['ready' => false, 'checks' => [['id' => 'open_relay', 'label' => 'Not an open relay', 'status' => 'fail']]]), 'server_checked_at' => now()]);
        DB::table('reputation_checks')->insert(['org_id' => $this->orgId, 'target_type' => 'domain', 'target' => 'ramp.example', 'list' => 'dbl.spamhaus.org', 'status' => 'listed', 'response' => 'x']);
        $r = Readiness::goLiveReadiness($this->orgId, ['sendWorkers' => fn () => 1]);
        $s = $this->statuses($r);
        $this->assertSame('warn', $s['cohort_existing']);            // 2 active, below the pilot minimum
        $this->assertSame('2 active of 2 mailboxes in Existing (pilot minimum 20).', $this->item($r, 'cohort_existing')['detail']);
        $this->assertSame('pass', $s['auth']);
        $this->assertSame('2 of 2 tested mailboxes log in (100%; target 98%).', $this->item($r, 'auth')['detail']);
        $this->assertSame('fail', $s["mta_$own"]);
        $this->assertSame('Not ready: Not an open relay.', $this->item($r, "mta_$own")['detail']);
        $this->assertSame('fail', $s['ptr']);
        $this->assertSame('fail', $s['blocklists']);
        $this->assertSame('1 active listing(s). Fix and request delisting before sending.', $this->item($r, 'blocklists')['detail']);
        $this->assertSame('warn', $s['warmup']);
        $this->assertSame('warn', $s['cohort_own']);
        $this->assertSame('fail', $s['dns']);
        $this->assertSame('0 of 1 domains with mailboxes are ready; average readiness —/100 (minimum 80).', $this->item($r, 'dns')['detail']);

        // A passed server check goes stale after 7 days; a checked IP is named with its state.
        DB::table('providers')->where('id', $own)->update(['server_check' => json_encode(['ready' => true, 'checks' => []]), 'server_checked_at' => now()->subDays(9)]);
        DB::table('sending_ips')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'ip' => '203.0.113.7', 'provider_id' => $own, 'fcrdns_ok' => true]);
        DB::table('sending_ips')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'ip' => '203.0.113.8', 'provider_id' => $own]);
        $r = Readiness::goLiveReadiness($this->orgId, ['sendWorkers' => fn () => 1]);
        $this->assertSame(['warn', 'Passed 9 days ago; re-run after any change.'], [$this->item($r, "mta_$own")['status'], $this->item($r, "mta_$own")['detail']]);
        $this->assertSame(['fail', '203.0.113.7: ok · 203.0.113.8: not checked'], [$this->item($r, 'ptr')['status'], $this->item($r, 'ptr')['detail']]);
    }
}
