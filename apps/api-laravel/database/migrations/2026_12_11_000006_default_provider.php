<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api 009_default_provider.sql: one default provider per organization, used for new domains whose MX
 * does not already point at a configured provider. MySQL has no partial unique index, so a generated column holds
 * org_id only on the default row and a unique key on it allows one per organization (NULLs do not collide).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE providers ADD COLUMN is_default BOOLEAN NOT NULL DEFAULT FALSE');
        DB::statement('ALTER TABLE providers ADD COLUMN default_org_id CHAR(36) GENERATED ALWAYS AS (IF(is_default, org_id, NULL)) VIRTUAL');
        DB::statement('ALTER TABLE providers ADD UNIQUE KEY providers_one_default (default_org_id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE providers DROP INDEX providers_one_default');
        DB::statement('ALTER TABLE providers DROP COLUMN default_org_id');
        DB::statement('ALTER TABLE providers DROP COLUMN is_default');
    }
};
