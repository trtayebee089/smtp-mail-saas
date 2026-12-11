<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Services\Audit;
use App\Services\Auth;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Settings → API tokens. Port of the /api/api-tokens routes. */
class ApiTokenController extends Controller
{
    public function index(Request $request)
    {
        return ApiToken::where('org_id', $this->actor($request)->orgId)->orderByDesc('created_at')
            ->get(['id', 'name', 'token_prefix', 'role', 'last_used_at', 'revoked_at', 'created_at']);
    }

    public function store(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, ['name' => 'required|string|min:2|max:80', 'role' => 'required|string|in:operator,viewer,admin']);
        if (! $actor->canGrant($b['role'])) {
            throw ApiError::forbidden('Only owners can create admin tokens');
        }
        $t = Auth::newApiToken();
        $row = ApiToken::create([
            'org_id' => $actor->orgId, 'name' => $b['name'], 'token_prefix' => $t['prefix'],
            'token_hash' => $t['hash'], 'role' => $b['role'], 'created_by' => $actor->userId,
        ]);
        Audit::log($actor, 'api_token.create', ['type' => 'api_token', 'id' => $row->id], ['name' => $b['name'], 'role' => $b['role']]);

        return ['id' => $row->id, 'token' => $t['raw'], 'note' => 'Shown once. Store it in your secrets manager.'];
    }

    public function destroy(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        DB::table('api_tokens')->where('id', $id)->where('org_id', $actor->orgId)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Audit::log($actor, 'api_token.revoke', ['type' => 'api_token', 'id' => $id]);

        return ['ok' => true];
    }
}
