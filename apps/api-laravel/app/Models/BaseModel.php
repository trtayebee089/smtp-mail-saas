<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Base for the ported tables. The schema manages created_at/updated_at itself (as the Postgres schema did),
 * so Eloquent's automatic timestamps are off. Dates go out as ISO-8601 UTC with milliseconds
 * ("2026-12-11T18:15:00.123Z"), exactly what the Node API's JSON contained, so the panel parses them the same.
 */
abstract class BaseModel extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    protected function serializeDate(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
