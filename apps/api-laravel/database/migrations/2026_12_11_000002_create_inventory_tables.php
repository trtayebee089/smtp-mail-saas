<?php

use App\Support\Database\Cols;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Providers, DNS accounts, domains, mailboxes, provisioning and SMTP tests.
 * Final column set of 001_init + the ALTERs in 002, 004, 005, 006, 007 and 008.
 */
return new class extends Migration
{
    public function up(): void
    {
        // kind: manual | maildoso | dovecot_sql. smtp_security: ssl | starttls | none
        Schema::create('providers', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('kind', 32);
            Cols::jsonObject($t, 'config');                         // non-secret settings only
            $t->foreignUuid('secret_credential_id')->nullable()->constrained('credentials');
            $t->string('smtp_host', 255)->nullable();
            $t->integer('smtp_port')->nullable();
            $t->string('smtp_security', 16)->nullable();
            $t->string('imap_host', 255)->nullable();
            $t->integer('imap_port')->nullable();
            $t->integer('connect_timeout_ms')->default(10000);
            $t->integer('auth_timeout_ms')->default(10000);
            $t->integer('default_daily_limit')->default(30);
            $t->integer('domain_daily_limit')->nullable();
            $t->integer('max_mailboxes_per_domain')->default(10);
            Cols::jsonArray($t, 'expected_mx');
            $t->string('spf_include', 255)->nullable();
            Cols::jsonArray($t, 'dkim_selectors');
            $t->boolean('enabled')->default(true);
            Cols::at($t, 'last_health_at');
            $t->boolean('last_health_ok')->nullable();
            $t->text('last_health_message')->nullable();
            $t->json('server_check')->nullable();                 // 005: last mail-server deployment check
            Cols::at($t, 'server_checked_at');
            Cols::createdAt($t);
            Cols::updatedAt($t);
            $t->unique(['org_id', 'name']);
        });
        Cols::check('providers', 'smtp_port', 'smtp_port BETWEEN 1 AND 65535');
        Cols::check('providers', 'imap_port', 'imap_port BETWEEN 1 AND 65535');
        Cols::check('providers', 'default_daily_limit', 'default_daily_limit >= 0');
        Cols::check('providers', 'domain_daily_limit', 'domain_daily_limit >= 0');
        Cols::check('providers', 'max_mailboxes_per_domain', 'max_mailboxes_per_domain > 0');

        // 004. Writes stay off until an owner enables them.
        Schema::create('dns_accounts', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('kind', 32)->default('cloudflare');
            $t->foreignUuid('credential_id')->nullable()->constrained('credentials');
            $t->boolean('allow_writes')->default(false);
            Cols::at($t, 'last_verified_at');
            $t->boolean('last_verify_ok')->nullable();
            $t->text('last_verify_message')->nullable();
            Cols::createdAt($t);
            $t->unique(['org_id', 'name']);
        });

        // status: pending | configuring | active | warning | suspended | failed
        // provisioning_status: not_started | in_progress | complete | partial | failed
        // *_status (checks): unknown | pass | warn | fail | pending
        Schema::create('domains', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('registrar', 255)->nullable();
            $t->string('dns_provider', 255)->nullable();
            $t->foreignUuid('provider_id')->nullable()->constrained('providers');
            $t->string('external_id', 255)->nullable();
            $t->integer('mailbox_capacity')->default(10);
            $t->string('status', 32)->default('pending');
            $t->string('provisioning_status', 32)->default('not_started');
            $t->string('spf_status', 16)->default('unknown');
            $t->string('dkim_status', 16)->default('unknown');
            $t->string('dmarc_status', 16)->default('unknown');
            $t->string('mx_status', 16)->default('unknown');
            $t->string('dkim_selector', 255)->nullable();
            $t->integer('readiness_score')->nullable();
            Cols::at($t, 'dns_verified_at');
            Cols::at($t, 'dns_checked_at');
            $t->text('notes')->nullable();
            // 002: domain-level sending limits (UTC days)
            $t->integer('daily_limit')->nullable();
            $t->integer('sent_today')->default(0);
            $t->date('sent_today_date')->nullable();
            // 004: DNS automation
            $t->foreignUuid('dns_account_id')->nullable()->constrained('dns_accounts');
            $t->string('dns_zone_id', 255)->nullable();
            $t->string('dmarc_rua', 255)->nullable();
            // 007: detected DNS host and Domain Connect discovery
            $t->string('dns_zone_name', 255)->nullable();
            $t->json('nameservers')->nullable();
            $t->string('dns_detected_kind', 32)->nullable();
            $t->string('dns_detected_label', 255)->nullable();
            Cols::at($t, 'dns_detected_at');
            $t->json('domain_connect')->nullable();
            Cols::at($t, 'domain_connect_checked_at');
            // 008: automatic setup result
            $t->json('auto_setup')->nullable();
            Cols::at($t, 'auto_setup_at');
            Cols::createdAt($t);
            Cols::updatedAt($t);
            $t->unique(['org_id', 'name']);
            $t->index(['org_id', 'status']);
        });
        Cols::check('domains', 'mailbox_capacity', 'mailbox_capacity >= 0');
        Cols::check('domains', 'daily_limit', 'daily_limit >= 0');

        // Latest DNS check per domain + record type (mx | spf | dkim | dmarc). History is in dns_check_runs.
        Schema::create('domain_dns_records', function (Blueprint $t) {
            $t->foreignUuid('domain_id')->constrained('domains')->cascadeOnDelete();
            $t->string('record_type', 16);
            $t->string('status', 16);
            $t->text('expected')->nullable();
            Cols::jsonArray($t, 'actual');
            Cols::jsonArray($t, 'issues');
            $t->text('recommendation')->nullable();
            $t->dateTime('checked_at', 6)->useCurrent();
            $t->primary(['domain_id', 'record_type']);
        });

        Schema::create('dns_check_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('domain_id')->constrained('domains')->cascadeOnDelete();
            $t->integer('score');
            $t->json('summary');
            $t->dateTime('checked_at', 6)->useCurrent();
            $t->index(['domain_id', 'checked_at']);
        });

        // status: pending | provisioning | active | testing | warning | failed | paused | disabled
        // auth_status: unknown | ok | failed. sending_status: not_ready | enabled | paused | limited | disabled
        Schema::create('mailboxes', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('domain_id')->constrained('domains');
            $t->foreignUuid('provider_id')->constrained('providers');
            $t->string('email', 255);
            $t->string('local_part', 255);
            $t->string('first_name', 255)->nullable();
            $t->string('last_name', 255)->nullable();
            $t->string('external_id', 255)->nullable();
            $t->string('smtp_host', 255)->nullable();
            $t->integer('smtp_port')->nullable();
            $t->string('smtp_security', 16)->nullable();
            $t->string('smtp_username', 255)->nullable();
            $t->foreignUuid('credential_id')->nullable()->constrained('credentials');
            $t->string('imap_host', 255)->nullable();
            $t->integer('imap_port')->nullable();
            $t->string('status', 32)->default('pending');
            $t->string('auth_status', 16)->default('unknown');
            $t->string('sending_status', 16)->default('not_ready');
            $t->integer('daily_limit')->default(30);
            $t->integer('sent_today')->default(0);
            $t->date('sent_today_date')->nullable();
            Cols::at($t, 'last_test_at');
            Cols::at($t, 'last_success_test_at');
            $t->text('last_error')->nullable();
            $t->text('paused_reason')->nullable();
            // 002: per-mailbox spacing and circuit breaker
            Cols::at($t, 'next_send_at');
            $t->integer('consecutive_rejections')->default(0);
            // 006: warm-up (none | ramping | held | complete | stopped)
            $t->string('warmup_status', 16)->default('none');
            $t->integer('warmup_increment')->nullable();
            $t->integer('warmup_target')->nullable();
            $t->integer('warmup_every_days')->default(1);
            Cols::at($t, 'warmup_started_at');
            $t->date('warmup_last_step_date')->nullable();
            $t->text('warmup_note')->nullable();
            Cols::createdAt($t);
            Cols::updatedAt($t);
            $t->unique(['org_id', 'email']);
            $t->index(['org_id', 'status']);
            $t->index(['org_id', 'created_at']);
            $t->index('warmup_status');                           // was a partial index on ramping/held
        });
        Cols::check('mailboxes', 'smtp_port', 'smtp_port BETWEEN 1 AND 65535');
        Cols::check('mailboxes', 'imap_port', 'imap_port BETWEEN 1 AND 65535');
        Cols::check('mailboxes', 'daily_limit', 'daily_limit >= 0');
        Cols::check('mailboxes', 'warmup_status', "warmup_status IN ('none', 'ramping', 'held', 'complete', 'stopped')");
        Cols::check('mailboxes', 'warmup_increment', 'warmup_increment > 0');
        Cols::check('mailboxes', 'warmup_target', 'warmup_target > 0');
        Cols::check('mailboxes', 'warmup_every_days', 'warmup_every_days BETWEEN 1 AND 30');

        // mode: create | verify
        Schema::create('provisioning_batches', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('label', 255)->nullable();
            $t->string('mode', 16);
            $t->integer('total')->default(0);
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            Cols::createdAt($t);
        });

        // status: queued | running | waiting_provider | succeeded | failed | cancelled
        Schema::create('provisioning_jobs', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('batch_id')->nullable()->constrained('provisioning_batches');
            $t->foreignUuid('mailbox_id')->constrained('mailboxes')->cascadeOnDelete();
            $t->string('mode', 16);
            $t->string('status', 32)->default('queued');
            $t->string('step', 64)->nullable();
            $t->integer('attempts')->default(0);
            $t->integer('run_generation')->default(1);            // bumped on manual retry; part of the queue job id
            $t->text('last_error')->nullable();
            Cols::jsonArray($t, 'steps_log');
            Cols::at($t, 'waiting_since');
            Cols::at($t, 'started_at');
            Cols::at($t, 'finished_at');
            Cols::createdAt($t);
            Cols::updatedAt($t);
            // At most one live job per mailbox (was a partial unique index). NULL for finished jobs, and MySQL
            // allows any number of NULLs in a unique index.
            $t->char('live_mailbox_id', 36)->nullable()
                ->virtualAs("CASE WHEN status IN ('queued', 'running', 'waiting_provider') THEN mailbox_id END");
            $t->unique('live_mailbox_id', 'provisioning_jobs_one_live_per_mailbox');
            $t->index(['batch_id', 'status']);
            $t->index(['org_id', 'status', 'created_at']);
        });

        // kind: connect | auth | send. message_accepted is NOT delivery and NOT inbox placement.
        Schema::create('smtp_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('mailbox_id')->constrained('mailboxes')->cascadeOnDelete();
            $t->string('kind', 16);
            $t->boolean('connected')->default(false);
            $t->string('tls', 32)->default('not_attempted');
            $t->text('tls_detail')->nullable();
            $t->string('auth', 32)->default('not_attempted');
            $t->boolean('message_accepted')->nullable();
            $t->string('recipient', 255)->nullable();
            $t->text('smtp_response')->nullable();
            $t->text('error')->nullable();
            $t->string('stage_failed', 32)->nullable();
            $t->integer('duration_ms');
            Cols::createdAt($t);
            $t->index(['mailbox_id', 'created_at']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        foreach (['smtp_tests', 'provisioning_jobs', 'provisioning_batches', 'mailboxes', 'dns_check_runs',
            'domain_dns_records', 'domains', 'dns_accounts', 'providers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
