<?php

use App\Support\Database\Cols;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DNS change log, DKIM keys, Domain Connect sessions, sending IPs and reputation (004 + 007). */
return new class extends Migration
{
    public function up(): void
    {
        // Every DNS write, with the previous value, so it can be audited and rolled back.
        // action: create | update | rollback_delete | rollback_update. status: applied | failed | rolled_back
        Schema::create('dns_changes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('domain_id')->constrained('domains')->cascadeOnDelete();
            $t->foreignUuid('dns_account_id')->constrained('dns_accounts');
            $t->string('action', 32);
            $t->string('record_type', 16);
            $t->string('record_name', 255);
            $t->string('record_id', 255)->nullable();
            $t->text('previous_content')->nullable();
            $t->text('new_content')->nullable();
            $t->integer('priority')->nullable();
            $t->string('status', 16);
            $t->text('error')->nullable();
            $t->string('applied_by', 255);
            $t->string('rolled_back_by', 255)->nullable();
            Cols::createdAt($t);
            Cols::at($t, 'rolled_back_at');
            // 007: record-level edits from the DNS manager
            $t->integer('ttl')->nullable();
            $t->integer('previous_priority')->nullable();
            $t->integer('previous_ttl')->nullable();
            $t->string('source', 32)->default('plan');           // plan | manual | domain_connect
            $t->index(['domain_id', 'created_at']);
        });

        // Private key lives in the vault. status: active | retired
        Schema::create('dkim_keys', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('domain_id')->constrained('domains')->cascadeOnDelete();
            $t->string('selector', 63);
            $t->string('algorithm', 32)->default('rsa-sha256');
            $t->integer('bits')->default(2048);
            $t->text('public_txt');
            $t->foreignUuid('private_credential_id')->constrained('credentials');
            $t->string('status', 16)->default('active');
            Cols::createdAt($t);
            Cols::at($t, 'retired_at');
            $t->unique(['domain_id', 'selector']);
        });

        // One row per "Connect with <provider>" click (Domain Connect synchronous flow).
        // status: started | returned | verified | incomplete | error | expired
        Schema::create('domain_connect_sessions', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('domain_id')->constrained('domains')->cascadeOnDelete();
            $t->string('state', 128)->unique();
            $t->string('provider_name', 255)->nullable();
            $t->json('groups');
            $t->json('variables');                                // public DNS values only, never secrets
            $t->string('status', 16)->default('started');
            $t->text('message')->nullable();
            $t->string('started_by', 255);
            Cols::createdAt($t);
            Cols::at($t, 'returned_at');
            $t->index(['domain_id', 'created_at']);
        });

        // Sending IPs (own MTA) for PTR / blocklist monitoring. ip was inet.
        Schema::create('sending_ips', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('ip', 45);
            $t->foreignUuid('provider_id')->nullable()->constrained('providers');
            $t->string('expected_ptr', 255)->nullable();
            $t->json('ptr_actual')->nullable();
            $t->boolean('fcrdns_ok')->nullable();
            Cols::at($t, 'last_checked_at');
            $t->text('notes')->nullable();
            Cols::createdAt($t);
            $t->unique(['org_id', 'ip']);
        });

        // Latest blocklist result per (target, list). target_type: ip | domain. status: clean | listed | error
        Schema::create('reputation_checks', function (Blueprint $t) {
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('target_type', 16);
            $t->string('target', 255);
            $t->string('list', 128);
            $t->string('status', 16);
            $t->text('response')->nullable();
            $t->dateTime('checked_at', 6)->useCurrent();
            $t->primary(['org_id', 'target_type', 'target', 'list']);
        });

        // event: listed | delisted
        Schema::create('reputation_events', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('target_type', 16);
            $t->string('target', 255);
            $t->string('list', 128);
            $t->string('event', 16);
            $t->text('response')->nullable();
            $t->text('action_taken')->nullable();
            Cols::createdAt($t);
            $t->index(['org_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['reputation_events', 'reputation_checks', 'sending_ips', 'domain_connect_sessions', 'dkim_keys', 'dns_changes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
