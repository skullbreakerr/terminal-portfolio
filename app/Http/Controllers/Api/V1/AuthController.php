<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Place;
use App\Models\User;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends BaseApiController
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'string'],
            'phone' => ['nullable', 'string'],
            'identifier' => ['nullable', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $identifier = $validated['identifier'] ?? $validated['email'] ?? $validated['phone'] ?? '';
        if ($identifier === '') {
            throw ValidationException::withMessages([
                'email' => ['Please provide an email address or phone number.'],
            ]);
        }

        $user = User::with('roles', 'placeAssignments.place')
            ->where('email', $identifier)
            ->orWhere('phone', $identifier)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->status !== 'ACTIVE') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is currently inactive.',
            ], 403);
        }

        $token = $user->createToken($validated['device_name'] ?? 'web-spa')->plainTextToken;
        AuditService::log($user, 'USER_LOGIN', 'User', $user->id, [], $request);

        return $this->ok([
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatMePayload($user),
        ], 'Authenticated successfully.');
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->actor($request)->load('roles', 'placeAssignments.place');

        return $this->ok($this->formatMePayload($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $request->user()?->currentAccessToken()?->delete();
        AuditService::log($user, 'USER_LOGOUT', 'User', $user->id, [], $request);

        return $this->ok(null, 'Logged out successfully.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $validated['email'])
            ->first();

        if (! $record || ! Hash::check($validated['token'], $record->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or already consumed password reset token.',
            ], 422);
        }

        if ($record->created_at && Carbon::parse($record->created_at)->lt(now()->subMinutes(60))) {
            DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

            return response()->json([
                'success' => false,
                'message' => 'This password reset link has expired. Please request a new reset link from an administrator.',
            ], 422);
        }

        $user = User::where('email', $validated['email'])->firstOrFail();

        DB::transaction(function () use ($user, $validated) {
            $user->update([
                'password' => Hash::make($validated['password']),
                'force_password_change' => false,
                'password_changed_at' => now(),
            ]);

            // Single-use token consumption + revoke active Sanctum tokens
            DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();
            $user->tokens()->delete();
        });

        AuditService::log($user, 'PASSWORD_RESET_COMPLETED', 'User', $user->id, [], $request);

        return $this->ok(null, 'Password has been set successfully. You may now sign in.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $this->actor($request)->load('roles', 'placeAssignments.place');

        $rules = [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
        if (! $user->force_password_change) {
            $rules['current_password'] = ['required', 'string'];
        } else {
            $rules['current_password'] = ['nullable', 'string'];
        }

        $validated = $request->validate($rules);

        if (! empty($validated['current_password']) && ! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Current password does not match our records.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($validated['password']),
            'force_password_change' => false,
            'password_changed_at' => now(),
        ]);

        AuditService::log($user, 'PASSWORD_CHANGED', 'User', $user->id, [], $request);

        return $this->ok($this->formatMePayload($user->fresh('roles', 'placeAssignments.place')), 'Password updated successfully.');
    }

    private function formatMePayload(User $user): array
    {
        $role = $user->primaryRole();
        $places = $user->isAdmin()
            ? Place::select('id', 'code', 'name', 'timezone')->get()
            : $user->placeAssignments->where('is_active', true)->map(fn ($a) => [
                'id' => $a->place?->id,
                'code' => $a->place?->code,
                'name' => $a->place?->name,
                'timezone' => $a->place?->timezone,
                'assignment_type' => $a->assignment_type,
                'can_approve' => $a->can_approve,
            ])->values();

        return [
            'id' => $user->id,
            'user_code' => $user->user_code,
            'member_code' => $user->member_code,
            'employee_code' => $user->employee_code,
            'joining_date' => $user->joining_date?->toDateString(),
            'force_password_change' => (bool) $user->force_password_change,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $role,
            'roles' => $user->roles->pluck('name')->values(),
            'access_type' => $user->access_type,
            'self_attendance_allowed' => $user->self_attendance_allowed,
            'status' => $user->status,
            'places' => $places,
            'capabilities' => [
                'can_manage_roles' => $role === 'ADMIN',
                'can_manage_users' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
                'can_manage_places' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
                'can_manage_schedules' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
                'can_mark_attendance' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
                'can_approve' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
                'can_view_audit' => in_array($role, ['ADMIN', 'SUB_ADMIN'], true),
            ],
        ];
    }
}
