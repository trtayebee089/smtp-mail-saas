<?php

namespace App\Http\Controllers;

use App\Jobs\RunToolPush;
use App\Services\Audit;
use App\Services\ToolExport;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sending tools (Instantly, Smartlead): accounts, pushing mailboxes through the tool's API, and the CSV files in
 * the tools' layouts. Port of the tool routes in apps/api/src/routes/connect.ts.
 */
class ToolController extends Controller
{
    private static function strictBool(): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
    }

    /** @return array<string, mixed> */
    private static function pushRules(): array
    {
        return [
            'toolAccountId' => 'required|uuid', 'mailboxIds' => 'sometimes|array|list|max:5000', 'mailboxIds.*' => 'uuid',
            'providerId' => 'sometimes|uuid', 'force' => ['sometimes', self::strictBool()],
        ];
    }

    public function index(Request $request)
    {
        return response()->json(ToolExport::listToolAccounts($this->actor($request)->orgId));
    }

    public function store(Request $request): array
    {
        $b = $this->body($request, ['kind' => 'required|string|in:instantly,smartlead', 'name' => 'required|string', 'apiKey' => 'required|string|min:10|max:500']);
        $b['name'] = trim($b['name']);
        if (mb_strlen($b['name']) < 2 || mb_strlen($b['name']) > 80) {
            Validator::make([], [])->after(fn ($v) => $v->errors()->add('name', 'Expected 2 to 80 characters'))->validate();
        }

        return ToolExport::createToolAccount($this->actor($request), $b);
    }

    public function key(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, ['apiKey' => 'required|string|min:10|max:500']);
        ToolExport::setToolAccountKey($this->actor($request), $id, $b['apiKey']);

        return ['ok' => true];
    }

    public function destroy(Request $request, string $id): array
    {
        ToolExport::deleteToolAccount($this->actor($request), $this->uuid($id));

        return ['ok' => true];
    }

    public function verify(Request $request, string $id): array
    {
        return ToolExport::verifyToolAccount($this->actor($request), $this->uuid($id));
    }

    public function preview(Request $request): array
    {
        return ToolExport::pushPreview($this->actor($request)->orgId, $this->body($request, self::pushRules()));
    }

    public function push(Request $request): array
    {
        $b = $this->body($request, [...self::pushRules(), 'confirm' => ['required', function (string $attr, mixed $v, Closure $fail) {
            if ($v !== true) {
                $fail('Expected true');
            }
        }]]);
        $r = ToolExport::startPush($this->actor($request), $b);
        if ($r['queued'] <= 5) {
            ToolExport::runPush($r['runId'], ['spacingMs' => 0]);

            return [...$r, 'mode' => 'inline'];
        }
        RunToolPush::dispatch($r['runId']);

        return [...$r, 'mode' => 'queued'];
    }

    public function runs(Request $request)
    {
        return response()->json(ToolExport::listPushRuns($this->actor($request)->orgId));
    }

    public function run(Request $request, string $id): array
    {
        return ToolExport::getPushRun($this->actor($request)->orgId, $this->uuid($id));
    }

    private static function csv(string $csv, string $filename, bool $noStore = false): Response
    {
        $headers = ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$filename\""];
        if ($noStore) {
            $headers['Cache-Control'] = 'no-store';
        }

        return response($csv, 200, $headers);
    }

    /** CSV in a tool's layout: the password columns are always empty. */
    public function export(Request $request, string $format): Response
    {
        $f = Validator::make($request->query(), ['providerId' => 'sometimes|uuid', 'status' => 'sometimes|string|max:20', 'ids' => 'sometimes|string|max:200000'])->validate();
        $kind = str_replace('.csv', '', $format);
        $actor = $this->actor($request);
        $ids = isset($f['ids']) ? array_values(array_filter(explode(',', $f['ids']), fn ($x) => Str::isUuid($x))) : null;
        $out = ToolExport::exportToolCsv($actor->orgId, $kind, ['providerId' => $f['providerId'] ?? null, 'status' => $f['status'] ?? null, 'mailboxIds' => $ids]);
        Audit::log($actor, 'mailbox.export', ['type' => 'mailbox'], ['format' => $kind, 'rows' => $out['count'], 'passwords' => 'not included']);

        return self::csv($out['csv'], "mailboxes-$kind-".gmdate('Y-m-d').'.csv');
    }

    /** Ready-to-import file WITH passwords (like Maildoso's). Owner only, typed confirmation, rate-limited, never cached. */
    public function exportWithPasswords(Request $request, string $format): Response
    {
        $b = $this->body($request, [
            'confirm' => 'required|string|max:100', 'providerId' => 'sometimes|uuid', 'status' => 'sometimes|string|max:20',
            'ids' => 'sometimes|array|list|max:20000', 'ids.*' => 'uuid',
        ]);
        if ($b['confirm'] !== ToolExport::PASSWORD_EXPORT_CONFIRMATION) {
            throw ApiError::badRequest('Type "'.ToolExport::PASSWORD_EXPORT_CONFIRMATION.'" to include passwords');
        }
        $kind = str_replace('.csv', '', $format);
        $actor = $this->actor($request);
        $out = ToolExport::exportToolCsv($actor->orgId, $kind, ['providerId' => $b['providerId'] ?? null, 'status' => $b['status'] ?? null, 'mailboxIds' => $b['ids'] ?? null], ['includePasswords' => true]);
        // The audit entry says who, how many and which format; never a value. Its "passwords"-like keys would be redacted anyway.
        Audit::log($actor, 'mailbox.export_with_passwords', ['type' => 'mailbox'], [
            'format' => $kind, 'rows' => $out['count'], 'withPassword' => $out['withPassword'],
            'filter' => ['providerId' => $b['providerId'] ?? null, 'status' => $b['status'] ?? null, 'ids' => count($b['ids'] ?? [])],
        ]);

        return self::csv($out['csv'], "mailboxes-$kind-with-passwords-".gmdate('Y-m-d').'.csv', true);
    }
}
