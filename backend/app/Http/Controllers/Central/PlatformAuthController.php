<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\SuperAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PlatformAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['login' => 'required|string|max:255', 'password' => 'required|string|max:255']);
        $admin = SuperAdmin::where('email', strtolower($data['login']))->where('is_active', true)->first();

        // Hash even when there is no such admin, so response time does not reveal which emails exist.
        $valid = $admin ? Hash::check($data['password'], $admin->password) : ! Hash::make($data['password']);
        if (! $valid) {
            throw ValidationException::withMessages(['login' => 'These credentials are not correct.']);
        }

        $admin->update(['last_login_at' => now()]);
        $request->setUserResolver(fn () => $admin);
        ActivityLog::record('admin.login');

        return response()->json(['token' => $admin->createToken('web')->plainTextToken, 'user' => $admin->only('id', 'name', 'email')]);
    }

    public function user(Request $request): JsonResponse
    {
        return response()->json($request->user()->only('id', 'name', 'email'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(status: 204);
    }
}
