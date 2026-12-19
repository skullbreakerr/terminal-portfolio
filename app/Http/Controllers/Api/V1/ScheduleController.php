<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ClassSession;
use App\Models\ScheduleRule;
use App\Models\SessionOccurrence;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use App\Services\OccurrenceGeneratorService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ScheduleController extends BaseApiController
{
    private const WEEKDAY_NAMES = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly OccurrenceGeneratorService $generator
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = ScheduleRule::with(['classSession.place'])
            ->when($visiblePlaces !== null, fn ($q) => $q->whereHas('classSession', fn ($cs) => $cs->whereIn('place_id', $visiblePlaces)));

        if ($type = $request->input('type')) {
            if ($type === 'active') {
                $query->where('status', 'ACTIVE');
            } elseif ($type === 'paused') {
                $query->where('status', '!=', 'ACTIVE');
            }
        }

        if ($filter = $request->input('filter')) {
            if ($filter === 'weekdays') {
                $query->whereBetween('weekday', [1, 5]);
            } elseif ($filter === 'weekend') {
                $query->whereIn('weekday', [6, 7]);
            } elseif ($filter === 'auto') {
                $query->where('auto_generate', true);
            }
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->whereHas('classSession.place', fn ($p) => $p->where('name', $placeFilter));
        }

        if ($sessionFilter = $request->input('sessionFilter')) {
            $query->whereHas('classSession', fn ($cs) => $cs->where('name', $sessionFilter));
        }

        if ($dayFilter = $request->input('dayFilter')) {
            $dayNum = array_search($dayFilter, self::WEEKDAY_NAMES, true);
            if ($dayNum !== false) {
                $query->where('weekday', $dayNum);
            }
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('rule_code', 'like', "%{$search}%")
                    ->orWhere('rule_name', 'like', "%{$search}%")
                    ->orWhereHas('classSession', fn ($cs) => $cs->where('name', 'like', "%{$search}%"));
            });
        }

        $sortMap = ['id_syntax' => 'rule_code', 'rule_name' => 'rule_name', 'day' => 'weekday'];
        $sortCol = $sortMap[$request->input('sortCol')] ?? 'id';
        $sortDir = strtolower((string) $request->input('sortOrder', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortCol, $sortDir);

        $allMatching = (clone $query)->get();
        $totalSlots = $allMatching->sum(fn (ScheduleRule $r) => max(1, count($r->slots_meta ?? [])));

        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (ScheduleRule $r) => $this->transformRule($r))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $totalSlots,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', 'unique:schedule_rules,rule_code'],
            'rule_name' => ['required', 'string', 'max:255'],
            'session' => ['nullable', 'string'],
            'class_session_id' => ['nullable', 'integer', 'exists:class_sessions,id'],
            'recurrence_type' => ['nullable', Rule::in(['Weekly', 'Custom'])],
            'auto_generate' => ['boolean'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'PAUSED'])],
            'remarks' => ['nullable', 'string'],
            'slots' => ['required', 'array', 'min:1'],
        ]);

        $session = ! empty($validated['class_session_id'])
            ? ClassSession::findOrFail($validated['class_session_id'])
            : ClassSession::where('name', $validated['session'] ?? '')->firstOrFail();

        $this->authz->assertCanManagePlace($actor, $session->place_id);

        $firstSlot = $validated['slots'][0];
        $weekdayNum = is_numeric($firstSlot['weekday'] ?? null)
            ? (int) $firstSlot['weekday']
            : (int) (array_search($firstSlot['weekday'] ?? 'Monday', self::WEEKDAY_NAMES, true) ?: 1);

        $rule = ScheduleRule::create([
            'rule_code' => $validated['id_syntax'] ?: 'SCH-' . str_pad((string) (ScheduleRule::count() + 1), 3, '0', STR_PAD_LEFT),
            'rule_name' => $validated['rule_name'],
            'class_session_id' => $session->id,
            'weekday' => $weekdayNum,
            'start_time' => ($firstSlot['start_time'] ?? '07:00') . (strlen((string) ($firstSlot['start_time'] ?? '07:00')) === 5 ? ':00' : ''),
            'end_time' => ($firstSlot['end_time'] ?? '09:00') . (strlen((string) ($firstSlot['end_time'] ?? '09:00')) === 5 ? ':00' : ''),
            'grace_minutes' => (int) ($firstSlot['grace_minutes'] ?? 15),
            'room_name' => $firstSlot['room_name'] ?? null,
            'effective_from' => $validated['effective_from'],
            'effective_until' => $validated['effective_until'] ?? null,
            'recurrence_type' => $validated['recurrence_type'] ?? 'Weekly',
            'auto_generate' => $validated['auto_generate'] ?? true,
            'status' => $validated['status'] ?? 'ACTIVE',
            'slots_meta' => $validated['slots'],
            'remarks' => $validated['remarks'] ?? null,
        ]);

        if ($rule->auto_generate && $rule->status === 'ACTIVE') {
            $from = Carbon::parse($rule->effective_from);
            $this->generator->generateForHorizon($from, $from->copy()->addDays(30), $session->place_id, $session->id);
        }

        AuditService::log($actor, 'SCHEDULE_RULE_CREATED', 'ScheduleRule', $rule->id, [], $request);

        return $this->ok($this->transformRule($rule->load('classSession.place')), 'Schedule rule created.', [], 201);
    }

    public function update(Request $request, ScheduleRule $scheduleRule): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $scheduleRule->classSession->place_id);

        $validated = $request->validate([
            'id_syntax' => ['nullable', 'string', 'max:40', Rule::unique('schedule_rules', 'rule_code')->ignore($scheduleRule->id)],
            'rule_name' => ['required', 'string', 'max:255'],
            'session' => ['nullable', 'string'],
            'class_session_id' => ['nullable', 'integer', 'exists:class_sessions,id'],
            'recurrence_type' => ['nullable', Rule::in(['Weekly', 'Custom'])],
            'auto_generate' => ['boolean'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'PAUSED'])],
            'remarks' => ['nullable', 'string'],
            'slots' => ['required', 'array', 'min:1'],
        ]);

        if (! empty($validated['class_session_id']) || ! empty($validated['session'])) {
            $session = ! empty($validated['class_session_id'])
                ? ClassSession::findOrFail($validated['class_session_id'])
                : ClassSession::where('name', $validated['session'])->firstOrFail();
            $this->authz->assertCanManagePlace($actor, $session->place_id);
            $scheduleRule->class_session_id = $session->id;
        }

        $firstSlot = $validated['slots'][0];
        $weekdayNum = is_numeric($firstSlot['weekday'] ?? null)
            ? (int) $firstSlot['weekday']
            : (int) (array_search($firstSlot['weekday'] ?? 'Monday', self::WEEKDAY_NAMES, true) ?: $scheduleRule->weekday);

        $scheduleRule->update([
            'rule_code' => $validated['id_syntax'] ?: $scheduleRule->rule_code,
            'rule_name' => $validated['rule_name'],
            'class_session_id' => $scheduleRule->class_session_id,
            'weekday' => $weekdayNum,
            'start_time' => ($firstSlot['start_time'] ?? '07:00') . (strlen((string) ($firstSlot['start_time'] ?? '07:00')) === 5 ? ':00' : ''),
            'end_time' => ($firstSlot['end_time'] ?? '09:00') . (strlen((string) ($firstSlot['end_time'] ?? '09:00')) === 5 ? ':00' : ''),
            'grace_minutes' => (int) ($firstSlot['grace_minutes'] ?? 15),
            'room_name' => $firstSlot['room_name'] ?? null,
            'effective_from' => $validated['effective_from'],
            'effective_until' => $validated['effective_until'] ?? null,
            'recurrence_type' => $validated['recurrence_type'] ?? $scheduleRule->recurrence_type,
            'auto_generate' => $validated['auto_generate'] ?? $scheduleRule->auto_generate,
            'status' => $validated['status'] ?? $scheduleRule->status,
            'slots_meta' => $validated['slots'],
            'remarks' => $validated['remarks'] ?? null,
        ]);

        AuditService::log($actor, 'SCHEDULE_RULE_UPDATED', 'ScheduleRule', $scheduleRule->id, [], $request);

        return $this->ok($this->transformRule($scheduleRule->fresh('classSession.place')), 'Schedule rule updated.');
    }

    public function destroy(Request $request, ScheduleRule $scheduleRule): JsonResponse
    {
        $actor = $this->actor($request);
        $this->authz->assertCanManagePlace($actor, $scheduleRule->classSession->place_id);

        $scheduleRule->update(['status' => 'PAUSED']);
        AuditService::log($actor, 'SCHEDULE_RULE_PAUSED', 'ScheduleRule', $scheduleRule->id, [], $request);

        return $this->ok(null, 'Schedule rule paused successfully.');
    }

    public function occurrences(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = SessionOccurrence::with(['classSession', 'place'])
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('place_id', $visiblePlaces))
            ->when($request->filled('place_id'), fn ($q) => $q->where('place_id', $request->integer('place_id')))
            ->when($request->filled('from_date') && $request->filled('to_date'), fn ($q) => $q->whereBetween('session_date', [$request->input('from_date'), $request->input('to_date')]))
            ->orderBy('session_date', 'asc')
            ->orderBy('start_time', 'asc');

        return $this->ok($query->paginate($this->perPage($request, 25)));
    }

    public function generateOccurrences(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->hasRole('ADMIN', 'SUB_ADMIN')) {
            return response()->json(['success' => false, 'message' => 'Only Admin or Sub-admin can generate occurrences.'], 403);
        }

        $validated = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            'class_session_id' => ['nullable', 'integer', 'exists:class_sessions,id'],
        ]);

        if (! empty($validated['place_id'])) {
            $this->authz->assertCanAccessPlace($actor, (int) $validated['place_id']);
        }

        $result = $this->generator->generateForHorizon(
            Carbon::parse($validated['from_date']),
            Carbon::parse($validated['to_date']),
            $validated['place_id'] ?? null,
            $validated['class_session_id'] ?? null
        );

        AuditService::log($actor, 'OCCURRENCES_GENERATED', 'SessionOccurrence', null, [
            'created_count' => $result['created_count'],
            'skipped_holidays' => $result['skipped_holidays'],
        ], $request);

        return $this->ok($result, "Generated {$result['created_count']} occurrence(s).");
    }

    private function transformRule(ScheduleRule $r): array
    {
        $dayName = self::WEEKDAY_NAMES[$r->weekday] ?? 'Monday';

        return [
            'id' => $r->id,
            'uuid' => (string) $r->id,
            'id_syntax' => $r->rule_code,
            'rule_name' => $r->rule_name ?? ($r->classSession?->name . ' Rule'),
            'session' => $r->classSession?->name ?? '',
            'place' => $r->classSession?->place?->name ?? '',
            'recurrence_type' => $r->recurrence_type,
            'auto_generate' => (bool) $r->auto_generate,
            'day' => $dayName,
            'start' => substr((string) $r->start_time, 0, 5),
            'end' => substr((string) $r->end_time, 0, 5),
            'effective' => $r->effective_from?->format('d M Y') ?? '',
            'effective_from' => $r->effective_from?->format('Y-m-d') ?? '',
            'status' => $r->status,
            'remarks' => $r->remarks ?? '',
            'created_at' => $r->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $r->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => 'System',
            'slots' => $r->slots_meta ?: [[
                'uuid' => (string) $r->id,
                'weekday' => $dayName,
                'start_time' => substr((string) $r->start_time, 0, 5),
                'end_time' => substr((string) $r->end_time, 0, 5),
                'grace_minutes' => $r->grace_minutes,
                'room_name' => $r->room_name ?? '',
                'remarks' => $r->remarks ?? '',
            ]],
        ];
    }
}
