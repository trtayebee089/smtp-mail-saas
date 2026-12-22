<?php

namespace App\Support\Dns;

use Throwable;

/**
 * Read-only DNS authentication checks. Nothing here ever writes DNS. Port of apps/api/src/lib/dnsHealth.ts:
 * the same statuses, wording and score, so both APIs give the same report for the same answers.
 *
 * Each check returns what we expected, what we saw, the issues found and a recommended fix:
 *   { type, status (pass|warn|fail|pending|unknown), expected, actual[], issues[], recommendation, meta? }
 * The readiness score is a transparent sum of these checks and is NOT a deliverability guarantee.
 *
 * Expectations: { expectedMx: string[], spfInclude: ?string, dkimSelectors: string[] }
 */
final class DnsHealth
{
    public const TYPES = ['mx', 'spf', 'dkim', 'dmarc'];

    public const SCORE_WEIGHTS = ['mx' => 30, 'spf' => 25, 'dkim' => 25, 'dmarc' => 20];

    private const FACTOR = ['pass' => 1, 'warn' => 0.5, 'pending' => 0.25, 'fail' => 0, 'unknown' => 0];

    public const COMMON_DKIM_SELECTORS = ['default', 'mail', 'dkim', 'selector1', 'selector2', 'google', 's1', 's2', 'k1', 'smtp'];

    private const SPF_LOOKUP_MECHS = '/^(?:[+~?-])?(include:|a(?::|\/|$)|mx(?::|\/|$)|ptr|exists:|redirect=)/i';

    public const DISCLAIMER = 'Readiness reflects DNS authentication checks only. It does not measure IP reputation, content, engagement or inbox placement, and is not a deliverability guarantee.';

    private static function norm(string $host): string
    {
        return preg_replace('/\.$/', '', strtolower($host));
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }

