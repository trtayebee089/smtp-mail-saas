<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Csv;
use App\Support\Rows;
use Illuminate\Support\Facades\DB;

/** The suppression list: addresses that must never be sent to. Port of apps/api/src/services/suppressions.ts. */
final class Suppressions
{
    private const EMAIL = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/';

    public const REASONS = ['unsubscribe', 'hard_bounce', 'complaint', 'manual'];

    /**
     * The send path calls this before every message.
     *
     * @param  list<string>  $emails
     * @return array<string, string> lower-cased address => reason, only for the suppressed ones
     */
    public static function isSuppressed(string $orgId, array $emails): array
    {
        $out = [];
        foreach (array_chunk(array_map(fn ($e) => strtolower((string) $e), $emails), 5000) as $chunk) {
            foreach (DB::table('suppressions')->where('org_id', $orgId)->whereIn('email', $chunk)->get(['email', 'reason']) as $r) {
                $out[strtolower($r->email)] = $r->reason;
            }
        }

        return $out;
    }

    /**
     * @param  array{page: int, pageSize: int, search?: ?string, reason?: ?string}  $f
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public static function listSuppressions(string $orgId, array $f): array
    {
        $filter = function ($q) use ($orgId, $f) {
            $q->where('org_id', $orgId);
            if (! empty($f['search'])) {
                $q->where('email', 'like', '%'.$f['search'].'%');
            }
            if (! empty($f['reason'])) {
                $q->where('reason', $f['reason']);
            }

            return $q;
        };
        $rows = $filter(DB::table('suppressions'))->orderByDesc('created_at')->orderByDesc('id')
            ->limit($f['pageSize'])->offset(($f['page'] - 1) * $f['pageSize'])->get(['id', 'email', 'reason', 'source', 'created_at']);

        return [
            // The id was a Postgres bigserial, which the Node API wrote as a string.
            'items' => $rows->map(fn ($r) => [...Rows::normalize($r, dates: ['created_at']), 'id' => (string) $r->id])->all(),
            'total' => $filter(DB::table('suppressions'))->count(),
            'page' => $f['page'], 'pageSize' => $f['pageSize'],
        ];
    }

    /**
     * @param  list<array{email?: ?string, reason?: ?string, source?: ?string}>  $entries
     * @return array{added: int, existing: int, invalid: int}
     */
    public static function addSuppressions(Actor $actor, array $entries): array
    {
        $added = $invalid = $existing = 0;
        DB::transaction(function () use ($actor, $entries, &$added, &$invalid, &$existing) {
            foreach ($entries as $e) {
                $email = strtolower(trim((string) ($e['email'] ?? '')));
                $reason = in_array($e['reason'] ?? '', self::REASONS, true) ? $e['reason'] : 'manual';
                if (! preg_match(self::EMAIL, $email)) {
                    $invalid++;

                    continue;
                }
                $inserted = DB::table('suppressions')->insertOrIgnore([
                    'org_id' => $actor->orgId, 'email' => $email, 'reason' => $reason, 'source' => $e['source'] ?? 'manual', 'created_by' => $actor->userId,
                ]);
                $inserted ? $added++ : $existing++;
            }
            Audit::log($actor, 'suppression.add', ['type' => 'suppression'], ['added' => $added, 'existing' => $existing, 'invalid' => $invalid]);
        });

        return ['added' => $added, 'existing' => $existing, 'invalid' => $invalid];
    }

    /** @return array{added: int, existing: int, invalid: int} */
    public static function importSuppressionsCsv(Actor $actor, string $csv): array
    {
        $rows = Csv::records($csv);
        if (count($rows) > 100000) {
            throw ApiError::badRequest('At most 100000 rows per import');
        }

        return self::addSuppressions($actor, array_map(fn (array $r) => [
            'email' => $r['email'] ?? $r['email_address'] ?? '', 'reason' => $r['reason'] ?? null, 'source' => $r['source'] ?? 'csv_import',
        ], $rows));
    }

    public static function exportSuppressionsCsv(string $orgId): string
    {
        $rows = DB::table('suppressions')->where('org_id', $orgId)->orderBy('created_at')->orderBy('id')->get(['email', 'reason', 'source', 'created_at']);

        return Csv::stringify($rows->map(fn ($r) => Rows::normalize($r, dates: ['created_at']))->all(), ['email', 'reason', 'source', 'created_at']);
    }

    /**
     * Removing a suppression is an exceptional, audited action (admin only). Complaints should almost never be removed.
     *
     * @return array{removed: bool}
     */
    public static function removeSuppression(Actor $actor, int $id, string $justification): array
    {
        if (strlen(trim($justification)) < 10) {
            throw ApiError::badRequest('A justification of at least 10 characters is required');
        }
        $r = DB::transaction(function () use ($actor, $id) {
            $row = DB::table('suppressions')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first(['email', 'reason']);
            if ($row) {
                DB::table('suppressions')->where('id', $id)->where('org_id', $actor->orgId)->delete();
            }

            return $row;
        });
        if ($r) {
            Audit::log($actor, 'suppression.remove', ['type' => 'suppression', 'id' => (string) $id], ['email' => $r->email, 'reason' => $r->reason, 'justification' => $justification]);
        }

        return ['removed' => (bool) $r];
    }
}
