<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Turns a query-builder row into the values the Node API's JSON had: JSON columns decoded, MySQL's 0/1 as
 * booleans, timestamps as ISO-8601 UTC with milliseconds ("2026-12-11T18:15:00.123Z").
 */
final class Rows
{
    public static function iso(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param  array<string, mixed>  $json  column => value to use when the column holds invalid JSON
     * @param  list<string>  $bools
     * @param  list<string>  $dates
     * @return array<string, mixed>
     */
    public static function normalize(object|array $row, array $json = [], array $bools = [], array $dates = []): array
    {
        $r = (array) $row;
        foreach ($json as $col => $fallback) {
            if (isset($r[$col]) && is_string($r[$col])) {
                $r[$col] = json_decode($r[$col], true) ?? $fallback;
            }
        }
        foreach ($bools as $col) {
            if (isset($r[$col])) {
                $r[$col] = (bool) $r[$col];
            }
        }
        foreach ($dates as $col) {
            if (array_key_exists($col, $r)) {
                $r[$col] = self::iso($r[$col]);
            }
        }

        return $r;
    }
}
