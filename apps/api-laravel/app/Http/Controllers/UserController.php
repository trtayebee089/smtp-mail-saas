<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use App\Support\Passwords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Settings → Administrators. Port of the /api/users routes in apps/api/src/routes/index.ts. */
class UserController extends Controller
{
    private const ROLES = 'in:owner,admin,operator,viewer';

    public function index(Request $request)
    {
        return User::where('org_id', $this->actor($request)->orgId)->orderBy('created_at')
            ->get(['id', 'email', 'name', 'role', 'disabled_at', 'last_login_at', 'created_at']);
    }

    public function store(Request $request): array
    {
        $actor = $this->actor($request);
        $b = $this->body($request, [
            'email' => 'required|string|email', 'name' => 'required|string|min:1|max:120',
            'role' => 'required|string|'.self::ROLES, 'password' => 'required|string|min:12|max:200',
        ]);
        if (! $actor->canGrant($b['role'])) {
            throw ApiError::forbidden('Only owners can create admins or owners');
        }
        $email = strtolower($b['email']);
        if (DB::table('users')->where('email', $email)->exists()) {
            throw ApiError::badRequest('A user with that email exists');
        }
        $u = User::create([
            'org_id' => $actor->orgId, 'email' => $email, 'name' => $b['name'], 'role' => $b['role'],
            'password_hash' => Passwords::hash($b['password']),
        ]);
        Audit::log($actor, 'user.create', ['type' => 'user', 'id' => $u->id], ['email' => $u->email, 'role' => $u->role]);

        return ['id' => $u->id, 'email' => $u->email, 'name' => $u->name, 'role' => $u->role];
    }

    public function update(Request $request, string $id): array
    {
        $actor = $this->actor($request);
        $id = $this->uuid($id);
        $b = $this->body($request, [
            'role' => 'sometimes|string|'.self::ROLES, 'disabled' => 'sometimes|boolean',
            'password' => 'sometimes|string|min:12|max:200',
        ]);
        $target = DB::table('users')->where('id', $id)->where('org_id', $actor->orgId)->first();
        if (! $target) {
            throw ApiError::notFound('User');
        }
        if (! $actor->canGrant($target->role) || (isset($b['role']) && ! $actor->canGrant($b['role']))) {
            throw ApiError::forbidden('Only owners can modify admins or owners');
        }
        if ($id === $actor->userId && (! empty($b['disabled']) || (isset($b['role']) && $b['role'] !== $target->role))) {
            throw ApiError::badRequest('You cannot disable yourself or change your own role');
        }
        $changes = [];
        if (isset($b['role'])) {
            $changes['role'] = $b['role'];
        }
        if (array_key_exists('disabled', $b)) {
            $changes['disabled_at'] = $b['disabled'] ? now() : null;
        }
        if (isset($b['password'])) {
            $changes['password_hash'] = Passwords::hash($b['password']);
        }
        if ($changes) {
            DB::table('users')->where('id', $id)->update($changes);
        }
        if (! empty($b['disabled']) || isset($b['password'])) {
            DB::table('sessions')->where('user_id', $id)->delete();
        }
        Audit::log($actor, 'user.update', ['type' => 'user', 'id' => $id], array_filter([
            'role' => $b['role'] ?? null,
            'disabled' => array_key_exists('disabled', $b) ? (bool) $b['disabled'] : null,
            'passwordReset' => isset($b['password']),
        ], fn ($v) => $v !== null));

        return ['ok' => true];
    }
}
