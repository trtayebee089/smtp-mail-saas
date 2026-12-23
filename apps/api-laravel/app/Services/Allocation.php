<?php

namespace App\Services;

use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\MailboxRules;
use Illuminate\Support\Facades\DB;
use Normalizer;
use Throwable;

/**
 * Bulk provisioning planner for large rollouts (1,000+ mailboxes). Port of apps/api/src/services/allocation.ts.
 * Spreads a list of REAL sender identities across domains that have free capacity, preferring the
 * emptiest domains so mailbox density stays even (the audit recommends ~4–10 per domain).
 * It never invents identities; you supply the names. Applying the plan creates one normal provisioning
 * batch per domain, so every safeguard (idempotency, capacity lock, queue limits) still applies.
 */
final class Allocation
{
    public const PATTERNS = ['first.last', 'flast', 'firstlast', 'first', 'f.last', 'firstl'];

    private static function clean(string $s): string
    {
        $s = Normalizer::normalize(mb_strtolower($s), Normalizer::FORM_KD) ?: mb_strtolower($s);

        return preg_replace('/[^a-z0-9]/', '', preg_replace('/[\x{0300}-\x{036f}]/u', '', $s) ?? $s);
    }

    /**
     * @param  array{firstName?: ?string, lastName?: ?string, localPart?: ?string}  $id
     * @param  'first.last'|'flast'|'firstlast'|'first'|'f.last'|'firstl'  $pattern
     */
    public static function localPartFor(array $id, string $pattern): ?string
    {
        if (! empty($id['localPart'])) {
            return trim(mb_strtolower($id['localPart']));
        }
        $f = self::clean($id['firstName'] ?? '');
        $l = self::clean($id['lastName'] ?? '');
        if ($f === '') {
            return null;
        }
        if ($l === '' || $pattern === 'first') {
            return $f;
        }

        return match ($pattern) {
            'flast' => $f[0].$l,
            'firstlast' => $f.$l,
            'f.last' => $f[0].'.'.$l,
            'firstl' => $f.$l[0],
            default => "$f.$l",
        };
    }

