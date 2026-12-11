<?php

use App\Support\Database\Cols;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Port of 001_init (organizations, auth, vault, audit). Every business table carries org_id. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->string('name', 255);
            Cols::createdAt($t);
        });

        // role: owner | admin | operator | viewer
        Schema::create('users', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('email', 255)->unique();
            $t->string('name', 255);
            $t->string('password_hash', 255);
            $t->string('role', 32)->default('viewer');
            Cols::at($t, 'disabled_at');
            Cols::at($t, 'last_login_at');
            Cols::createdAt($t);
        });

        // id is the sha256 of the cookie token, never the token itself.
        Schema::create('sessions', function (Blueprint $t) {
            $t->char('id', 64)->primary();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('csrf_token', 64);
            $t->string('ip', 64)->nullable();
            $t->string('user_agent', 300)->nullable();
            $t->dateTime('expires_at', 6);
            Cols::createdAt($t);
            $t->index('expires_at');
        });

        Schema::create('api_tokens', function (Blueprint $t) {
            Cols::uuidPk($t);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('name', 255);
            $t->string('token_prefix', 16);
            $t->char('token_hash', 64)->unique();
            $t->string('role', 32)->default('operator');
            $t->foreignUuid('created_by')->nullable()->constrained('users');
            Cols::at($t, 'last_used_at');
            Cols::at($t, 'revoked_at');
            Cols::createdAt($t);
        });

        // Credential vault: AES-256-GCM, see App\Support\Vault. The id is set by the vault (part of the AAD).
        Schema::create('credentials', function (Blueprint $t) {
            Cols::uuidPk($t, dbDefault: false);
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->string('kind', 32);
            $t->string('key_version', 32);
            $t->binary('iv', 16);
            $t->binary('auth_tag', 16);
            $t->binary('ciphertext');
            Cols::createdAt($t);
            Cols::at($t, 'rotated_at');
            $t->index('key_version');
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('org_id')->constrained('organizations');
            $t->foreignUuid('actor_user_id')->nullable()->constrained('users');
            $t->foreignUuid('actor_token_id')->nullable()->constrained('api_tokens');
            $t->string('actor_label', 255);
            $t->string('action', 64);
            $t->string('target_type', 64)->nullable();
            $t->string('target_id', 64)->nullable();
            Cols::jsonObject($t, 'metadata');
            $t->string('ip', 64)->nullable();
            Cols::createdAt($t);
            $t->index(['org_id', 'created_at']);
            $t->index(['org_id', 'action']);
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'credentials', 'api_tokens', 'sessions', 'users', 'organizations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
