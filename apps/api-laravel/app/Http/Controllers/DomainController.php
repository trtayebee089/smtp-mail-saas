<?php

namespace App\Http\Controllers;

use App\Jobs\CheckDomainDns;
use App\Services\Domains;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Domains. Port of the /api/domains routes in apps/api/src/routes/index.ts
 * (reading: viewer, adding and changing: operator, suspending and deleting: admin).
 *
 * Not ported yet: the automatic setup after a domain is added (DNS host, registrar and mail server detection).
 * Until it is, a new domain is returned with setup.error saying so; nothing is guessed.
 */
class DomainController extends Controller
{
    private const SETUP_NOT_PORTED = 'Automatic setup is not available on this API yet. Choose the mail server on the domain and run the DNS check.';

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
        $b = $this->body($request, [...self::rules(false), 'autoSetup' => ['sometimes', self::strictBool()]]);
        $d = Domains::create($this->actor($request), $b);
        if (($b['autoSetup'] ?? true) === false) {
            return $d;
        }

        return [...$d, 'setup' => ['error' => self::SETUP_NOT_PORTED]];
    }

    public function import(Request $request): array
    {
        $b = $this->body($request, [
            'csv' => 'required|string|min:1|max:5000000', 'providerId' => ['sometimes', 'nullable', 'uuid'], 'autoSetup' => ['sometimes', self::strictBool()],
        ]);
        $res = Domains::importCsv($this->actor($request), $b['csv'], $b['providerId'] ?? null);

        // Automatic setup is not ported yet, so it runs for none of the new domains.
        return [...$res, 'autoSetup' => ['ran' => 0, 'skipped' => $res['summary']['created']]];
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