    /**
     * @param  array{identities: list<array<string, mixed>>, pattern?: ?string, maxPerDomain?: ?int, domainIds?: ?list<string>, includeNotReady?: ?bool}  $input
     * @return array{allocation: list<array<string, mixed>>, unallocated: list<array<string, mixed>>, excluded: list<array<string, mixed>>, summary: array<string, int>}
     */
    public static function planAllocation(string $orgId, array $input): array
    {
        $identities = $input['identities'] ?? [];
        if (! $identities) {
            throw ApiError::badRequest('No identities supplied');
        }
        if (count($identities) > 10000) {
            throw ApiError::badRequest('At most 10,000 identities per plan');
        }
        $pattern = $input['pattern'] ?? 'first.last';
        $domains = DB::table('domains as d')->join('providers as p', 'p.id', '=', 'd.provider_id')
            ->where('d.org_id', $orgId)->where('p.enabled', true)->whereNotIn('d.status', ['suspended', 'failed'])
            ->when(! empty($input['domainIds']), fn ($q) => $q->whereIn('d.id', $input['domainIds']))
            ->orderBy('d.name')
            ->selectRaw("d.id, d.name, d.status, d.mailbox_capacity, p.id AS provider_id,
                (SELECT count(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status <> 'disabled') AS used")
            ->get();
        $existing = [];
        foreach ($domains->pluck('id')->chunk(1000) as $chunk) {
            foreach (DB::table('mailboxes')->whereIn('domain_id', $chunk->all())->get(['domain_id', 'local_part']) as $m) {
                $existing[$m->domain_id][strtolower($m->local_part)] = true;
            }
        }
        $providers = DB::table('providers')->where('org_id', $orgId)->get()->map(fn ($p) => Registry::normalize($p))->keyBy('id');
        $blockedBy = [];

        $excluded = [];
        $pool = [];
        foreach ($domains as $d) {
            $p = $providers[$d->provider_id];
            $blocked = $blockedBy[$p['id']] ??= [Registry::adapterFor($p)->createBlockedReason()];
            if ($blocked[0]) {
                $excluded[] = ['domain' => $d->name, 'reason' => $blocked[0]];

                continue;
            }
            if (empty($input['includeNotReady']) && $d->status !== 'active') {
                $excluded[] = ['domain' => $d->name, 'reason' => "DNS not ready (status {$d->status})"];

                continue;
            }
            $cap = min((int) $d->mailbox_capacity, (int) $p['max_mailboxes_per_domain']);
            $free = max(0, min($cap - (int) $d->used, $input['maxPerDomain'] ?? PHP_INT_MAX));
            if (! $free) {
                $excluded[] = ['domain' => $d->name, 'reason' => "No free capacity ({$d->used}/$cap)"];

                continue;
            }
            $pool[] = ['id' => $d->id, 'name' => $d->name, 'free' => $free, 'taken' => $existing[$d->id] ?? [], 'assigned' => []];
        }

        $unallocated = [];
        foreach ($identities as $id) {
            $lp = self::localPartFor($id, $pattern);
            if ($lp === null || $lp === '') {
                $unallocated[] = ['identity' => $id ?: (object) [], 'reason' => 'No usable name'];

                continue;
            }
            // Emptiest domain first (most free slots relative to what we have already assigned), skipping domains where the address exists.
            $target = null;
            foreach ($pool as $i => $d) {
                if (count($d['assigned']) >= $d['free'] || isset($d['taken'][$lp]) || ! MailboxRules::validateMailboxAddress("$lp@{$d['name']}")['ok']) {
                    continue;
                }
                if ($target === null) {
                    $target = $i;

                    continue;
                }
                $t = $pool[$target];
                $cmp = (($d['free'] - count($d['assigned'])) <=> ($t['free'] - count($t['assigned']))) * -1
                    ?: (count($d['assigned']) <=> count($t['assigned']))
                    ?: strcmp($d['name'], $t['name']);
                if ($cmp < 0) {
                    $target = $i;
                }
            }
            if ($target === null) {
                $v = $pool ? MailboxRules::validateMailboxAddress("$lp@{$pool[0]['name']}") : null;
                $unallocated[] = ['identity' => $id ?: (object) [], 'reason' => ! $pool
                    ? 'No eligible domains (see the excluded list for why)'
                    : ($v && ! $v['ok'] ? $v['error'] : 'No domain with free capacity where this address is still available')];

                continue;
            }
            $pool[$target]['taken'][$lp] = true;
            $pool[$target]['assigned'][] = array_filter(['localPart' => $lp, 'firstName' => $id['firstName'] ?? null, 'lastName' => $id['lastName'] ?? null], fn ($x) => $x !== null);
        }
        $allocation = [];
        foreach ($pool as $d) {
            if ($d['assigned']) {
                $allocation[] = ['domainId' => $d['id'], 'domain' => $d['name'], 'freeBefore' => $d['free'], 'mailboxes' => $d['assigned']];
            }
        }

        return [
            'allocation' => $allocation, 'unallocated' => $unallocated, 'excluded' => $excluded,
            'summary' => [
                'requested' => count($identities), 'allocated' => array_sum(array_map(fn ($a) => count($a['mailboxes']), $allocation)),
                'domainsUsed' => count($allocation), 'unallocated' => count($unallocated), 'freeSlots' => array_sum(array_column($pool, 'free')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  the plan input, plus label?, dailyLimit?
     * @return array{summary: array<string, int>, batches: list<array<string, mixed>>, unallocated: list<array<string, mixed>>}
     */
    public static function applyAllocation(Actor $actor, array $input): array
    {
        $plan = self::planAllocation($actor->orgId, $input);
        $batches = [];
        foreach ($plan['allocation'] as $a) {
            try {
                $r = Provisioning::requestCreateBatch($actor, [
                    'domainId' => $a['domainId'], 'mailboxes' => $a['mailboxes'],
                    'label' => ($input['label'] ?? 'Bulk allocation')." · {$a['domain']}", 'dailyLimit' => $input['dailyLimit'] ?? null,
                ]);
                $batches[] = ['domain' => $a['domain'], 'batchId' => $r['batchId'], 'queued' => $r['queued'], 'rejected' => count($r['rejected'])];
            } catch (Throwable $e) {
                $batches[] = ['domain' => $a['domain'], 'error' => $e->getMessage()];
            }
        }

        return ['summary' => $plan['summary'], 'batches' => $batches, 'unallocated' => $plan['unallocated']];
    }
}
