<?php

namespace App\Http\Controllers;

use App\Providers\Mail\Registry;
use App\Services\Providers;
use App\Support\Validation;
use Closure;
use Illuminate\Http\Request;

/** Mail servers. Port of the /api/providers routes in apps/api/src/routes/index.ts (reading: viewer, changing: owner). */
class ProviderController extends Controller
{
    /**
     * The zod providerSchema as validator rules. JSON types are strict, as they were: a port sent as "587" is refused.
     *
     * @return array<string, mixed>
     */
    private static function rules(bool $partial): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $int = fn (int $min, int $max) => function (string $attr, mixed $v, Closure $fail) use ($min, $max) {
            if (! is_int($v) || $v < $min || $v > $max) {
                $fail("Expected a whole number from $min to $max");
            }
        };
        $bool = function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
        $host = function (string $attr, mixed $v, Closure $fail) {
            if (! is_string($v) || ! Validation::isValidHostname(trim($v))) {
                $fail('Invalid hostname');
            }
        };

        return [
            'name' => [$req, 'string', 'min:2', 'max:80'],
            'kind' => [$req, 'string', 'in:manual,maildoso,dovecot_sql'],
            'config' => ['sometimes', 'array'],
            'smtpHost' => ['sometimes', 'nullable', $host],
            'smtpPort' => ['sometimes', 'nullable', $int(1, 65535)],
            'smtpSecurity' => ['sometimes', 'nullable', 'string', 'in:ssl,starttls,none'],
            'imapHost' => ['sometimes', 'nullable', $host],
            'imapPort' => ['sometimes', 'nullable', $int(1, 65535)],
            'connectTimeoutMs' => ['sometimes', $int(1000, 60000)],
            'authTimeoutMs' => ['sometimes', $int(1000, 60000)],
            'defaultDailyLimit' => ['sometimes', $int(0, 10000)],
            'domainDailyLimit' => ['sometimes', 'nullable', $int(0, 1000000)],
            'maxMailboxesPerDomain' => ['sometimes', $int(1, 1000)],
            'expectedMx' => ['sometimes', 'array', 'list', 'max:10'],
            'expectedMx.*' => [function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || ! Validation::isValidHostname(trim($v))) {
                    $fail('Invalid MX hostname');
                }
            }],
            'spfInclude' => ['sometimes', 'nullable', function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || ! Validation::isValidDnsName($v)) {
                    $fail('Invalid SPF include host');
                }
            }],
            'dkimSelectors' => ['sometimes', 'array', 'list', 'max:10'],
            'dkimSelectors.*' => ['string', 'regex:/^[a-z0-9._-]{1,63}$/i'],
            'enabled' => ['sometimes', $bool],
            'isDefault' => ['sometimes', $bool],
        ];
    }

    /**
     * @return array<string, mixed> the validated body, strings trimmed as zod's .trim() did
     */
    private function input(Request $request, bool $partial): array
    {
        $b = $this->body($request, self::rules($partial));
        foreach (['name', 'smtpHost', 'imapHost', 'spfInclude'] as $k) {
            if (isset($b[$k])) {
                $b[$k] = trim($b[$k]);
            }
        }
        foreach (['expectedMx', 'dkimSelectors'] as $k) {
            if (isset($b[$k])) {
                $b[$k] = array_map('trim', $b[$k]);
            }
        }

        return $b;
    }

    public function kinds(): array
    {
        return Registry::KINDS;
    }

    public function index(Request $request): array
    {
        return Providers::list($this->actor($request)->orgId);
    }

    public function show(Request $request, string $id): array
    {
        return Providers::get($this->actor($request)->orgId, $this->uuid($id));
    }

    public function store(Request $request): array
    {
        return Providers::create($this->actor($request), $this->input($request, false));
    }

    public function update(Request $request, string $id): array
    {
        return Providers::update($this->actor($request), $this->uuid($id), $this->input($request, true));
    }

    public function destroy(Request $request, string $id): array
    {
        Providers::delete($this->actor($request), $this->uuid($id));

        return ['ok' => true];
    }

    public function secret(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, ['secret' => 'required|string|min:1|max:4000']);

        return Providers::setSecret($this->actor($request), $id, $b['secret']);
    }

    public function health(Request $request, string $id): array
    {
        return Providers::health($this->actor($request), $this->uuid($id));
    }

    /** Read-only import of the mail server's own inventory (owner only). dryRun = the plan, nothing written. */
    public function sync(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $bool = function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
        $b = $this->body($request, ['verify' => ['sometimes', $bool], 'dryRun' => ['sometimes', $bool], 'includeNotActive' => ['sometimes', $bool]]);

        return Providers::syncFromProvider($this->actor($request), $id, [
            'verify' => $b['verify'] ?? false, 'dryRun' => $b['dryRun'] ?? false, 'includeNotActive' => $b['includeNotActive'] ?? false,
        ]);
    }
}
