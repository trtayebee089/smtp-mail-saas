<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Column helpers for the MySQL port of the Postgres schema (apps/api/src/db/migrations).
 * Mapping (docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md, section 4.1):
 *   uuid DEFAULT gen_random_uuid()  -> CHAR(36) DEFAULT (uuid())
 *   timestamptz                     -> DATETIME(6), always UTC (server and connection time zone +00:00)
 *   jsonb / text[]                  -> JSON
 *   enum types                      -> VARCHAR(32), values enforced in PHP
 *   citext (emails, domains)        -> VARCHAR(255) with the default case-insensitive collation
 */
final class Cols
{
    /** CHAR(36) primary key. With $dbDefault the database fills it, like gen_random_uuid() did. */
    public static function uuidPk(Blueprint $t, bool $dbDefault = true): void
    {
        $col = $t->uuid('id')->primary();
        if ($dbDefault) {
            $col->default(new Expression('(uuid())'));
        }
    }

    public static function createdAt(Blueprint $t): void
    {
        $t->dateTime('created_at', 6)->useCurrent();
    }

    /** updated_at is set by the services (as before), the default only covers the insert. */
    public static function updatedAt(Blueprint $t): void
    {
        $t->dateTime('updated_at', 6)->useCurrent();
    }

    public static function at(Blueprint $t, string $name): void
    {
        $t->dateTime($name, 6)->nullable();
    }

    public static function jsonArray(Blueprint $t, string $name): void
    {
        $t->json($name)->default(new Expression('(JSON_ARRAY())'));
    }

    public static function jsonObject(Blueprint $t, string $name): void
    {
        $t->json($name)->default(new Expression('(JSON_OBJECT())'));
    }

    /** CHECK constraint (enforced from MySQL 8.0.16). Names are prefixed with the table to stay unique per schema. */
    public static function check(string $table, string $name, string $expr): void
    {
        DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `{$table}_{$name}_chk` CHECK ($expr)");
    }
}
