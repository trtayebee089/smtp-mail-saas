<?php

namespace App\Services;

use App\Support\Actor;
use Illuminate\Support\Facades\DB;

/** Port of apps/api/src/services/audit.ts. Metadata is scrubbed of anything that looks like a secret. */
final class Audit
{
    private const SECRET_KEYS = '/pass(word)?|secret|token|api[_-]?key|authorization|cookie|db_?url/i';

    public static function scrub(mixed $meta): mixed
    {
        if (is_array($meta)) {
            $out = [];
            foreach ($meta as $k => $v) {
                $out[$k] = is_string($k) && preg_match(self::SECRET_KEYS, $k) ? '[redacted]' : self::scrub($v);
            }

            return $out;
        }

        return $meta;
    }

    /**
     * @param  array{type?: string|null, id?: string|null}  $target
     * @param  array<string, mixed>  $metadata
     */
    public static function log(Actor $actor, string $action, array $target = [], array $metadata = []): void
    {
        DB::table('audit_logs')->insert([
            'org_id' => $actor->orgId,
            'actor_user_id' => $actor->userId,
            'actor_token_id' => $actor->tokenId,
            'actor_label' => $actor->label,
            'action' => $action,
            'target_type' => $target['type'] ?? null,
            'target_id' => $target['id'] ?? null,
            'metadata' => json_encode((object) self::scrub($metadata), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'ip' => $actor->ip,
        ]);
    }
}
