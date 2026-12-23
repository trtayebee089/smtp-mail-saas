<?php

namespace App\Http\Controllers;

use App\Jobs\CheckDomainDns;
use App\Services\Domains;
use App\Services\DomainSetup;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Domains. Port of the /api/domains routes in apps/api/src/routes/index.ts
 * (reading: viewer, adding and changing: operator, suspending and deleting: admin).
 *
 * A new domain gets the automatic setup (DNS host, registrar and mail server detection, all read-only) unless the
 * caller sends autoSetup: false. Detection never blocks the domain from being added.
 */
class DomainController extends Controller
{
    /** Imports larger than this skip the automatic setup; "Detect & link all" on the DNS page covers them. */
    private const AUTO_SETUP_IMPORT_MAX = 25;

    /** @return array<string, mixed> */
    private static function rules(bool $partial): array
    {
        $string = fn (int $max) => function (string $attr, mixed $v, Closure $fail) use ($max) {
            if (! is_string($v) || mb_strlen($v) > $max) {
                $fail("Expected text of at most $max characters");
            }
        };

        return [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'min:1', 'max:260'],
            'registrar' => ['sometimes', 'nullable', $string(120)],
            'dnsProvider' => ['sometimes', 'nullable', $string(120)],
            'providerId' => ['sometimes', 'nullable', 'uuid'],
            'mailboxCapacity' => ['sometimes', function (string $attr, mixed $v, Closure $fail) {
                if (! is_int($v) || $v < 0 || $v > 1000) {
                    $fail('Expected a whole number from 0 to 1000');
                }
            }],
            'dkimSelector' => ['sometimes', 'nullable', function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || ($v !== '' && ! preg_match('/^[a-z0-9._-]{1,63}$/i', $v))) {
                    $fail('Invalid DKIM selector');
                }
            }],
            'notes' => ['sometimes', 'nullable', $string(2000)],
        ];
    }

    private static function strictBool(): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
    }

    public function index(Request $request): array
    {
        $f = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200', 'sort' => 'sometimes|string',
            'dir' => 'sometimes|in:asc,desc', 'search' => 'sometimes|string|max:200',
            'status' => 'sometimes|in:'.implode(',', Domains::STATUSES), 'providerId' => 'sometimes|uuid',
        ])->validate();

        return Domains::list($this->actor($request)->orgId, [
            ...$f, 'page' => (int) ($f['page'] ?? 1), 'pageSize' => (int) ($f['pageSize'] ?? 50), 'dir' => $f['dir'] ?? 'desc',
        ]);
    }

    public function show(Request $request, string $id): array
    {
        return Domains::get($this->actor($request)->orgId, $this->uuid($id));
    }

    public function health(Request $request, string $id)
    {
        return response()->json(Domains::healthReport($this->actor($request)->orgId, $this->uuid($id)));
    }

    public function store(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, [...self::rules(false), 'autoSetup' => ['sometimes', self::strictBool()]]);
        $d = Domains::create($actor, $b);
        if (($b['autoSetup'] ?? true) === false) {
            return $d;
        }
        // Detection never blocks the domain from being added: a failure is reported, the domain stays.
        try {
            $setup = DomainSetup::autoSetupDomain($actor, $d['id'], ['capacityGiven' => isset($b['mailboxCapacity'])]);
        } catch (Throwable $e) {
            $setup = ['error' => $e->getMessage()];
        }

        return [...Domains::get($actor->orgId, $d['id']), 'setup' => $setup];
    }

    public function import(Request $request): array
    {
        $b = $this->body($request, [
            'csv' => 'required|string|min:1|max:5000000', 'providerId' => ['sometimes', 'nullable', 'uuid'], 'autoSetup' => ['sometimes', self::strictBool()],
        ]);
        $actor = $this->actor($request);
        $res = Domains::importCsv($actor, $b['csv'], $b['providerId'] ?? null);
        $created = array_values(array_filter(array_map(fn ($r) => $r['result'] === 'created' ? ($r['id'] ?? null) : null, $res['results'])));
        // Small imports get the same automatic setup as a single domain; large ones use "Detect & link all" on the DNS page.
        if (($b['autoSetup'] ?? true) === false || ! $created || count($created) > self::AUTO_SETUP_IMPORT_MAX) {
            return [...$res, 'autoSetup' => ['ran' => 0, 'skipped' => count($created)]];
        }
        $ran = 0;
        foreach ($created as $id) {
            try {
                DomainSetup::autoSetupDomain($actor, $id, ['capacityGiven' => true]);
                $ran++;
            } catch (Throwable) {
                // one domain's failed detection does not stop the others; it can be re-run from the domain page
            }
        }

        return [...$res, 'autoSetup' => ['ran' => $ran, 'skipped' => 0]];
    }

    public function update(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $actor = $this->actor($request);
        $b = $this->body($request, [...self::rules(true), 'status' => ['sometimes', 'string', 'in:suspended,pending']]);
        if (($b['status'] ?? null) === 'suspended' && ! $actor->atLeast('admin')) {
            throw ApiError::forbidden('Suspending a domain requires admin');
        }
        unset($b['name']);                                         // a domain is never renamed

        return Domains::update($actor, $id, $b);
    }

    public function destroy(Request $request, string $id): array
    {
        Domains::delete($this->actor($request), $this->uuid($id));

        return ['ok' => true];
    }

    public function dnsCheck(Request $request, string $id): array
    {
        return Domains::runDnsCheck($this->actor($request)->orgId, $this->uuid($id));
    }

    /** Queues a DNS check for each of the given domains (only this organization's). */
    public function dnsCheckMany(Request $request): array
    {
        $b = $this->body($request, ['ids' => 'required|array|list|min:1|max:5000', 'ids.*' => 'string']);
        foreach ($b['ids'] as $id) {
            if (! Str::isUuid($id)) {
                $this->uuid($id, 'ids');
            }
        }
        $orgId = $this->actor($request)->orgId;
        $ids = DB::table('domains')->where('org_id', $orgId)->whereIn('id', $b['ids'])->pluck('id');
        foreach ($ids as $id) {
            CheckDomainDns::dispatch($orgId, $id);
        }

        return ['queued' => $ids->count()];
    }
}
