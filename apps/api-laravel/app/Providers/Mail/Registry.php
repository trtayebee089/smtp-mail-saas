<?php

namespace App\Providers\Mail;

use App\Support\ApiError;
use App\Support\Vault;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/providers/registry.ts. The only place that knows the concrete adapter classes;
 * business logic depends on ProviderAdapter alone.
 */
final class Registry
{
    public const KINDS = [
        ['kind' => 'manual', 'label' => 'Manual / existing provider', 'description' => 'Register mailboxes created elsewhere (with credentials) and verify them. Never creates anything.'],
        ['kind' => 'maildoso', 'label' => 'Maildoso API', 'description' => 'Look up, sync and (only when explicitly enabled) create Maildoso SMTP mailboxes through the REST API.'],
        ['kind' => 'dovecot_sql', 'label' => 'Self-hosted Postfix + Dovecot', 'description' => 'Create virtual users in our own mail server database.'],
    ];

    private const JSON_COLUMNS = ['config' => [], 'expected_mx' => [], 'dkim_selectors' => [], 'server_check' => null];

    private const BOOL_COLUMNS = ['enabled', 'is_default', 'last_health_ok'];

    private const DATE_COLUMNS = ['last_health_at', 'server_checked_at', 'created_at', 'updated_at'];

    /** @var array<string, Closure(array<string, mixed>, Closure(): ?string): ProviderAdapter> test overrides */
    private static array $overrides = [];

    /**
     * Test hook: swap a factory (e.g. with a fake adapter). Returns a restore function.
     *
     * @param  Closure(array<string, mixed>, Closure(): ?string): ProviderAdapter  $factory
     */
    public static function override(string $kind, Closure $factory): Closure
    {
        $prev = self::$overrides[$kind] ?? null;
        self::$overrides[$kind] = $factory;

        return function () use ($kind, $prev) {
            if ($prev) {
                self::$overrides[$kind] = $prev;
            } else {
                unset(self::$overrides[$kind]);
            }
        };
    }

    /** @param array<string, mixed> $provider normalised providers row */
    public static function adapterFor(array $provider): ProviderAdapter
    {
        $getSecret = fn (): ?string => ! empty($provider['secret_credential_id'])
            ? Vault::fromConfig()->reveal($provider['secret_credential_id'])
            : null;
        if (isset(self::$overrides[$provider['kind']])) {
            return (self::$overrides[$provider['kind']])($provider, $getSecret);
        }

        return match ($provider['kind']) {
            'manual' => new ManualAdapter,
            'maildoso' => new MaildosoAdapter($provider, $getSecret),
            'dovecot_sql' => new DovecotSqlAdapter($provider, $getSecret),
            default => throw ApiError::badRequest("Unknown provider kind {$provider['kind']}"),
        };
    }

    /** @return array<string, mixed> */
    public static function load(string $id, string $orgId): array
    {
        $row = DB::table('providers')->where('id', $id)->where('org_id', $orgId)->first();
        if (! $row) {
            throw ApiError::notFound('Provider');
        }

        return self::normalize($row);
    }

    /**
     * A providers row as PHP values that encode to the JSON the Node API sent: JSON columns decoded, MySQL's 0/1
     * as booleans, dates as ISO-8601 UTC with milliseconds. The MySQL-only helper column `default_org_id` is dropped.
     *
     * @return array<string, mixed>
     */
    public static function normalize(object|array $row): array
    {
        $r = (array) $row;
        unset($r['default_org_id']);
        foreach (self::JSON_COLUMNS as $col => $empty) {
            if (array_key_exists($col, $r) && is_string($r[$col])) {
                $r[$col] = json_decode($r[$col], true) ?? $empty;
            }
        }
        foreach (self::BOOL_COLUMNS as $col) {
            if (isset($r[$col])) {
                $r[$col] = (bool) $r[$col];
            }
        }
        foreach (self::DATE_COLUMNS as $col) {
            if (! empty($r[$col])) {
                $r[$col] = Carbon::parse($r[$col], 'UTC')->utc()->format('Y-m-d\TH:i:s.v\Z');
            }
        }

        return $r;
    }
}
