<?php

use App\Support\Database\Cols;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Suppressions, events, campaigns, message queue, bounce ingestion, seed inboxes and placement tests (001-003). */
return new class extends Migration
{
    public function up(): void
    {
        // reason: unsubscribe | hard_bounce | complaint | manual
        Schema::create('suppressions', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('email', 255);
            $t->string('reason', 32);
            $t->string('source', 255)->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            Cols::createdAt($t);
            $t->unique(['org_id', 'email']);
        });

        // status: draft | queued | sending | paused | completed | cancelled
        Schema::create('campaigns', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('status', 16)->default('draft');
            $t->string('from_name', 255);
            $t->string('reply_to', 255)->nullable();
            $t->text('subject');
            $t->mediumText('text_body');
            $t->mediumText('html_body')->nullable();
            $t->text('physical_address');                         // sender identification (CAN-SPAM)
            $t->text('consent_basis');                            // how recipients consented
            $t->foreignUuid('consent_confirmed_by')->nullable()->constrained('users');
            $t->foreignUuid('consent_confirmed_token')->nullable()->constrained('api_tokens');
            $t->string('external_ref', 255)->nullable();
            $t->text('paused_reason')->nullable();
            $t->integer('total_recipients')->default(0);
            $t->string('created_by_label', 255);
            Cols::createdAt($t);
            Cols::at($t, 'started_at');
            Cols::at($t, 'completed_at');
            Cols::updatedAt($t);
            $t->index(['org_id', 'created_at']);
        });

        // Mailboxes the operator explicitly authorised for a campaign.
        Schema::create('campaign_mailboxes', function (Blueprint $t) {
            $t->foreignUuid('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $t->foreignUuid('mailbox_id')->constrained('mailboxes');
            $t->primary(['campaign_id', 'mailbox_id']);
        });

        // status: queued | deferred | sending | accepted | rejected | bounced | failed | suppressed | cancelled
        Schema::create('messages', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('campaign_id')->nullable()->constrained('campaigns')->cascadeOnDelete();
            $t->foreignUuid('mailbox_id')->constrained('mailboxes');
            $t->foreignUuid('domain_id')->constrained('domains');
            $t->string('recipient', 255);
            $t->string('recipient_name', 255)->nullable();
            Cols::jsonObject($t, 'variables');
            $t->string('kind', 16)->default('campaign');          // campaign | test
            $t->text('subject')->nullable();
            $t->mediumText('text_body')->nullable();
            $t->string('status', 16)->default('queued');
            $t->integer('attempts')->default(0);
            $t->dateTime('next_attempt_at', 6)->useCurrent();
            $t->text('hold_reason')->nullable();
            $t->integer('last_smtp_code')->nullable();
            $t->text('last_response')->nullable();
            $t->string('message_id_header', 255)->nullable();
            $t->string('idempotency_key', 255)->nullable();
            Cols::jsonObject($t, 'meta');                           // 003: seed token, display name, unsubscribe flag
            Cols::createdAt($t);
            Cols::at($t, 'sent_at');
            Cols::updatedAt($t);
            // Were partial unique indexes (WHERE ... IS NOT NULL). MySQL allows many NULLs in a unique key,
            // so plain unique keys behave the same.
            $t->unique(['campaign_id', 'recipient'], 'messages_campaign_recipient');
            $t->unique(['org_id', 'idempotency_key'], 'messages_idempotency');
            $t->index(['status', 'next_attempt_at'], 'messages_due_idx');
            $t->index(['campaign_id', 'status']);
            $t->index(['mailbox_id', 'created_at']);
        });

        // type: queued | accepted | delivered | deferred | soft_bounce | hard_bounce | rejected | complaint | unsubscribe
        // source: smtp_session | bounce_parser | fbl | unsubscribe_endpoint | provider_webhook
        Schema::create('email_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('mailbox_id')->nullable()->constrained('mailboxes')->nullOnDelete();
            $t->foreignUuid('domain_id')->nullable()->constrained('domains')->nullOnDelete();
            $t->string('message_id', 255)->nullable();
            $t->string('recipient', 255)->nullable();
            $t->string('type', 16);
            $t->integer('smtp_code')->nullable();
            $t->text('detail')->nullable();
            $t->string('source', 32);
            $t->dateTime('occurred_at', 6)->useCurrent();
            $t->foreignUuid('message_ref')->nullable()->constrained('messages')->nullOnDelete();
            $t->foreignUuid('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $t->index(['mailbox_id', 'occurred_at']);
            $t->index(['org_id', 'type', 'occurred_at']);
            $t->index(['campaign_id', 'type']);
        });

        // Inbound DSN / ARF reports, deduplicated by content hash. kind: dsn | arf | unrecognised. source: imap | api
        Schema::create('inbound_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('mailbox_id')->nullable()->constrained('mailboxes')->nullOnDelete();
            $t->char('raw_sha256', 64);
            $t->string('kind', 16);
            $t->json('parsed');
            Cols::jsonArray($t, 'applied');
            $t->string('source', 16);
            Cols::createdAt($t);
            $t->unique(['org_id', 'raw_sha256']);
        });

        Schema::create('mailbox_imap_state', function (Blueprint $t) {
            $t->foreignUuid('mailbox_id')->primary()->constrained('mailboxes')->cascadeOnDelete();
            $t->string('uid_validity', 64)->nullable();
            $t->bigInteger('last_uid')->default(0);
            Cols::at($t, 'last_polled_at');
            $t->text('last_error')->nullable();
            $t->integer('reports_found')->default(0);
        });

        // Seed inboxes: mailboxes we own at receiving providers, read over IMAP for placement tests.
        Schema::create('seed_inboxes', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('email', 255);
            $t->string('provider_label', 32)->default('other');   // gmail | outlook | yahoo | other
            $t->string('imap_host', 255);
            $t->integer('imap_port');
            $t->string('imap_username', 255);
            $t->foreignUuid('credential_id')->constrained('credentials');
            Cols::jsonArray($t, 'spam_folders');
            $t->boolean('enabled')->default(true);
            Cols::at($t, 'last_checked_at');
            $t->text('last_error')->nullable();
            Cols::createdAt($t);
            $t->unique(['org_id', 'email']);
        });
        Cols::check('seed_inboxes', 'imap_port', 'imap_port BETWEEN 1 AND 65535');

        // status: running | completed | cancelled
        Schema::create('placement_tests', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('status', 16)->default('running');
            $t->string('from_name', 255);
            $t->text('subject');
            $t->mediumText('text_body');
            $t->boolean('include_unsubscribe')->default(true);
            $t->text('physical_address')->nullable();
            $t->integer('wait_minutes')->default(5);
            $t->integer('timeout_minutes')->default(60);
            $t->string('created_by_label', 255);
            Cols::createdAt($t);
            Cols::at($t, 'completed_at');
        });

        // placement: pending | inbox | spam | missing | send_failed
        Schema::create('placement_results', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('test_id')->constrained('placement_tests')->cascadeOnDelete();
            $t->foreignUuid('mailbox_id')->constrained('mailboxes');
            $t->foreignUuid('seed_id')->constrained('seed_inboxes');
            $t->string('token', 128)->unique();
            $t->foreignUuid('message_ref')->nullable()->constrained('messages')->nullOnDelete();
            $t->string('placement', 16)->default('pending');
            $t->string('folder', 255)->nullable();
            Cols::at($t, 'found_at');
            $t->string('auth_spf', 32)->nullable();
            $t->string('auth_dkim', 32)->nullable();
            $t->string('auth_dmarc', 32)->nullable();
            $t->text('auth_raw')->nullable();
            $t->text('note')->nullable();
            Cols::at($t, 'checked_at');
            $t->unique(['test_id', 'mailbox_id', 'seed_id']);
            $t->index(['test_id', 'placement']);
            $t->index('mailbox_id');
        });
    }

    public function down(): void
    {
        foreach (['placement_results', 'placement_tests', 'seed_inboxes', 'mailbox_imap_state', 'inbound_reports',
            'email_events', 'messages', 'campaign_mailboxes', 'campaigns', 'suppressions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
