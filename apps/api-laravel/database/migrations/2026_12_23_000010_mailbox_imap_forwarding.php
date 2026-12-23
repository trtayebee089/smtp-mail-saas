<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api 012_mailbox_imap_forwarding.sql: the forwarding address of a mailbox, and the result of its
 * last IMAP sign-in test (imap_status has the values of auth_status: unknown | ok | failed).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE mailboxes
            ADD COLUMN forward_to TEXT NULL,
            ADD COLUMN imap_status VARCHAR(16) NOT NULL DEFAULT 'unknown',
            ADD COLUMN last_imap_test_at DATETIME(6) NULL,
            ADD COLUMN last_imap_error TEXT NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE mailboxes DROP COLUMN last_imap_error, DROP COLUMN last_imap_test_at, DROP COLUMN imap_status, DROP COLUMN forward_to');
    }
};
