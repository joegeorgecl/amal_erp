<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Central\Subscription;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['login' => 'required|string|max:255', 'password' => 'required|string|max:255']);
        $login = strtolower($data['login']);
        // Usernames win over emails, so one person's email can never shadow another's username.
        $user = User::where('username', $login)->first() ?? User::where('email', $login)->first();
        if ($user && (! $user->is_active || $user->password === null)) {
            $user = null;
        }

        // Hash even when there is no such user, so response time does not reveal which accounts exist.
        $valid = $user ? Hash::check($data['password'], $user->password) : ! Hash::make($data['password']);
        if (! $valid) {
            throw ValidationException::withMessages(['login' => 'The username or password is not correct for this shop.']);
        }

        $user->update(['last_login_at' => now()]);
        $request->setUserResolver(fn () => $user);
        AuditLog::record('login', $user);

        return response()->json(['token' => $user->createToken('web')->plainTextToken]);
    }

    /** Sets a password from a single-use link, both for new accounts and for password resets. */
    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|max:100',
            'password' => ['required', 'string', 'max:72', 'confirmed', Password::defaults()],
        ]);

        $user = DB::transaction(function () use ($data) {
            $row = DB::table('user_activations')->where('token_hash', hash('sha256', $data['token']))->lockForUpdate()->first();
            $user = $row && now()->lt($row->expires_at) ? User::where('is_active', true)->find($row->user_id) : null;
            if (! $user) {
                throw new ApiException('invalid_link', 'This link is invalid or has expired. Ask for a new one.');
            }
            DB::table('user_activations')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
            $user->update(['password' => $data['password']]);
            AuditLog::record('password_set', $user);

            return $user;
        });

        return response()->json(['login' => $user->username]);
    }

    public function user(Request $request, AccessControl $access): JsonResponse
    {
        $user = $request->user()->load('assignments.role.permissionRows');
        $sub = Subscription::with('plan')->where('tenant_id', tenant('id'))->first();

        return response()->json([
            ...$user->only('id', 'name', 'username', 'email', 'is_owner'), 'business' => tenant('name'),
            // For showing and hiding menus only. Every request is checked again on the server.
            'permissions' => $user->is_owner
                ? AccessControl::allPermissions()
                : $user->assignments->flatMap(fn ($a) => $a->role->permissions())->unique()->sort()->values(),
            'tenant_wide_permissions' => $user->is_owner
                ? AccessControl::allPermissions()
                : $user->assignments->whereNull('company_id')->flatMap(fn ($a) => $a->role->permissions())->unique()->sort()->values(),
            'subscription' => ['plan' => $sub?->plan->name, 'status' => $sub?->status, 'expires_at' => $sub?->expires_at, 'usable' => false, ...($sub?->standing() ?? []), 'limits' => $sub?->limits()],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(status: 204);
    }
}
