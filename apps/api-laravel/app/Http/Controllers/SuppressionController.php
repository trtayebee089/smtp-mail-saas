<?php

namespace App\Http\Controllers;

use App\Services\Suppressions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** The suppression list. Port of the /api/suppressions routes in apps/api/src/routes/index.ts. Full mode only. */
class SuppressionController extends Controller
{
    public function index(Request $request): array
    {
        $f = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200', 'sort' => 'sometimes|string',
            'dir' => 'sometimes|in:asc,desc', 'search' => 'sometimes|string|max:200', 'reason' => 'sometimes|string',
        ])->validate();

        return Suppressions::listSuppressions($this->actor($request)->orgId, [
            'page' => (int) ($f['page'] ?? 1), 'pageSize' => (int) ($f['pageSize'] ?? 50), 'search' => $f['search'] ?? null, 'reason' => $f['reason'] ?? null,
        ]);
    }

    public function store(Request $request): array
    {
        $b = $this->body($request, [
            'entries' => 'required|array|list|min:1|max:10000', 'entries.*' => 'array',
            'entries.*.email' => 'required|string|max:320', 'entries.*.reason' => 'sometimes|string',
        ]);

        // Only email and reason are read from the request (the source of a manual entry is always "manual").
        return Suppressions::addSuppressions($this->actor($request), array_map(
            fn (array $e) => ['email' => $e['email'], 'reason' => $e['reason'] ?? null], $b['entries']));
    }

    public function import(Request $request): array
    {
        $b = $this->body($request, ['csv' => 'required|string|min:1|max:5000000']);

        return Suppressions::importSuppressionsCsv($this->actor($request), $b['csv']);
    }

    public function export(Request $request)
    {
        return response(Suppressions::exportSuppressionsCsv($this->actor($request)->orgId), 200, [
            'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="suppressions.csv"',
        ]);
    }

    public function destroy(Request $request, string $id): array
    {
        if (! preg_match('/^-?\d+$/', $id)) {
            throw ValidationException::withMessages(['id' => 'Expected a whole number']);
        }
        $b = $this->body($request, ['justification' => 'present|string']);

        return Suppressions::removeSuppression($this->actor($request), (int) $id, $b['justification']);
    }

    public function check(Request $request): array
    {
        $b = $this->body($request, ['emails' => 'required|array|list|min:1|max:10000', 'emails.*' => 'string|max:320']);

        return ['suppressed' => (object) Suppressions::isSuppressed($this->actor($request)->orgId, $b['emails'])];
    }
}
