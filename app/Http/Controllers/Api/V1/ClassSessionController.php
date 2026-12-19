<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ClassSession;
use App\Models\Place;
use App\Models\ScheduleRule;
use App\Models\SessionParticipant;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClassSessionController extends BaseApiController
{
    public function __construct(private readonly AuthorizationService $authz)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = ClassSession::with(['place', 'participants'])
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('place_id', $visiblePlaces));

        if ($type = $request->input('type')) {
            if ($type === 'regular') {
                $query->where('category', 'Regular');
            } elseif ($type === 'special') {
                $query->where('category', 'Special Event');
            }
        }

        if ($filter = $request->input('filter')) {
            if (in_array($filter, ['ACTIVE', 'INACTIVE'], true)) {
                $query->where('status', $filter);
            } else {
                $query->where('frequency', $filter);
            }
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->whereHas('place', fn ($p) => $p->where('name', $placeFilter));
        }

        if ($statusFilter = $request->input('statusFilter')) {
            $query->where('status', $statusFilter);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('session_code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('schedule_label', 'like', "%{$search}%")
                    ->orWhereHas('place', fn ($p) => $p->where('name', 'like', "%{$search}%"));
            });
        }

        if ($request->filled('startDate') && $request->filled('endDate')) {
            $query->whereBetween('created_at', [$request->input('startDate'), $request->input('endDate')]);
        }

        $sortMap = ['id_syntax' => 'session_code', 'name' => 'name', 'updated_at' => 'updated_at'];
        $sortCol = $sortMap[$request->input('sortCol')] ?? 'id';
        $sortDir = strtolower((string) $request->input('sortOrder', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortCol, $sortDir);

        $allMatching = (clone $query)->get();
        $totalParticipants = $allMatching->sum(fn (ClassSession $s) => $this->expectedParticipants($s));

        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (ClassSession $s) => $this->transformSession($s))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $totalParticipants,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', 'unique:class_sessions,session_code'],
            'name' => ['required', 'string', 'max:255'],
            'place' => ['nullable', 'string'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            'category' => ['nullable', Rule::in(['Regular', 'Special Event'])],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'frequency' => ['nullable', Rule::in(['Daily', 'Weekly', 'Weekend'])],
            'schedule' => ['nullable', 'string', 'max:100'],
            'self_checkin_allowed' => ['boolean'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
            'description' => ['nullable', 'string'],
            'groups' => ['nullable', 'array'],
        ]);

        $place = ! empty($validated['place_id'])
            ? Place::findOrFail($validated['place_id'])
            : Place::where('name', $validated['place'] ?? '')->firstOrFail();

        $this->authz->assertCanManagePlace($actor, $place->id);

        $code = $validated['id_syntax'] ?: 'SES-' . str_pad((string) (ClassSession::withTrashed()->count() + 1), 3, '0', STR_PAD_LEFT);

        $session = ClassSession::create([
            'session_code' => $code,
            'place_id' => $place->id,
            'name' => $validated['name'],
            'category' => $validated['category'] ?? 'Regular',
            'duration_minutes' => $validated['duration_minutes'],
            'frequency' => $validated['frequency'] ?? 'Weekly',
            'schedule_label' => $validated['schedule'] ?? ($validated['frequency'] ?? 'Weekly'),
            'self_checkin_allowed' => $validated['self_checkin_allowed'] ?? true,
            'status' => $validated['status'] ?? 'ACTIVE',
            'groups_meta' => $validated['groups'] ?? [],
            'description' => $validated['description'] ?? null,
        ]);

        AuditService::log($actor, 'SESSION_CREATED', 'ClassSession', $session->id, ['place_id' => $place->id], $request);

        return $this->ok($this->transformSession($session->load('place', 'participants')), 'Session created successfully.', [], 201);
    }

    public function update(Request $request, ClassSession $classSession): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $classSession->place_id);

        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', Rule::unique('class_sessions', 'session_code')->ignore($classSession->id)],
            'name' => ['required', 'string', 'max:255'],
            'place' => ['nullable', 'string'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            'category' => ['nullable', Rule::in(['Regular', 'Special Event'])],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'frequency' => ['nullable', Rule::in(['Daily', 'Weekly', 'Weekend'])],
            'schedule' => ['nullable', 'string', 'max:100'],
            'self_checkin_allowed' => ['boolean'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
            'description' => ['nullable', 'string'],
            'groups' => ['nullable', 'array'],
        ]);

        if (! empty($validated['place_id']) || ! empty($validated['place'])) {
            $place = ! empty($validated['place_id'])
                ? Place::findOrFail($validated['place_id'])
                : Place::where('name', $validated['place'])->firstOrFail();
            $this->authz->assertCanManagePlace($actor, $place->id);
            $classSession->place_id = $place->id;
        }

        $classSession->update([
            'session_code' => $validated['id_syntax'] ?: $classSession->session_code,
            'place_id' => $classSession->place_id,
            'name' => $validated['name'],
            'category' => $validated['category'] ?? $classSession->category,
            'duration_minutes' => $validated['duration_minutes'],
            'frequency' => $validated['frequency'] ?? $classSession->frequency,
            'schedule_label' => $validated['schedule'] ?? $classSession->schedule_label,
            'self_checkin_allowed' => $validated['self_checkin_allowed'] ?? $classSession->self_checkin_allowed,
            'status' => $validated['status'] ?? $classSession->status,
            'groups_meta' => $validated['groups'] ?? $classSession->groups_meta,
            'description' => $validated['description'] ?? $classSession->description,
        ]);

        AuditService::log($actor, 'SESSION_UPDATED', 'ClassSession', $classSession->id, [], $request);

        return $this->ok($this->transformSession($classSession->fresh(['place', 'participants'])), 'Session updated successfully.');
    }

    public function destroy(Request $request, ClassSession $classSession): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $classSession->place_id);

        $classSession->update(['status' => 'INACTIVE']);
        $classSession->delete();
        AuditService::log($actor, 'SESSION_ARCHIVED', 'ClassSession', $classSession->id, [], $request);

        return $this->ok(null, 'Session deleted successfully.');
    }

    public function storeScheduleRule(Request $request, ClassSession $classSession): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $classSession->place_id);

        $validated = $request->validate([
            'weekday' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'string'],
            'end_time' => ['required', 'string'],
            'grace_minutes' => ['nullable', 'integer', 'min:0'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'room_name' => ['nullable', 'string', 'max:120'],
            'rule_name' => ['nullable', 'string', 'max:255'],
        ]);

        $rule = ScheduleRule::create([
            'rule_code' => 'SCH-' . str_pad((string) (ScheduleRule::count() + 1), 3, '0', STR_PAD_LEFT),
            'rule_name' => $validated['rule_name'] ?? "{$classSession->name} Rule",
            'class_session_id' => $classSession->id,
            'weekday' => $validated['weekday'],
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'grace_minutes' => $validated['grace_minutes'] ?? 15,
            'room_name' => $validated['room_name'] ?? null,
            'effective_from' => $validated['effective_from'],
            'effective_until' => $validated['effective_until'] ?? null,
            'auto_generate' => true,
            'status' => 'ACTIVE',
        ]);

        AuditService::log($actor, 'SCHEDULE_RULE_CREATED', 'ScheduleRule', $rule->id, ['class_session_id' => $classSession->id], $request);

        return $this->ok($rule, 'Schedule rule added.', [], 201);
    }

    public function assignParticipants(Request $request, ClassSession $classSession): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $classSession->place_id);

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string'],
        ]);

        $effectiveFrom = $validated['effective_from'] ?? now()->toDateString();
        $saved = [];

        foreach ($validated['user_ids'] as $userId) {
            $saved[] = SessionParticipant::updateOrCreate(
                ['class_session_id' => $classSession->id, 'user_id' => $userId],
                [
                    'effective_from' => $effectiveFrom,
                    'effective_until' => $validated['effective_until'] ?? null,
                    'status' => 'ACTIVE',
                    'remarks' => $validated['remarks'] ?? null,
                ]
            );
        }

        AuditService::log($actor, 'SESSION_PARTICIPANTS_ASSIGNED', 'ClassSession', $classSession->id, ['count' => count($saved)], $request);

        return $this->ok($saved, 'Participants assigned successfully.');
    }

    private function expectedParticipants(ClassSession $s): int
    {
        $groupSum = collect($s->groups_meta ?? [])->sum(fn ($g) => (int) ($g['target_count'] ?? 0));

        return $groupSum > 0 ? $groupSum : $s->participants->where('status', 'ACTIVE')->count();
    }

    private function transformSession(ClassSession $s): array
    {
        $mins = (int) $s->duration_minutes;
        $hours = $mins / 60;

        return [
            'id' => $s->id,
            'uuid' => (string) $s->id,
            'id_syntax' => $s->session_code,
            'name' => $s->name,
            'category' => $s->category,
            'place_id' => $s->place_id,
            'place' => $s->place?->name ?? '',
            'duration_minutes' => $mins,
            'duration' => fmod($hours, 1) === 0.0 ? "{$hours} hours" : round($hours, 1) . ' hours',
            'frequency' => $s->frequency,
            'schedule' => $s->schedule_label ?? $s->frequency,
            'participants' => $this->expectedParticipants($s),
            'self_checkin_allowed' => (bool) $s->self_checkin_allowed,
            'status' => $s->status,
            'description' => $s->description ?? '',
            'created_at' => $s->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $s->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => 'System',
            'groups' => $s->groups_meta ?? [],
        ];
    }
}
