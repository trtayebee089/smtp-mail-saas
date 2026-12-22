<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api 011_sending_ip_pool.sql: a small FIXED pool of sending IPs per domain (1 to 4) instead of
 * exactly one, a pause state per sending IP (set when it is blocklisted; never lifted automatically), and the
 * pool size per mail server (default 1 = one IP per domain).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TABLE domain_sending_ips (
            domain_id CHAR(36) NOT NULL,
            sending_ip_id CHAR(36) NOT NULL,
            position TINYINT NOT NULL,
            created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (domain_id, sending_ip_id),
            UNIQUE KEY domain_sending_ips_position (domain_id, position),
            KEY domain_sending_ips_ip (sending_ip_id),
            CONSTRAINT domain_sending_ips_position_chk CHECK (position BETWEEN 0 AND 3),
            CONSTRAINT domain_sending_ips_domain_fk FOREIGN KEY (domain_id) REFERENCES domains(id) ON DELETE CASCADE,
            CONSTRAINT domain_sending_ips_ip_fk FOREIGN KEY (sending_ip_id) REFERENCES sending_ips(id)
        )');
        DB::statement('INSERT INTO domain_sending_ips (domain_id, sending_ip_id, position)
            SELECT id, sending_ip_id, 0 FROM domains WHERE sending_ip_id IS NOT NULL');
        DB::statement('ALTER TABLE domains DROP FOREIGN KEY domains_sending_ip_fk, DROP COLUMN sending_ip_id');
        DB::statement('ALTER TABLE sending_ips ADD COLUMN paused_at TIMESTAMP(6) NULL, ADD COLUMN paused_reason TEXT NULL');
        DB::statement('ALTER TABLE providers ADD COLUMN sending_pool_size TINYINT NOT NULL DEFAULT 1,
            ADD CONSTRAINT providers_sending_pool_size_chk CHECK (sending_pool_size BETWEEN 1 AND 4)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE providers DROP CHECK providers_sending_pool_size_chk, DROP COLUMN sending_pool_size');
        DB::statement('ALTER TABLE sending_ips DROP COLUMN paused_reason, DROP COLUMN paused_at');
        DB::statement('ALTER TABLE domains ADD COLUMN sending_ip_id CHAR(36) NULL,
            ADD CONSTRAINT domains_sending_ip_fk FOREIGN KEY (sending_ip_id) REFERENCES sending_ips(id)');
        DB::statement('UPDATE domains d JOIN domain_sending_ips x ON x.domain_id = d.id AND x.position = 0 SET d.sending_ip_id = x.sending_ip_id');
        DB::statement('DROP TABLE domain_sending_ips');
    }
};
