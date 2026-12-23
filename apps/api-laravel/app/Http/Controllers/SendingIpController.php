<?php

namespace App\Http\Controllers;

use App\Services\MailServer;
use App\Services\SendingIps;
use Closure;
use Illuminate\Http\Request;

/**
 * Sending IPs of our own mail server, the domain → IP pool, and the deployment check (owner only).
 * Port of the sending-ip routes in apps/api/src/routes/index.ts and the server-check route in routes/scale.ts.
 * The rules (fixed pool, pause instead of re-routing, manual resume) live in App\Services\SendingIps.
 */
class SendingIpController extends Controller
{
    /** A JSON string of at most $max characters ("" allowed), like z.string().max(). */
    public static function text(int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($max) {
            if (! is_string($v) || mb_strlen($v) > $max) {
                $fail("Expected text of at most $max characters");
            }
        };
    }

    public function index(Request $request, string $id): array
    {
        return SendingIps::listSendingIps($this->actor($request)->orgId, $this->uuid($id));
    }

    public function store(Request $request, string $id): array
    {
        $this->uuid($id);
        $b = $this->body($request, [
            'ip' => ['present', function (string $attr, mixed $v, Closure $fail) {
                if (! is_string($v) || mb_strlen(trim($v)) > 45) {
                    $fail('Expected text of at most 45 characters');
                }
            }],
            'transport' => ['present', self::text(20)],
            'expectedPtr' => ['present', self::text(253)],
            'notes' => ['sometimes', 'nullable', self::text(500)],
        ]);

        return SendingIps::addSendingIp($this->actor($request), $id, [...$b, 'ip' => trim($b['ip'])]);
    }

    public function update(Request $request, string $id): array
    {
        $this->uuid($id);
        $b = $this->body($request, [
            'active' => ['sometimes', function (string $attr, mixed $v, Closure $fail) {
                if (! is_bool($v)) {
                    $fail('Expected true or false');
                }
            }],
            'expectedPtr' => ['sometimes', self::text(253)],
            'notes' => ['sometimes', 'nullable', self::text(500)],
        ]);
        SendingIps::updateSendingIp($this->actor($request), $id, $b);

        return ['ok' => true];
    }

    public function poolSize(Request $request, string $id): array
    {
        $this->uuid($id);
        $b = $this->body($request, [
            'size' => ['present', function (string $attr, mixed $v, Closure $fail) {
                if (! is_int($v) || $v < 1 || $v > SendingIps::MAX_POOL) {
                    $fail('Expected a whole number from 1 to '.SendingIps::MAX_POOL);
                }
            }],
        ]);

        return SendingIps::setSendingPoolSize($this->actor($request), $id, $b['size']);
    }

    public function pause(Request $request, string $id): array
    {
        $this->uuid($id);
        $b = $this->body($request, ['reason' => ['present', self::text(500)]]);

        return SendingIps::setSendingIpPaused($this->actor($request), $id, true, $b['reason']);
    }

    public function resume(Request $request, string $id): array
    {
        return SendingIps::setSendingIpPaused($this->actor($request), $this->uuid($id), false, '');
    }

    /** Owner sets a domain's pool (or one IP, the older body shape), with a reason. */
    public function moveDomain(Request $request, string $id): array
    {
        $this->uuid($id);
        $b = $this->body($request, [
            'sendingIpIds' => ['sometimes', 'array', 'list', 'max:'.SendingIps::MAX_POOL],
            'sendingIpIds.*' => ['uuid'],
            'sendingIpId' => ['sometimes', 'nullable', 'uuid'],
            'reason' => ['present', self::text(500)],
        ]);
        $ids = $b['sendingIpIds'] ?? (! empty($b['sendingIpId']) ? [$b['sendingIpId']] : []);

        return SendingIps::setDomainSendingIps($this->actor($request), $id, array_values($ids), $b['reason']);
    }

    /** Targets come from the saved provider settings only. */
    public function serverCheck(Request $request, string $id): array
    {
        return MailServer::runServerCheck($this->actor($request), $this->uuid($id));
    }
}
