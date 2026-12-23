<?php

namespace App\Http\Controllers;

use App\Services\Allocation;
use App\Services\Provisioning;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Provisioning batches and jobs, the bulk allocation planner and the capacity report. Port of the
 * /api/provisioning and /api/capacity routes in apps/api/src/routes/index.ts and routes/scale.ts
 * (reading: viewer, everything else: operator).
 */
class ProvisioningController extends Controller
{
    /** Lists of up to 10,000 entries are checked by hand: the validator's wildcard rules are too slow for them. */
    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function optionalText(array $from, string $key, int $max, string $field, int $min = 0): ?string
    {
        if (! array_key_exists($key, $from)) {
            return null;
        }
        $v = $from[$key];
        if (! is_string($v) || mb_strlen($v) > $max || mb_strlen($v) < $min) {
            self::fail($field, $min ? "Expected text of $min to $max characters" : "Expected text of at most $max characters");
        }

        return $v;
    }

    private static function optionalInt(array $from, string $key, int $min, int $max): ?int
    {
        if (! array_key_exists($key, $from)) {
            return null;
        }
        if (! is_int($from[$key]) || $from[$key] < $min || $from[$key] > $max) {
            self::fail($key, "Expected a whole number from $min to $max");
        }

        return $from[$key];
    }

    /** @return list<mixed> */
    private static function items(array $from, string $key, int $min, int $max, bool $required): array
    {
        if (! array_key_exists($key, $from)) {
            if ($required) {
                self::fail($key, 'Required');
            }

            return [];
        }
        $v = $from[$key];
        if (! is_array($v) || ! array_is_list($v)) {
            self::fail($key, 'Expected a list');
        }
        if (count($v) < $min || count($v) > $max) {
            self::fail($key, "Expected $min to $max entries");
        }

        return $v;
    }

    public function batches(Request $request)
    {
        return response()->json(Provisioning::listBatches($this->actor($request)->orgId));
    }

    public function batch(Request $request, string $id): array
    {
        return Provisioning::getBatch($this->actor($request)->orgId, $this->uuid($id));
    }

    /** Creates mailboxes on one domain: every address is checked, capacity reserved, one job queued per mailbox. */
    public function createBatch(Request $request): array
    {
        $in = $request->json()->all();
        if (! is_string($in['domainId'] ?? null) || ! Str::isUuid($in['domainId'])) {
            self::fail('domainId', 'Invalid uuid');
        }
        $b = ['domainId' => $in['domainId'], 'mailboxes' => []];
        foreach (self::items($in, 'mailboxes', 1, 1000, true) as $i => $m) {
            if (! is_array($m) || ! array_key_exists('localPart', $m)) {
                self::fail("mailboxes.$i.localPart", 'Required');
            }
            $spec = ['localPart' => self::optionalText($m, 'localPart', 64, "mailboxes.$i.localPart", 1)];
            foreach (['firstName', 'lastName'] as $k) {
                $v = self::optionalText($m, $k, 100, "mailboxes.$i.$k");
                if ($v !== null) {
                    $spec[$k] = $v;
                }
            }
            $b['mailboxes'][] = $spec;
        }
        $label = self::optionalText($in, 'label', 200, 'label');
        if ($label !== null) {
            $b['label'] = $label;
        }
        $limit = self::optionalInt($in, 'dailyLimit', 0, 10000);
        if ($limit !== null) {
            $b['dailyLimit'] = $limit;
        }

        return Provisioning::requestCreateBatch($this->actor($request), $b);
    }

    public function retryJob(Request $request, string $id): array
    {
        return Provisioning::retryJob($this->actor($request), $this->uuid($id));
    }

    public function cancelJob(Request $request, string $id): array
    {
        return Provisioning::cancelJob($this->actor($request), $this->uuid($id));
    }

    /** @return array<string, mixed> the allocation body of both routes, checked like the zod schema did */
    private function allocationBody(Request $request): array
    {
        $in = $request->json()->all();
        $b = ['identities' => [], 'pattern' => 'first.last', 'includeNotReady' => false];
        foreach (self::items($in, 'identities', 1, 10000, true) as $i => $id) {
            if (! is_array($id)) {
                self::fail("identities.$i", 'Expected an object');
            }
            $one = [];
            foreach (['firstName' => 100, 'lastName' => 100, 'localPart' => 64] as $k => $max) {
                $v = self::optionalText($id, $k, $max, "identities.$i.$k");
                if ($v !== null) {
                    $one[$k] = $v;
                }
            }
            $b['identities'][] = $one;
        }
        if (array_key_exists('pattern', $in)) {
            if (! in_array($in['pattern'], Allocation::PATTERNS, true)) {
                self::fail('pattern', 'Expected one of: '.implode(', ', Allocation::PATTERNS));
            }
            $b['pattern'] = $in['pattern'];
        }
        $max = self::optionalInt($in, 'maxPerDomain', 1, 1000);
        if ($max !== null) {
            $b['maxPerDomain'] = $max;
        }
        if (array_key_exists('domainIds', $in)) {
            $b['domainIds'] = self::items($in, 'domainIds', 0, 5000, false);
            foreach ($b['domainIds'] as $d) {
                if (! is_string($d) || ! Str::isUuid($d)) {
                    self::fail('domainIds', 'Invalid uuid');
                }
            }
        }
        if (array_key_exists('includeNotReady', $in)) {
            if (! is_bool($in['includeNotReady'])) {
                self::fail('includeNotReady', 'Expected true or false');
            }
            $b['includeNotReady'] = $in['includeNotReady'];
        }
        $label = self::optionalText($in, 'label', 200, 'label');
        if ($label !== null) {
            $b['label'] = $label;
        }
        $limit = self::optionalInt($in, 'dailyLimit', 0, 10000);
        if ($limit !== null) {
            $b['dailyLimit'] = $limit;
        }

        return $b;
    }

    public function allocationPlan(Request $request): array
    {
        return Allocation::planAllocation($this->actor($request)->orgId, $this->allocationBody($request));
    }

    public function allocationApply(Request $request): array
    {
        $b = $this->allocationBody($request);
        if ($request->json('confirm') !== true) {
            self::fail('confirm', 'Invalid literal value, expected true');
        }
        if (count($b['identities']) > 5000) {
            throw ApiError::badRequest('Apply at most 5,000 identities at a time');
        }

        return Allocation::applyAllocation($this->actor($request), $b);
    }
}