    /**
     * Query all resolvers; detect disagreement (typical during propagation) and temporary failures.
     *
     * @param  list<DnsLookup>  $lookups
     * @param  callable(DnsLookup): array  $fn
     * @param  callable(mixed): string  $key
     * @return array{values: array, disagree: bool, allFailed: bool, errors: list<string>}
     */
    private static function multi(array $lookups, callable $fn, callable $key): array
    {
        $ok = [];
        $errors = [];
        foreach ($lookups as $l) {
            try {
                $ok[] = array_values($fn($l));
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        $primary = $ok[0] ?? [];
        $primaryKeys = array_map($key, $primary);
        $disagree = false;
        // Prefer the richest answer when resolvers disagree (the record exists somewhere → propagating).
        $best = $primary;
        foreach ($ok as $values) {
            if (! self::sameSet(array_map($key, $values), $primaryKeys)) {
                $disagree = true;
            }
            if (count($values) > count($best)) {
                $best = $values;
            }
        }

        return ['values' => $best, 'disagree' => $disagree, 'allFailed' => count($ok) === 0, 'errors' => $errors];
    }

    // ---------------- MX ----------------

    /**
     * @param  array{expectedMx: list<string>, spfInclude: ?string, dkimSelectors: list<string>}  $exp
     * @param  list<DnsLookup>  $lookups
     */
    public static function checkMx(string $domain, array $exp, array $lookups): array
    {
        $line = fn (array $m) => $m['priority'].' '.self::norm($m['exchange']);
        $res = self::multi($lookups, fn (DnsLookup $l) => $l->mx($domain), $line);
        $values = $res['values'];
        usort($values, fn ($a, $b) => $a['priority'] <=> $b['priority']);
        $actual = array_map($line, $values);
        $expectedHosts = array_map(self::norm(...), $exp['expectedMx']);
        $expected = $expectedHosts
            ? implode(', ', array_map(fn ($h, $i) => (($i + 1) * 10).' '.$h, $expectedHosts, array_keys($expectedHosts)))
            : null;
        if ($res['allFailed']) {
            return ['type' => 'mx', 'status' => 'pending', 'expected' => $expected, 'actual' => [],
                'issues' => ['DNS lookup failed: '.implode('; ', $res['errors'])],
                'recommendation' => 'Retry later; the resolvers could not be reached or returned SERVFAIL.'];
        }
        if (! $actual) {
            return ['type' => 'mx', 'status' => 'fail', 'expected' => $expected, 'actual' => $actual,
                'issues' => ['Missing MX record: the domain cannot receive bounces or replies'],
                'recommendation' => $expected ? "Create MX record(s): $expected" : 'Create the MX records given by your mailbox provider.'];
        }
        $issues = [];
        $nullMx = false;
        foreach ($values as $m) {
            if (self::norm($m['exchange']) === '' || $m['exchange'] === '.') {
                $nullMx = true;
            }
        }
        if ($nullMx) {
            $issues[] = 'Null MX ("." ) published: the domain explicitly refuses mail';
        }
        $status = 'pass';
        if ($expectedHosts) {
            $actualHosts = array_map(fn ($m) => self::norm($m['exchange']), $values);
            $matching = array_values(array_filter($actualHosts, fn ($h) => in_array($h, $expectedHosts, true)));
            if (! $matching) {
                $status = 'fail';
                $issues[] = 'Incorrect MX: none of ['.implode(', ', $actualHosts).'] match the provider\'s expected ['.implode(', ', $expectedHosts).']';
            } elseif (count($matching) < count($actualHosts)) {
                $status = 'warn';
                $issues[] = 'Extra MX hosts not belonging to the provider: '.implode(', ', array_filter($actualHosts, fn ($h) => ! in_array($h, $expectedHosts, true)));
            }
        }
        if ($nullMx) {
            $status = 'fail';
        }
        if ($res['disagree']) {
            $issues[] = 'Resolvers return different MX answers: a recent change is probably still propagating';
            if ($status === 'pass') {
                $status = 'pending';
            }
        }

        return ['type' => 'mx', 'status' => $status, 'expected' => $expected, 'actual' => $actual, 'issues' => $issues,
            'recommendation' => $status === 'pass' ? null : ($expected ? "Set MX to: $expected" : 'Verify MX against the provider documentation.')];
    }

    // ---------------- SPF ----------------

    /** @return array{status: string, issues: list<string>, lookups: int} */
    public static function analyseSpf(string $record, ?string $spfInclude): array
    {
        $terms = array_slice(preg_split('/\s+/', trim($record)), 1);
        $issues = [];
        $status = 'pass';
        $all = null;
        foreach ($terms as $t) {
            if (preg_match('/^[+~?-]?all$/i', $t)) {
                $all = $t;
                break;
            }
        }
        $any = fn (string $pattern) => (bool) array_filter($terms, fn ($t) => preg_match($pattern, $t));
        if ($all === null && ! $any('/^redirect=/i')) {
            $issues[] = 'No "all" mechanism: receivers will treat unmatched senders as neutral';
            $status = 'warn';
        }
        if ($all !== null && preg_match('/^\+?all$/i', $all)) {
            $issues[] = '"+all" lets anyone send as this domain';
            $status = 'fail';
        }
        if ($all !== null && preg_match('/^\?all$/i', $all)) {
            $issues[] = '"?all" (neutral) gives no protection; prefer "~all" or "-all"';
            if ($status === 'pass') {
                $status = 'warn';
            }
        }
        if ($any('/^[+~?-]?ptr/i')) {
            $issues[] = '"ptr" mechanism is deprecated (RFC 7208) and slow';
            if ($status === 'pass') {
                $status = 'warn';
            }
        }
        $lookups = count(array_filter($terms, fn ($t) => preg_match(self::SPF_LOOKUP_MECHS, $t)));
        if ($lookups > 10) {
            $issues[] = "$lookups DNS-lookup mechanisms at the top level (limit 10, nested includes not counted)";
            $status = 'fail';
        }
        if ($spfInclude) {
            $want = 'include:'.strtolower($spfInclude);
            if (! array_filter($terms, fn ($t) => preg_replace('/^\+/', '', strtolower($t)) === $want)) {
                $issues[] = "Missing provider include \"include:$spfInclude\"";
                if ($status === 'pass') {
                    $status = 'warn';
                }
            }
        }

        return ['status' => $status, 'issues' => $issues, 'lookups' => $lookups];
    }

    /** Builds a merged SPF suggestion that keeps existing mechanisms (never applied automatically). */
    public static function suggestSpf(?string $existing, ?string $spfInclude): ?string
    {
        if (! $spfInclude) {
            return $existing ? null : 'v=spf1 include:<provider-spf-host> ~all';
        }
        if (! $existing) {
            return "v=spf1 include:$spfInclude ~all";
        }
        $terms = preg_split('/\s+/', trim($existing));
        $want = 'include:'.strtolower($spfInclude);
        foreach ($terms as $t) {
            if (strtolower($t) === $want) {
                return $existing;
            }
        }
        $allIdx = -1;
        foreach ($terms as $i => $t) {
            if (preg_match('/^[+~?-]?all$/i', $t)) {
                $allIdx = $i;
                break;
            }
        }
        array_splice($terms, $allIdx >= 0 ? $allIdx : count($terms), 0, ["include:$spfInclude"]);
        if ($allIdx < 0) {
            $terms[] = '~all';
        }

        return implode(' ', $terms);
    }

    public static function checkSpf(string $domain, array $exp, array $lookups): array
    {
        $res = self::multi($lookups, fn (DnsLookup $l) => $l->txt($domain), fn ($t) => $t);
        $spf = array_values(array_filter($res['values'], fn ($t) => preg_match('/^v=spf1(\s|$)/i', trim($t))));
        $expected = self::suggestSpf(null, $exp['spfInclude']);
        if ($res['allFailed']) {
            return ['type' => 'spf', 'status' => 'pending', 'expected' => $expected, 'actual' => [],
                'issues' => ['DNS lookup failed: '.implode('; ', $res['errors'])], 'recommendation' => 'Retry later.'];
        }
        if (! $spf) {
            return ['type' => 'spf', 'status' => 'fail', 'expected' => $expected, 'actual' => [], 'issues' => ['Missing SPF record'],
                'recommendation' => "Create a TXT record on $domain: $expected"];
        }
        if (count($spf) > 1) {
            return ['type' => 'spf', 'status' => 'fail', 'expected' => $expected, 'actual' => $spf,
                'issues' => [count($spf).' SPF records found: multiple SPF records are a PermError and SPF fails for every message'],
                'recommendation' => 'Merge into a single TXT record, e.g.: '.(self::suggestSpf($spf[0], $exp['spfInclude']) ?? $spf[0])];
        }
        $a = self::analyseSpf($spf[0], $exp['spfInclude']);
        $issues = $a['issues'];
        $status = $a['status'];
        if ($res['disagree']) {
            $issues[] = 'Resolvers disagree on TXT records: a recent change may still be propagating';
            if ($status === 'pass') {
                $status = 'pending';
            }
        }
        $suggestion = self::suggestSpf($spf[0], $exp['spfInclude']);

        return ['type' => 'spf', 'status' => $status, 'expected' => $expected, 'actual' => $spf, 'issues' => $issues,
            'recommendation' => $status === 'pass' ? null
                : ($suggestion && $suggestion !== $spf[0] ? "Update the existing record (do not add a second one) to: $suggestion" : 'Review the issues above.'),
            'meta' => ['lookups' => $a['lookups']]];
    }

    // ---------------- DKIM ----------------

    /**
     * "k=rsa; p=…" → ['k' => 'rsa', 'p' => '…'] (tag names lower-cased; a later tag of the same name wins).
     *
     * @return array<string, string>
     */
    private static function tags(string $record, bool $lowerValues = false): array
    {
        $tags = [];
        foreach (explode(';', $record) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $i = strpos($part, '=');
            $name = strtolower(trim($i === false ? substr($part, 0, -1) : substr($part, 0, $i)));
            $value = trim($i === false ? $part : substr($part, $i + 1));
            $tags[$name] = $lowerValues ? strtolower($value) : $value;
        }

        return $tags;
    }

    /** @return array{status: string, issues: list<string>} */
    public static function analyseDkim(string $txt): array
    {
        $tags = self::tags($txt);
        $issues = [];
        $status = 'pass';
        if (! empty($tags['v']) && $tags['v'] !== 'DKIM1') {
            $issues[] = "Unexpected version v={$tags['v']}";
            $status = 'fail';
        }
        if (! array_key_exists('p', $tags)) {
            $issues[] = 'No public key (p=) in DKIM record';
            $status = 'fail';
        } elseif ($tags['p'] === '') {
            $issues[] = 'Empty p= means this DKIM key has been revoked';
            $status = 'fail';
        } else {
            $keyBytes = strlen((string) base64_decode(preg_replace('/\s/', '', $tags['p'])));
            if (($tags['k'] ?? 'rsa') === 'rsa' && $keyBytes < 200) {
                $issues[] = 'RSA key appears shorter than 1024 bits; use 2048-bit keys';
                $status = 'warn';
            }
        }
        if (isset($tags['t']) && in_array('y', explode(':', $tags['t']), true)) {
            $issues[] = 't=y testing flag set: receivers may ignore DKIM results';
            if ($status === 'pass') {
                $status = 'warn';
            }
        }

        return ['status' => $status, 'issues' => $issues];
    }

    public static function checkDkim(string $domain, array $exp, array $lookups, bool $probeCommon = true): array
    {
        $configured = array_values(array_filter($exp['dkimSelectors']));
        $tryList = $configured ?: ($probeCommon ? self::COMMON_DKIM_SELECTORS : []);
        $found = [];
        $missing = [];
        $lookupErrors = 0;
        foreach ($tryList as $sel) {
            $res = self::multi($lookups, fn (DnsLookup $l) => $l->txt("$sel._domainkey.$domain"), fn ($t) => $t);
            if ($res['allFailed']) {
                $lookupErrors++;

                continue;
            }
            $rec = null;
            foreach ($res['values'] as $t) {
                if (preg_match('/(^|;)\s*(v=DKIM1|k=|p=)/i', $t)) {
                    $rec = $t;
                    break;
                }
            }
            if ($rec !== null) {
                $found[] = ['selector' => $sel, 'record' => $rec, ...self::analyseDkim($rec)];
            } else {
                $missing[] = $sel;
            }
        }
        $expected = $configured
            ? implode('; ', array_map(fn ($s) => "TXT/CNAME at $s._domainkey.$domain (public key from provider)", $configured))
            : null;
        if (! $configured && ! $found) {
            return ['type' => 'dkim', 'status' => $lookupErrors ? 'pending' : 'unknown', 'expected' => $expected, 'actual' => [],
                'issues' => ['No DKIM selector configured for this domain or provider, and none of the common selectors resolved'],
                'recommendation' => 'Ask the mailbox provider for the DKIM selector and public key, then set the selector on the domain or provider.'];
        }
        $actual = array_map(fn ($f) => $f['selector'].': '.(strlen($f['record']) > 120 ? substr($f['record'], 0, 117).'...' : $f['record']), $found);
        $selectors = array_column($found, 'selector');
        $issues = [];
        if ($configured) {
            foreach ($missing as $m) {
                $issues[] = "Missing DKIM selector \"$m\" ($m._domainkey.$domain)";
            }
        } else {
            $issues[] = 'Selector discovered by probing common names ('.implode(', ', $selectors).'); confirm it with the provider and save it on the domain';
        }
        foreach ($found as $f) {
            foreach ($f['issues'] as $i) {
                $issues[] = "{$f['selector']}: $i";
            }
        }
        $statuses = array_column($found, 'status');
        $status = match (true) {
            ! $found => 'fail',
            in_array('fail', $statuses, true) => 'fail',
            $missing && $configured => 'warn',
            in_array('warn', $statuses, true) => 'warn',
            default => $configured ? 'pass' : 'warn',
        };

        return ['type' => 'dkim', 'status' => $status, 'expected' => $expected, 'actual' => $actual, 'issues' => $issues,
            'recommendation' => $status === 'pass' ? null : 'Publish the provider\'s DKIM public key at each selector; keep 2048-bit keys.',
            'meta' => ['selectorsFound' => $selectors]];
    }

    // ---------------- DMARC ----------------

    public static function checkDmarc(string $domain, array $exp, array $lookups): array
    {
        $name = "_dmarc.$domain";
        $res = self::multi($lookups, fn (DnsLookup $l) => $l->txt($name), fn ($t) => $t);
        $recs = array_values(array_filter($res['values'], fn ($t) => preg_match('/^v=DMARC1/i', trim($t))));
        $expected = "v=DMARC1; p=none; rua=mailto:dmarc-reports@$domain; adkim=r; aspf=r";
        if ($res['allFailed']) {
            return ['type' => 'dmarc', 'status' => 'pending', 'expected' => $expected, 'actual' => [],
                'issues' => ['DNS lookup failed: '.implode('; ', $res['errors'])], 'recommendation' => 'Retry later.'];
        }
        if (! $recs) {
            return ['type' => 'dmarc', 'status' => 'fail', 'expected' => $expected,
                'actual' => array_values(array_filter($res['values'], fn ($t) => preg_match('/dmarc/i', $t))),
                'issues' => ['Missing DMARC record (required by Google and Yahoo for bulk senders)'],
                'recommendation' => "Create TXT $name: $expected. Start with p=none, then move to quarantine after reviewing reports."];
        }
        if (count($recs) > 1) {
            return ['type' => 'dmarc', 'status' => 'fail', 'expected' => $expected, 'actual' => $recs,
                'issues' => ['Multiple DMARC records: receivers ignore DMARC entirely'], 'recommendation' => 'Keep exactly one DMARC TXT record.'];
        }
        $tags = self::tags($recs[0], true);
        $issues = [];
        $status = 'pass';
        if (empty($tags['p']) || ! in_array($tags['p'], ['none', 'quarantine', 'reject'], true)) {
            $issues[] = 'Invalid or missing policy (p=)';
            $status = 'fail';
        } elseif ($tags['p'] === 'none') {
            $issues[] = 'Policy p=none is monitoring only. Fine while warming up; move to quarantine once reports are clean.';
            $status = 'warn';
        }
        $warn = function (string $issue) use (&$issues, &$status) {
            $issues[] = $issue;
            if ($status === 'pass') {
                $status = 'warn';
            }
        };
        if (empty($tags['rua'])) {
            $warn('No aggregate report address (rua=): you will not see authentication reports');
        }
        if (! empty($tags['pct']) && is_numeric($tags['pct']) && (float) $tags['pct'] < 100) {
            $warn("pct={$tags['pct']}: policy applies to only part of the mail");
        }
        if ($res['disagree']) {
            $issues[] = 'Resolvers disagree: change may still be propagating';
            if ($status === 'pass') {
                $status = 'pending';
            }
        }

        return ['type' => 'dmarc', 'status' => $status, 'expected' => $expected, 'actual' => $recs, 'issues' => $issues,
            'recommendation' => $status === 'pass' ? null : ($status === 'fail' ? "Replace with: $expected" : 'See issues; no change is strictly required.')];
    }

    // ---------------- Score ----------------

    /**
     * @param  array<string, array>  $checks  keyed by type
     * @return array{score: int, breakdown: list<array{type: string, status: string, max: int, points: int}>}
     */
    public static function scoreChecks(array $checks): array
    {
        $breakdown = [];
        $score = 0;
        foreach (self::SCORE_WEIGHTS as $type => $max) {
            $points = (int) round($max * self::FACTOR[$checks[$type]['status']]);
            $breakdown[] = ['type' => $type, 'status' => $checks[$type]['status'], 'max' => $max, 'points' => $points];
            $score += $points;
        }

        return ['score' => $score, 'breakdown' => $breakdown];
    }

    /**
     * @param  array{expectedMx: list<string>, spfInclude: ?string, dkimSelectors: list<string>}  $exp
     * @param  list<DnsLookup>  $lookups
     * @return array{domain: string, checks: array<string, array>, score: int, scoreBreakdown: list<array>, checkedAt: string, disclaimer: string}
     */
    public static function checkDomainHealth(string $domain, array $exp, array $lookups): array
    {
        $checks = [
            'mx' => self::checkMx($domain, $exp, $lookups), 'spf' => self::checkSpf($domain, $exp, $lookups),
            'dkim' => self::checkDkim($domain, $exp, $lookups), 'dmarc' => self::checkDmarc($domain, $exp, $lookups),
        ];
        $s = self::scoreChecks($checks);

        return [
            'domain' => $domain, 'checks' => $checks, 'score' => $s['score'], 'scoreBreakdown' => $s['breakdown'],
            'checkedAt' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'disclaimer' => self::DISCLAIMER,
        ];
    }
}
