<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api 010_sending_ip_binding.sql: each domain on our own mail server is bound to one sending IP
 * (Postfix transport). MySQL unique keys ignore NULLs, so (provider_id, transport) is unique only for named IPs.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE sending_ips
            ADD COLUMN transport VARCHAR(20) NULL,
            ADD COLUMN active BOOLEAN NOT NULL DEFAULT TRUE,
            ADD CONSTRAINT sending_ips_transport_chk CHECK (transport IS NULL OR REGEXP_LIKE(transport, '^[a-z][a-z0-9_-]{0,19}$', 'c')),
            ADD UNIQUE KEY sending_ips_provider_transport (provider_id, transport)");
        DB::statement('ALTER TABLE domains ADD COLUMN sending_ip_id CHAR(36) NULL,
            ADD CONSTRAINT domains_sending_ip_fk FOREIGN KEY (sending_ip_id) REFERENCES sending_ips(id)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE domains DROP FOREIGN KEY domains_sending_ip_fk, DROP COLUMN sending_ip_id');
        DB::statement('ALTER TABLE sending_ips DROP INDEX sending_ips_provider_transport, DROP CHECK sending_ips_transport_chk, DROP COLUMN active, DROP COLUMN transport');
    }
};
