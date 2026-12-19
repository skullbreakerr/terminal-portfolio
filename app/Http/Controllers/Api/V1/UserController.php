<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AttendanceRecord;
use App\Models\Place;
use App\Models\PlaceAssignment;
use App\Models\Role;
use App\Models\SessionParticipant;
use App\Models\User;
use App\Models\UserHierarchy;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use App\Services\CommunicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends BaseApiController
{
    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly CommunicationService $comm
    ) {
    }

    public function roles(Request $request): JsonResponse
    {
        return $this->ok(Role::orderBy('id')->get(['id', 'name', 'description']));
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        $query = User::with(['roles', 'hierarchyParent.manager', 'placeAssignments.place'])
            ->when(! $actor->isAdmin(), function ($q) use ($actor) {
                if ($actor->hasRole('MEMBER')) {
                    $q->where('id', $actor->id);
                    return;
                }
                $placeIds = $actor->activePlaceIds();
                $descendantIds = $this->authz->visibleDescendantUserIds($actor);
                $q->where(function ($sub) use ($placeIds, $descendantIds, $actor) {
                    $sub->where('id', $actor->id)
                        ->orWhereIn('id', $descendantIds)
                        ->orWhereHas('placeAssignments', fn ($pa) => $pa->whereIn('place_id', $placeIds)->where('is_active', true));
                });
            });

        if ($type = $request->input('type')) {
            if ($type === 'staff') {
                $query->where('access_type', 'Staff');
            } elseif ($type === 'members') {
                $query->where('access_type', 'Member');
            }
        }

        if ($filter = $request->input('filter')) {
            if (in_array($filter, ['ACTIVE', 'INACTIVE'], true)) {
                $query->where('status', $filter);
            } else {
                $query->whereHas('roles', fn ($r) => $r->where('name', $filter));
            }
        }

        if ($roleFilter = $request->input('roleFilter')) {
            $query->whereHas('roles', fn ($r) => $r->where('name', $roleFilter));
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->whereHas('placeAssignments', fn ($pa) => $pa->where('is_active', true)
                ->whereHas('place', fn ($p) => $p->where('name', $placeFilter)));
        }

        if ($statusFilter = $request->input('statusFilter')) {
            $query->where('status', $statusFilter);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('user_code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('startDate') && $request->filled('endDate')) {
            $query->whereBetween('created_at', [$request->input('startDate'), $request->input('endDate')]);
        }

        $sortMap = [
            'id_syntax' => 'user_code',
            'name' => 'name',
            'updated_at' => 'updated_at',
        ];
        $sortCol = $sortMap[$request->input('sortCol')] ?? 'id';
        $sortDir = strtolower((string) $request->input('sortOrder', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortCol, $sortDir);

        $activeCount = (clone $query)->where('status', 'ACTIVE')->count();
        $paginated = $query->paginate($this->perPage($request));

        $items = $paginated->getCollection()->map(fn (User $u) => $this->transformUser($u))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $activeCount,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', 'unique:users,user_code'],
            'member_code' => ['nullable', 'string', 'max:40', 'unique:users,member_code'],
            'employee_code' => ['nullable', 'string', 'max:40', 'unique:users,employee_code'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'unique:users,email', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:32', 'unique:users,phone', 'required_without:email'],
            'password' => ['nullable', 'string', 'min:8'],
            'force_password_change' => ['nullable', 'boolean'],
            'send_activation_email' => ['nullable', 'boolean'],
            'joining_date' => ['nullable', 'date'],
            'role' => ['required', Rule::in(['ADMIN', 'SUB_ADMIN', 'EMPLOYEE', 'MEMBER'])],
            'access_type' => ['nullable', Rule::in(['Staff', 'Member'])],
            'self_attendance_allowed' => ['boolean'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'primary_place' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'assignments' => ['nullable', 'array'],
        ]);

        $this->authz->assertCanManageUser($actor, new User(), $validated['role']);

        $user = DB::transaction(function () use ($actor, $validated, $request) {
            $userCode = $validated['id_syntax'] ?: 'USR-' . now()->format('Y') . '-' . str_pad((string) (User::withTrashed()->count() + 1), 3, '0', STR_PAD_LEFT);
            $autoGeneratedPassword = empty($validated['password']);
            $user = User::create([
                'user_code' => $userCode,
                'member_code' => $validated['member_code'] ?: null,
                'employee_code' => $validated['employee_code'] ?: null,
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password'] ?? Str::password(20)),
                'force_password_change' => array_key_exists('force_password_change', $validated)
                    ? (bool) $validated['force_password_change']
                    : $autoGeneratedPassword,
                'joining_date' => $validated['joining_date'] ?? now()->toDateString(),
                'access_type' => $validated['access_type'] ?? ($validated['role'] === 'MEMBER' ? 'Member' : 'Staff'),
                'self_attendance_allowed' => $validated['self_attendance_allowed'] ?? true,
                'status' => $validated['status'] ?? 'ACTIVE',
                'address' => $validated['address'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
                'account_created_by' => $actor->id,
            ]);

            $roleModel = Role::where('name', $validated['role'])->firstOrFail();
            $user->roles()->sync([$roleModel->id => ['assigned_by' => $actor->id]]);

            if (! empty($validated['manager_id'])) {
                $this->authz->assertHierarchyNoCycle($user->id, (int) $validated['manager_id']);
                UserHierarchy::create([
                    'child_user_id' => $user->id,
                    'manager_user_id' => (int) $validated['manager_id'],
                    'assigned_by' => $actor->id,
                ]);
            }

            $this->syncPlaceAssignments($actor, $user, $validated['assignments'] ?? [], $validated['primary_place'] ?? null);

            AuditService::log($actor, 'USER_CREATED', 'User', $user->id, ['role' => $validated['role']], $request);

            return $user->load(['roles', 'hierarchyParent.manager', 'placeAssignments.place']);
        });

        if (! empty($validated['send_activation_email']) && $user->email && $actor->isAdmin()) {
            $this->issueTokenAndQueueEmail($actor, $user, 'welcome_activation', $request);
        }

        return $this->ok($this->transformUser($user), 'User created successfully.', [], 201);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isAdmin() && $actor->id !== $user->id) {
            if ($actor->hasRole('EMPLOYEE')) {
                $sharesPlace = count(array_intersect($actor->activePlaceIds(), $user->activePlaceIds())) > 0;
                if (! $sharesPlace) {
                    abort(403, 'Target user is outside your assigned place scope.');
                }
            } else {
                $this->authz->assertCanManageUser($actor, $user);
            }
        }

        $user->load([
            'roles',
            'hierarchyParent.manager',
            'placeAssignments.place',
            'sessionParticipants.classSession.place',
        ]);

        return $this->ok($this->transformUserDetails($user));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', Rule::unique('users', 'user_code')->ignore($user->id)],
            'member_code' => ['nullable', 'string', 'max:40', Rule::unique('users', 'member_code')->ignore($user->id)],
            'employee_code' => ['nullable', 'string', 'max:40', Rule::unique('users', 'employee_code')->ignore($user->id)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id), 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:32', Rule::unique('users', 'phone')->ignore($user->id), 'required_without:email'],
            'joining_date' => ['nullable', 'date'],
            'force_password_change' => ['nullable', 'boolean'],
            'role' => ['required', Rule::in(['ADMIN', 'SUB_ADMIN', 'EMPLOYEE', 'MEMBER'])],
            'access_type' => ['nullable', Rule::in(['Staff', 'Member'])],
            'self_attendance_allowed' => ['boolean'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'primary_place' => ['nullable', 'string'],
            'address' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'assignments' => ['nullable', 'array'],
        ]);

        $this->authz->assertCanManageUser($actor, $user, $validated['role']);

        DB::transaction(function () use ($actor, $user, $validated, $request) {
            $user->update([
                'user_code' => $validated['id_syntax'] ?: $user->user_code,
                'member_code' => array_key_exists('member_code', $validated) ? ($validated['member_code'] ?: null) : $user->member_code,
                'employee_code' => array_key_exists('employee_code', $validated) ? ($validated['employee_code'] ?: null) : $user->employee_code,
                'joining_date' => $validated['joining_date'] ?? $user->joining_date,
                'force_password_change' => array_key_exists('force_password_change', $validated)
                    ? (bool) $validated['force_password_change']
                    : $user->force_password_change,
                'name' => $validated['name'],
                'email' => $validated['email'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'access_type' => $validated['access_type'] ?? $user->access_type,
                'self_attendance_allowed' => $validated['self_attendance_allowed'] ?? $user->self_attendance_allowed,
                'status' => $validated['status'] ?? $user->status,
                'address' => $validated['address'] ?? null,
                'remarks' => $validated['remarks'] ?? null,
            ]);

            $roleModel = Role::where('name', $validated['role'])->firstOrFail();
            $user->roles()->sync([$roleModel->id => ['assigned_by' => $actor->id]]);

            if (array_key_exists('manager_id', $validated)) {
                if ($validated['manager_id']) {
                    $this->authz->assertHierarchyNoCycle($user->id, (int) $validated['manager_id']);
                    UserHierarchy::updateOrCreate(
                        ['child_user_id' => $user->id],
                        ['manager_user_id' => (int) $validated['manager_id'], 'assigned_by' => $actor->id]
                    );
                } else {
                    UserHierarchy::where('child_user_id', $user->id)->delete();
                }
            }

            if (isset($validated['assignments'])) {
                $this->syncPlaceAssignments($actor, $user, $validated['assignments'], $validated['primary_place'] ?? null);
            }

            AuditService::log($actor, 'USER_UPDATED', 'User', $user->id, ['status' => $user->status], $request);
        });

        return $this->ok($this->transformUser($user->fresh(['roles', 'hierarchyParent.manager', 'placeAssignments.place'])), 'User updated successfully.');
    }

    public function updateManager(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManageUser($actor, $user);

        $validated = $request->validate([
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        if ($validated['manager_id']) {
            $this->authz->assertHierarchyNoCycle($user->id, (int) $validated['manager_id']);
            UserHierarchy::updateOrCreate(
                ['child_user_id' => $user->id],
                ['manager_user_id' => (int) $validated['manager_id'], 'assigned_by' => $actor->id]
            );
        } else {
            UserHierarchy::where('child_user_id', $user->id)->delete();
        }

        AuditService::log($actor, 'USER_HIERARCHY_UPDATED', 'User', $user->id, $validated, $request);

        return $this->ok($this->transformUser($user->fresh(['roles', 'hierarchyParent.manager', 'placeAssignments.place'])), 'Manager updated.');
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManageUser($actor, $user);

        if ($actor->id === $user->id) {
            return response()->json(['success' => false, 'message' => 'Cannot deactivate your own account.'], 422);
        }

        $user->update(['status' => 'INACTIVE']);
        $user->delete(); // Soft delete preserves historical attendance/audit FKs
        AuditService::log($actor, 'USER_DEACTIVATED', 'User', $user->id, [], $request);

        return $this->ok(null, 'User deactivated successfully.');
    }

    public function initiatePasswordReset(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can manage password setup or reset.');

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['reset_link', 'temporary_password'])],
            'temporary_password' => ['required_if:mode,temporary_password', 'nullable', 'string', 'min:8'],
            'force_password_change' => ['nullable', 'boolean'],
            'revoke_sessions' => ['nullable', 'boolean'],
        ]);

        $revokeSessions = $validated['revoke_sessions'] ?? true;
        $forceChange = $validated['force_password_change'] ?? ($validated['mode'] === 'temporary_password');

        if ($validated['mode'] === 'reset_link') {
            if (! $user->email) {
                return response()->json(['success' => false, 'message' => 'User does not have an email address for reset link delivery.'], 422);
            }

            $user->update(['force_password_change' => (bool) $forceChange]);
            if ($revokeSessions) {
                $user->tokens()->delete();
            }

            $outbox = $this->issueTokenAndQueueEmail($actor, $user, 'password_reset', $request);

            AuditService::log($actor, 'USER_PASSWORD_RESET_LINK_ISSUED', 'User', $user->id, [
                'revoke_sessions' => $revokeSessions,
                'force_password_change' => (bool) $forceChange,
            ], $request);

            return $this->ok([
                'mode' => 'reset_link',
                'email' => $user->email,
                'outbox_id' => $outbox?->id,
                'status' => $outbox?->status ?? 'QUEUED',
            ], 'Password reset link queued for delivery.');
        }

        // temporary_password: NEVER email or log plaintext temporary password
        $user->update([
            'password' => Hash::make($validated['temporary_password']),
            'force_password_change' => true,
            'password_changed_at' => now(),
        ]);

        if ($revokeSessions) {
            $user->tokens()->delete();
        }

        AuditService::log($actor, 'USER_TEMP_PASSWORD_SET', 'User', $user->id, [
            'revoke_sessions' => $revokeSessions,
            'force_password_change' => true,
        ], $request);

        return $this->ok([
            'mode' => 'temporary_password',
            'force_password_change' => true,
            'sessions_revoked' => (bool) $revokeSessions,
        ], 'Temporary password set. User must change password at next sign-in.');
    }

    public function sendActivationEmail(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can send welcome activation emails.');

        if (! $user->email) {
            return response()->json(['success' => false, 'message' => 'User must have an email address to receive an activation link.'], 422);
        }

        $user->update(['force_password_change' => true]);
        $outbox = $this->issueTokenAndQueueEmail($actor, $user, 'welcome_activation', $request);

        AuditService::log($actor, 'USER_ACTIVATION_EMAIL_QUEUED', 'User', $user->id, [
            'email' => $user->email,
        ], $request);

        return $this->ok([
            'outbox_id' => $outbox?->id,
            'recipient_email' => $user->email,
            'status' => $outbox?->status ?? 'QUEUED',
        ], 'Welcome activation email queued.');
    }

    private function issueTokenAndQueueEmail(User $actor, User $user, string $templateKey, ?Request $request = null)
    {
        $plainToken = Str::random(64);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($plainToken), 'created_at' => now()]
        );

        $frontendBase = rtrim((string) env('APP_FRONTEND_URL', config('app.url', 'http://localhost:5173')), '/');
        $link = $frontendBase . '/reset-password?email=' . urlencode((string) $user->email) . '&token=' . urlencode($plainToken);

        return $this->comm->queueFromTemplate(
            $user->email,
            $templateKey,
            [
                'name' => $user->name,
                'role' => $user->primaryRole(),
                'account_code' => $user->member_code ?: ($user->employee_code ?: $user->user_code),
                'setup_url' => $link,
                'reset_url' => $link,
                'expires_minutes' => '60',
            ],
            $actor,
            $user->id
        );
    }

    private function syncPlaceAssignments(User $actor, User $user, array $assignments, ?string $primaryPlaceName): void
    {
        if (empty($assignments) && $primaryPlaceName) {
            $assignments = [['place_uuid' => $primaryPlaceName, 'access_level' => $user->primaryRole() === 'MEMBER' ? 'Member' : 'Marker', 'can_mark' => false]];
        }

        $activePlaceIds = [];

        foreach ($assignments as $row) {
            $placeName = $row['place_uuid'] ?? $row['place_name'] ?? null;
            $placeId = $row['place_id'] ?? null;
            $place = $placeId ? Place::find($placeId) : ($placeName ? Place::where('name', $placeName)->first() : null);
            if (! $place) {
                continue;
            }

            if (! $actor->isAdmin()) {
                $this->authz->assertCanAccessPlace($actor, $place->id);
            }

            $accessLevel = $row['access_level'] ?? 'Member';
            $assignmentType = match ($accessLevel) {
                'Full Control', 'Approver', 'MANAGER' => 'MANAGER',
                'Marker', 'EMPLOYEE' => 'EMPLOYEE',
                default => 'MEMBER',
            };

            PlaceAssignment::updateOrCreate(
                ['place_id' => $place->id, 'user_id' => $user->id],
                [
                    'assignment_type' => $assignmentType,
                    'can_approve' => in_array($accessLevel, ['Full Control', 'Approver'], true),
                    'is_active' => true,
                    'started_at' => now()->toDateString(),
                    'ended_at' => null,
                    'assigned_by' => $actor->id,
                    'remarks' => $row['remarks'] ?? null,
                ]
            );

            $activePlaceIds[] = $place->id;
        }

        if (! empty($activePlaceIds)) {
            PlaceAssignment::where('user_id', $user->id)
                ->whereNotIn('place_id', $activePlaceIds)
                ->update(['is_active' => false, 'ended_at' => now()->toDateString()]);
        }
    }

    private function transformUser(User $u): array
    {
        $activeAssignments = $u->placeAssignments->where('is_active', true)->values();
        $primaryPlace = $activeAssignments->first()?->place?->name ?? '—';

        return [
            'id' => $u->id,
            'uuid' => (string) $u->id,
            'id_syntax' => $u->user_code,
            'member_code' => $u->member_code ?? '',
            'employee_code' => $u->employee_code ?? '',
            'joining_date' => $u->joining_date?->toDateString() ?? '',
            'force_password_change' => (bool) $u->force_password_change,
            'password_changed_at' => $u->password_changed_at?->format('Y-m-d H:i:s'),
            'name' => $u->name,
            'email' => $u->email ?? '',
            'phone' => $u->phone ?? '',
            'role' => $u->primaryRole(),
            'manager_uuid' => $u->hierarchyParent?->manager_user_id ? (string) $u->hierarchyParent->manager_user_id : '',
            'manager' => $u->hierarchyParent?->manager?->name ?? '—',
            'primary_place' => $primaryPlace,
            'self_attendance_allowed' => (bool) $u->self_attendance_allowed,
            'access_type' => $u->access_type,
            'status' => $u->status,
            'address' => $u->address ?? '',
            'remarks' => $u->remarks ?? '',
            'created_at' => $u->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $u->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => 'System',
            'assignments' => $activeAssignments->map(fn (PlaceAssignment $pa) => [
                'uuid' => (string) $pa->id,
                'place_id' => $pa->place_id,
                'place_uuid' => $pa->place?->name ?? '',
                'session_uuid' => 'Morning Session',
                'access_level' => $pa->can_approve ? 'Approver' : ($pa->assignment_type === 'EMPLOYEE' ? 'Marker' : 'Member'),
                'can_mark' => $pa->assignment_type !== 'MEMBER',
                'remarks' => $pa->remarks ?? '',
            ])->values(),
        ];
    }

    private function transformUserDetails(User $u): array
    {
        $base = $this->transformUser($u);
        $activeAssignments = $u->placeAssignments->where('is_active', true)->values();

        $assignedPlaces = $activeAssignments->map(fn (PlaceAssignment $pa) => [
            'id' => $pa->id,
            'place_id' => $pa->place_id,
            'place_code' => $pa->place?->code ?? '',
            'place_name' => $pa->place?->name ?? 'Main Centre',
            'city' => $pa->place?->city ?? '',
            'timezone' => $pa->place?->timezone ?? 'Asia/Kolkata',
            'assignment_type' => $pa->assignment_type,
            'can_approve' => (bool) $pa->can_approve,
            'started_at' => $pa->started_at?->toDateString(),
            'remarks' => $pa->remarks ?? '',
        ])->values();

        $enrolledSessions = $u->sessionParticipants
            ->where('status', 'ACTIVE')
            ->map(fn (SessionParticipant $sp) => [
                'id' => $sp->id,
                'class_session_id' => $sp->class_session_id,
                'session_code' => $sp->classSession?->session_code ?? '',
                'session_name' => $sp->classSession?->name ?? 'Session',
                'place_name' => $sp->classSession?->place?->name ?? '',
                'schedule_label' => $sp->classSession?->schedule_label ?? ($sp->classSession?->frequency ?? ''),
                'effective_from' => $sp->effective_from?->toDateString(),
                'effective_until' => $sp->effective_until?->toDateString(),
                'status' => $sp->status,
            ])->values();

        $recentRecords = AttendanceRecord::with(['occurrence.classSession', 'occurrence.place', 'reviewer', 'marker', 'approvalRequest'])
            ->where('user_id', $u->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $allCounts = AttendanceRecord::where('user_id', $u->id)->get(['status', 'approval_status']);
        $total = $allCounts->count();
        $present = $allCounts->where('status', 'PRESENT')->count();
        $late = $allCounts->where('status', 'LATE')->count();
        $absent = $allCounts->where('status', 'ABSENT')->count();
        $leave = $allCounts->where('status', 'LEAVE')->count();
        $pending = $allCounts->where('approval_status', 'PENDING')->count();
        $denom = max(0, ($present + $late + $absent));
        $pct = $denom > 0 ? round((($present + $late) / $denom) * 100, 1) . '%' : 'N/A';

        $creatorName = $u->account_created_by ? (User::where('id', $u->account_created_by)->value('name') ?? 'System') : 'System';

        return array_merge($base, [
            'account_created_by_name' => $creatorName,
            'assigned_places' => $assignedPlaces,
            'enrolled_sessions' => $enrolledSessions,
            'attendance_summary' => [
                'total_records' => $total,
                'present' => $present,
                'late' => $late,
                'absent' => $absent,
                'leave' => $leave,
                'pending' => $pending,
                'attendance_percentage' => $pct,
            ],
            'recent_records' => $recentRecords->map(fn (AttendanceRecord $r) => [
                'id' => $r->id,
                'record_code' => $r->record_code,
                'session_name' => $r->occurrence?->classSession?->name ?? '',
                'place_name' => $r->occurrence?->place?->name ?? '',
                'session_date' => $r->occurrence?->session_date?->toDateString(),
                'marking_source' => $r->marking_source,
                'status' => $r->status ?? ($r->approval_status === 'PENDING' ? 'PENDING' : ($r->approval_status === 'REJECTED' ? 'REJECTED' : 'NOT MARKED')),
                'approval_status' => $r->approval_status,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
                'approved_at' => $r->approved_at?->toIso8601String(),
                'clock_in_at' => $r->clock_in_at?->toIso8601String(),
                'marked_at' => $r->marked_at?->toIso8601String(),
                'reviewer_name' => $r->reviewer?->name ?? $r->marker?->name ?? '—',
                'remarks' => $r->remarks ?? '',
            ])->values(),
        ]);
    }
}
