<?php

namespace App\Http\Controllers;

use App\Services\Dkim;
use App\Services\DnsAutomation;
use App\Services\DomainConnect;
use App\Services\DomainSetup;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * DNS accounts, the reviewed plan (plan → approved apply → rollback), the record manager, Domain Connect, DKIM keys and
 * the automatic domain setup. Port of the DNS routes in apps/api/src/routes/scale.ts, connect.ts and index.ts.
 * Reading: viewer or operator; anything that can write DNS: admin, and only on an account an owner has enabled for writes.
 */
class DnsController extends Controller
{
    private static function text(int $max, int $min = 0): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($max, $min) {
            if (! is_string($v) || mb_strlen($v) > $max || mb_strlen($v) < $min) {
                $fail($min ? "Expected text of $min to $max characters" : "Expected text of at most $max characters");
            }
        };
    }

    private static function whole(int $min, int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($min, $max) {
            if (! is_int($v) || $v < $min || $v > $max) {
                $fail("Expected a whole number from $min to $max");
            }
        };
    }

    private static function bool(): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
    }

    /** The body must carry confirm: true (a typed-in approval, never implied). */
    private static function confirmed(): array
    {
        return ['required', function (string $attr, mixed $v, Closure $fail) {
            if ($v !== true) {
                $fail('Expected true');
            }
        }];
    }

    /** @return array<string, mixed> */
    private static function credentialRules(): array
    {
        return [
            'token' => ['sometimes', self::text(500, 8)],
            'credentials' => ['sometimes', function (string $attr, mixed $v, Closure $fail) {
                if (! is_array($v) || ($v && array_is_list($v))) {
                    return $fail('Expected an object of credential fields');
                }
                foreach ($v as $k => $x) {
                    if (mb_strlen((string) $k) > 60 || ! is_string($x) || mb_strlen($x) > 500) {
                        return $fail('Each credential field must be text of at most 500 characters');
                    }
                }
            }],
        ];
    }

    /** Only the credential keys, exactly as sent (nested keys are not validated one by one). */
    private function credentials(Request $request): array
    {
        $this->body($request, self::credentialRules());
        $in = $request->json()->all();

        return array_filter(['token' => $in['token'] ?? null, 'credentials' => $in['credentials'] ?? null], fn ($v) => $v !== null);
    }

    // ---------------- DNS accounts ----------------

    public function accounts(Request $request)
    {
        return response()->json(DnsAutomation::listDnsAccounts($this->actor($request)->orgId));
    }

    public function createAccount(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, [
            'name' => ['required', function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || mb_strlen(trim($v)) < 2 || mb_strlen(trim($v)) > 80) {
                    $fail('Expected a name of 2 to 80 characters');
                }
            }],
            'kind' => ['sometimes', self::text(30)],
        ]);

        return DnsAutomation::createDnsAccount($actor, ['name' => trim($b['name']), 'kind' => $b['kind'] ?? 'cloudflare', ...$this->credentials($request)]);
    }

    public function setToken(Request $request, string $id): array
    {
        DnsAutomation::setDnsAccountToken($this->actor($request), $this->uuid($id), $this->credentials($request));

        return ['ok' => true];
    }

    public function verifyAccount(Request $request, string $id): array
    {
        return DnsAutomation::verifyDnsAccount($this->actor($request), $this->uuid($id));
    }

    public function setWrites(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, ['allow' => ['present', self::bool()]]);
        DnsAutomation::setDnsWrites($actor, $id, $b['allow']);

        return ['ok' => true];
    }

    // ---------------- Plan / apply / rollback ----------------

    public function link(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, ['accountId' => ['required', 'string', 'uuid'], 'dmarcRua' => ['sometimes', 'nullable', 'string', 'email']]);

        return DnsAutomation::linkDomain($actor, $id, $b['accountId'], $b['dmarcRua'] ?? null);
    }

    public function plan(Request $request, string $id): array
    {
        return DnsAutomation::planDomainDns($this->actor($request)->orgId, $this->uuid($id));
    }

    public function apply(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, [
            'changeIds' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'changeIds.*' => [function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || ! preg_match('/^[0-9a-f]{16}\z/', $v)) {
                    $fail('Invalid change id');
                }
            }],
            'confirm' => self::confirmed(),
        ]);

        return DnsAutomation::applyDomainDns($actor, $id, array_values($b['changeIds']));
    }

    public function history(Request $request, string $id)
    {
        return response()->json(DnsAutomation::dnsHistory($this->actor($request)->orgId, $this->uuid($id)));
    }

    public function rollback(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $this->body($request, ['confirm' => self::confirmed()]);
        if (! preg_match('/^-?\d{1,18}\z/', $id)) {
            throw ValidationException::withMessages(['id' => 'Expected a whole number']);
        }

        return DnsAutomation::rollbackDnsChange($actor, (int) $id);
    }

    // ---------------- DKIM keys (public parts only; private keys are exported by the dkim:export command on the server) ----------------

    public function dkimKeys(Request $request, string $id)
    {
        return response()->json(Dkim::listDkimKeys($this->actor($request)->orgId, $this->uuid($id)));
    }

    public function createDkim(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, ['selector' => ['sometimes', self::text(63)]]);

        return Dkim::createDkimKey($actor, $id, $b['selector'] ?? null);
    }

    public function retireDkim(Request $request, string $id): array
    {
        Dkim::retireDkimKey($this->actor($request), $this->uuid($id));

        return ['ok' => true];
    }

    // ---------------- Overview, detection and linking (all read-only) ----------------

    public function providers(Request $request): array
    {
        $this->actor($request);
        $dc = DomainConnect::domainConnectConfig();

        return ['api' => DnsAutomation::dnsProviderCatalog(), 'domainConnect' => ['configured' => (bool) $dc['config'], 'missing' => $dc['missing']]];
    }

    public function overview(Request $request)
    {
        return response()->json(DomainConnect::dnsOverview($this->actor($request)->orgId));
    }

    public function autoLink(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, ['domainIds' => ['sometimes', 'array', 'list', 'max:5000'], 'domainIds.*' => ['string']]);
        foreach ($b['domainIds'] ?? [] as $x) {
            if (! Str::isUuid($x)) {
                $this->uuid($x, 'domainIds');
            }
        }

        return DnsAutomation::autoLinkDomains($actor, $b['domainIds'] ?? null);
    }

    public function connect(Request $request, string $id): array
    {
        // As z.coerce.boolean() did: any non-empty value of ?refresh= means yes.
        $refresh = $request->query('refresh');

        return DomainConnect::connectOverview($this->actor($request)->orgId, $this->uuid($id), ['refresh' => $refresh !== null && $refresh !== '']);
    }

    public function autoSetup(Request $request, string $id): array
    {
        return DomainSetup::autoSetupDomain($this->actor($request), $this->uuid($id), ['capacityGiven' => true]);
    }

    // ---------------- Domain Connect: the owner approves at the DNS provider; we verify via public DNS afterwards ----------------

    public function startDomainConnect(Request $request, string $id): array
    {
        return DomainConnect::startDomainConnect($this->actor($request), $this->uuid($id));
    }

    public function completeDomainConnect(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, ['state' => ['required', self::text(100, 16)], 'error' => ['sometimes', 'nullable', self::text(300)]]);

        return DomainConnect::completeDomainConnect($actor, ['state' => $b['state'], 'error' => $b['error'] ?? null]);
    }

    public function domainConnectHistory(Request $request, string $id)
    {
        return response()->json(DomainConnect::domainConnectHistory($this->actor($request)->orgId, $this->uuid($id)));
    }

    // ---------------- Record manager (live zone through the linked API account) ----------------

    /** @return array<string, mixed> */
    private function recordBody(Request $request): array
    {
        $b = $this->body($request, [
            'type' => ['required', 'string', 'in:'.implode(',', DnsAutomation::EDITABLE_TYPES)],
            'name' => ['present', self::text(253)],
            'content' => ['present', self::text(4096)],
            'priority' => ['sometimes', self::whole(0, 65535)],
            'ttl' => ['sometimes', self::whole(1, 86400)],
            'confirmSensitive' => ['sometimes', self::bool()],
        ]);
        $b['name'] = trim($b['name']);

        return $b;
    }

    private function recordId(string $recordId): string
    {
        if ($recordId === '' || mb_strlen($recordId) > 200) {
            throw ValidationException::withMessages(['recordId' => 'Invalid record id']);
        }

        return $recordId;
    }

    public function records(Request $request, string $id): array
    {
        return DnsAutomation::listZoneRecords($this->actor($request)->orgId, $this->uuid($id));
    }

    public function createRecord(Request $request, string $id): array
    {
        $actor = $this->actor($request);

        return DnsAutomation::createZoneRecord($actor, $this->uuid($id), $this->recordBody($request));
    }

    public function updateRecord(Request $request, string $id, string $recordId): array
    {
        $actor = $this->actor($request);

        return DnsAutomation::updateZoneRecord($actor, $this->uuid($id), $this->recordId($recordId), $this->recordBody($request));
    }

    public function deleteRecord(Request $request, string $id, string $recordId): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, ['name' => ['present', self::text(253)], 'confirmSensitive' => ['sometimes', self::bool()]]);

        return DnsAutomation::deleteZoneRecord($actor, $id, $this->recordId($recordId), $b);
    }
}
