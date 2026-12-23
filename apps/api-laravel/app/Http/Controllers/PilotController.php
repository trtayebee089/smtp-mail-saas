<?php

namespace App\Http\Controllers;

use App\Services\Pilot;
use App\Services\Placement;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pilot: seed inboxes (IMAP), placement tests and the go / no-go report. Port of apps/api/src/routes/pilot.ts
 * (reading: viewer, running tests and checks: operator, seed inboxes and their credentials: admin).
 * A seed inbox password is write-only: it goes to the vault and is never returned or logged.
 */
class PilotController extends Controller
{
    private static function int(int $min, int $max): Closure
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

    /** A text value (never a number or a list) of a bounded length. */
    private static function text(int $min, int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($min, $max) {
            if (! is_string($v) || mb_strlen($v) < $min || mb_strlen($v) > $max) {
                $fail($min > 0 ? "Expected text of $min to $max characters" : "Expected text of at most $max characters");
            }
        };
    }

    /** @return array<string, mixed> */
    private static function spamFolderRules(): array
    {
        return ['spamFolders' => ['sometimes', 'array', 'list', 'max:10'], 'spamFolders.*' => [self::text(0, 200)]];
    }

    /** The JSON body with these keys trimmed first, like zod's .trim(). */
    private function trimmed(Request $request, array $keys): array
    {
        $body = $request->json()->all();
        foreach ($keys as $k) {
            if (isset($body[$k]) && is_string($body[$k])) {
                $body[$k] = trim($body[$k]);
            }
        }

        return $body;
    }

    /**
     * ?from=&to= as dates; by default the 30 days up to one minute from now.
     *
     * @return array{from: Carbon, to: Carbon}
     */
    private function range(Request $request): array
    {
        $parse = function (string $key) use ($request): ?Carbon {
            $v = $request->query($key);
            if ($v === null) {
                return null;
            }
            try {
                if (! is_string($v) || trim($v) === '') {
                    throw new \InvalidArgumentException;
                }

                return (preg_match('/^-?\d+$/', $v) ? Carbon::createFromTimestampMs((int) $v) : Carbon::parse($v, 'UTC'))->utc();
            } catch (Throwable) {
                throw ValidationException::withMessages([$key => 'Invalid date']);
            }
        };
        $from = $parse('from');
        $to = $parse('to') ?? now()->utc()->addMinute();

        return ['from' => $from ?? $to->copy()->subDays(30), 'to' => $to];
    }

    // ---------------- Seed inboxes ----------------

    public function seeds(Request $request)
    {
        return response()->json(Placement::listSeeds($this->actor($request)->orgId));
    }

    public function createSeed(Request $request): array
    {
        $b = $this->body($request, [
            'email' => ['required', 'string', 'email'],
            'providerLabel' => ['required', 'string', 'in:'.implode(',', Placement::LABELS)],
            'imapHost' => ['required', self::text(1, 253)],
            'imapPort' => ['sometimes', 'required', self::int(1, 65535)],
            'imapUsername' => ['sometimes', 'nullable', self::text(0, 320)],
            'password' => ['required', self::text(1, 500)],
            ...self::spamFolderRules(),
        ]);

        return Placement::createSeed($this->actor($request), [...$b, 'imapPort' => $b['imapPort'] ?? 993]);
    }

    public function updateSeed(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, [
            'enabled' => ['sometimes', 'required', self::bool()],
            'password' => ['sometimes', 'required', self::text(1, 500)],
            'providerLabel' => ['sometimes', 'string', 'in:'.implode(',', Placement::LABELS)],
            ...self::spamFolderRules(),
        ]);
        Placement::updateSeed($this->actor($request), $id, $b);

        return ['ok' => true];
    }

    public function checkSeed(Request $request, string $id): array
    {
        return Placement::checkSeedConnection($this->actor($request), $this->uuid($id));
    }

    // ---------------- Placement tests ----------------

    public function tests(Request $request)
    {
        return response()->json(Placement::listPlacementTests($this->actor($request)->orgId));
    }

    public function test(Request $request, string $id): array
    {
        return Placement::getPlacementTest($this->actor($request)->orgId, $this->uuid($id));
    }

    public function createTest(Request $request): array
    {
        $b = Validator::make($this->trimmed($request, ['name', 'fromName', 'subject']), [
            'name' => ['required', self::text(2, 200)],
            'mailboxIds' => ['required', 'array', 'list', 'min:1', 'max:1000'], 'mailboxIds.*' => ['uuid'],
            'seedIds' => ['required', 'array', 'list', 'min:1', 'max:50'], 'seedIds.*' => ['uuid'],
            'fromName' => ['required', self::text(1, 120)],
            'subject' => ['required', self::text(1, 250)],
            'text' => ['required', self::text(1, 50_000)],
            'includeUnsubscribe' => ['sometimes', 'required', self::bool()],
            'physicalAddress' => ['sometimes', 'nullable', self::text(0, 300)],
            'waitMinutes' => ['sometimes', 'required', self::int(0, 120)],
            'timeoutMinutes' => ['sometimes', 'required', self::int(5, 1440)],
        ])->validate();

        return Placement::createPlacementTest($this->actor($request), [
            ...$b, 'includeUnsubscribe' => $b['includeUnsubscribe'] ?? true, 'waitMinutes' => $b['waitMinutes'] ?? 5, 'timeoutMinutes' => $b['timeoutMinutes'] ?? 60,
        ]);
    }

    public function checkTest(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        Placement::getPlacementTest($this->actor($request)->orgId, $id);   // ownership check

        return Placement::checkPlacement($id);
    }

    public function cancelTest(Request $request, string $id): array
    {
        Placement::cancelPlacementTest($this->actor($request), $this->uuid($id));

        return ['ok' => true];
    }

    // ---------------- Report ----------------

    public function report(Request $request): array
    {
        return Pilot::pilotReport($this->actor($request)->orgId, $this->range($request));
    }

    public function reportMarkdown(Request $request)
    {
        $md = Pilot::reportMarkdown(Pilot::pilotReport($this->actor($request)->orgId, $this->range($request)));

        return response($md, 200, [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="pilot-report-'.gmdate('Y-m-d').'.md"',
        ]);
    }

    public function reportCsv(Request $request)
    {
        $level = Validator::make($request->query(), ['level' => 'sometimes|in:mailbox,domain'])->validate()['level'] ?? 'mailbox';
        $range = $this->range($request);
        $orgId = $this->actor($request)->orgId;
        $rows = $level === 'mailbox' ? Pilot::mailboxRows($orgId, $range) : Pilot::domainRows($orgId, $range);

        return response(Pilot::toCsv($rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="pilot-'.$level.'s-'.gmdate('Y-m-d').'.csv"',
        ]);
    }
}
