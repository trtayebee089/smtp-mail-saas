<?php

use App\Support\Database\Cols;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sending tools (Instantly, Smartlead) and push runs (007). API keys live in the vault. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_accounts', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('kind', 16);
            $t->string('name', 255);
            $t->foreignUuid('credential_id')->constrained('credentials');
            Cols::at($t, 'last_verified_at');
            $t->boolean('last_verify_ok')->nullable();
            $t->text('last_verify_message')->nullable();
            Cols::createdAt($t);
            $t->unique(['org_id', 'name']);
        });
        Cols::check('tool_accounts', 'kind', "kind IN ('instantly', 'smartlead')");

        // status: queued | running | done
        Schema::create('tool_push_runs', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('tool_account_id')->constrained('tool_accounts')->cascadeOnDelete();
            $t->string('status', 16)->default('queued');
            $t->integer('total')->default(0);
            $t->integer('pushed')->default(0);
            $t->integer('already')->default(0);
            $t->integer('skipped')->default(0);
            $t->integer('failed')->default(0);
            $t->string('started_by', 255);
            Cols::createdAt($t);
            Cols::at($t, 'finished_at');
        });

        // Per mailbox, per run. pushed/exists rows make later runs skip the mailbox (no duplicates at the tool).
        // status: pending | pushed | exists | skipped | failed
        Schema::create('tool_pushes', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('run_id')->constrained('tool_push_runs')->cascadeOnDelete();
            $t->foreignUuid('tool_account_id')->constrained('tool_accounts')->cascadeOnDelete();
            $t->foreignUuid('mailbox_id')->constrained('mailboxes')->cascadeOnDelete();
            $t->string('status', 16)->default('pending');
            $t->string('remote_id', 255)->nullable();
            $t->text('error')->nullable();
            Cols::updatedAt($t);
            $t->unique(['run_id', 'mailbox_id']);
            $t->index(['tool_account_id', 'mailbox_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['tool_pushes', 'tool_push_runs', 'tool_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
