<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AttendanceRecord;
use App\Models\AttendanceStatusHistory;
use App\Models\ClassSession;
use App\Models\Place;
use App\Models\SessionOccurrence;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use App\Services\OccurrenceGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceController extends BaseApiController
{
    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly AttendanceService $attendanceService,
        private readonly OccurrenceGeneratorService $generator
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = AttendanceRecord::with(['user', 'occurrence.classSession', 'occurrence.place', 'marker'])
            ->when(! $actor->hasRole('ADMIN', 'SUB_ADMIN'), fn ($q) => $q->where('user_id', $actor->id))
            ->when($actor->hasRole('SUB_ADMIN') && ! $actor->isAdmin(), function ($q) use ($visiblePlaces) {
                $q->whereHas('occurrence', fn ($o) => $o->whereIn('place_id', $visiblePlaces ?? []));
            });

        if ($type = $request->input('type')) {
            if ($type === 'today') {
                $query->whereHas('occurrence', fn ($o) => $o->whereDate('session_date', now()->toDateString()));
            } elseif ($type === 'self') {
                $query->where('marking_source', 'SELF');
            }
        }

        if ($filter = $request->input('filter')) {
            if ($filter === 'PENDING') {
                $query->where('approval_status', 'PENDING');
            } else {
                $query->where('status', $filter);
            }
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->whereHas('occurrence.place', fn ($p) => $p->where('name', $placeFilter));
        }

        if ($sessionFilter = $request->input('sessionFilter')) {
            $query->whereHas('occurrence.classSession', fn ($s) => $s->where('name', $sessionFilter));
        }

        if ($statusFilter = $request->input('statusFilter')) {
            if ($statusFilter === 'PENDING') {
                $query->where('approval_status', 'PENDING');
            } else {
                $query->where('status', $statusFilter);
            }
        }

        if ($request->filled('startDate') && $request->filled('endDate')) {
            $start = substr((string) $request->input('startDate'), 0, 10);
            $end = substr((string) $request->input('endDate'), 0, 10);
            $query->whereHas('occurrence', fn ($o) => $o->whereBetween('session_date', [$start, $end]));
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('record_code', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('user_code', 'like', "%{$search}%"))
                    ->orWhereHas('occurrence.place', fn ($p) => $p->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('occurrence.classSession', fn ($s) => $s->where('name', 'like', "%{$search}%"));
            });
        }

        $query->orderByDesc('id');

        $allForRate = (clone $query)->get(['status']);
        $totalCount = $allForRate->count();
        $presentCount = $allForRate->filter(fn ($r) => in_array($r->status, ['PRESENT', 'LATE'], true))->count();
        $rate = $totalCount ? round(($presentCount / $totalCount) * 100) . '%' : '0%';

        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (AttendanceRecord $r) => $this->transformRecord($r))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $rate,
        ]);
    }

    public function markParticipants(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $placeName = $request->input('place');
        $sessionName = $request->input('session');
        $date = $request->input('date', now()->toDateString());

        $place = $placeName ? Place::where('name', $placeName)->first() : Place::first();
        $session = $sessionName
            ? ClassSession::where('name', $sessionName)->when($place, fn ($q) => $q->where('place_id', $place->id))->first() ?? ClassSession::where('name', $sessionName)->first()
            : ClassSession::first();

        if (! $place || ! $session) {
            return $this->ok([]);
        }

        if (! $actor->isAdmin()) {
            $this->authz->assertCanAccessPlace($actor, $place->id);
        }

        $occurrence = SessionOccurrence::where('class_session_id', $session->id)
            ->whereDate('session_date', $date)
            ->first();

        $existingByUser = $occurrence
            ? AttendanceRecord::where('session_occurrence_id', $occurrence->id)->get()->keyBy('user_id')
            : collect();

        $users = User::where('status', 'ACTIVE')
            ->where(function ($q) use ($place, $session) {
                $q->whereHas('placeAssignments', fn ($pa) => $pa->where('place_id', $place->id)->where('is_active', true))
                    ->orWhereHas('sessionParticipants', fn ($sp) => $sp->where('class_session_id', $session->id)->where('status', 'ACTIVE'));
            })
            ->orderBy('name')
            ->get();

        $rows = $users->map(function (User $u) use ($existingByUser, $place, $session, $date) {
            $rec = $existingByUser->get($u->id);

            return [
                'uuid' => (string) $u->id,
                'user_id' => $u->id,
                'id_syntax' => $u->user_code,
                'name' => $u->name,
                'code' => $u->user_code,
                'place' => $place->name,
                'session' => $session->name,
                'date' => $date,
                'status' => $rec?->status ?? 'PRESENT',
                'check_in_time' => $rec?->check_in_time ? substr((string) $rec->check_in_time, 0, 5) : '07:05',
                'remarks' => $rec?->remarks ?? '',
            ];
        })->values();

        return $this->ok($rows);
    }

    public function storeManual(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'session_occurrence_id' => ['nullable', 'integer', 'exists:session_occurrences,id'],
            'place' => ['nullable', 'string'],
            'session' => ['nullable', 'string'],
            'date' => ['nullable', 'date'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'entries.*.member_name' => ['nullable', 'string'],
            'entries.*.member_code' => ['nullable', 'string'],
            'entries.*.status' => ['required', Rule::in(['PRESENT', 'ABSENT', 'LATE', 'LEAVE'])],
            'entries.*.check_in_time' => ['nullable', 'string'],
            'entries.*.remarks' => ['nullable', 'string'],
        ]);

        if (! empty($validated['session_occurrence_id'])) {
            $occurrence = SessionOccurrence::with('place', 'classSession')->findOrFail($validated['session_occurrence_id']);
        } else {
            $place = Place::where('name', $validated['place'] ?? '')->first();
            $session = ClassSession::where('name', $validated['session'] ?? '')
                ->when($place, fn ($q) => $q->where('place_id', $place->id))
                ->first() ?? ClassSession::where('name', $validated['session'] ?? '')->firstOrFail();

            $occurrence = $this->generator->ensureOccurrenceForSessionDate(
                $session,
                $validated['date'] ?? now()->toDateString()
            );
        }

        $normalizedEntries = [];
        foreach ($validated['entries'] as $entry) {
            $userId = $entry['user_id'] ?? null;
            if (! $userId && ! empty($entry['member_code'])) {
                $userId = User::where('user_code', $entry['member_code'])->value('id');
            }
            if (! $userId && ! empty($entry['member_name'])) {
                $userId = User::where('name', $entry['member_name'])->value('id');
            }
            if (! $userId) {
                continue;
            }
            $normalizedEntries[] = [
                'user_id' => $userId,
                'status' => $entry['status'],
                'check_in_time' => $entry['check_in_time'] ?? null,
                'remarks' => $entry['remarks'] ?? null,
            ];
        }

        if (empty($normalizedEntries)) {
            return response()->json(['success' => false, 'message' => 'No valid members matched for attendance marking.'], 422);
        }

        $saved = $this->attendanceService->markManual($actor, $occurrence, $normalizedEntries, $request);

        return $this->ok(
            collect($saved)->map(fn (AttendanceRecord $r) => $this->transformRecord($r))->values(),
            count($saved) . ' attendance record(s) saved.',
            [],
            201
        );
    }

    public function selfSubmit(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'session_occurrence_id' => ['nullable', 'integer', 'exists:session_occurrences,id'],
            'place' => ['nullable', 'string'],
            'session' => ['nullable', 'string'],
            'date' => ['nullable', 'date'],
            'requested_status' => ['required', Rule::in(['PRESENT', 'LATE', 'LEAVE'])],
            'check_in_time' => ['nullable', 'string'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! empty($validated['session_occurrence_id'])) {
            $occurrence = SessionOccurrence::with('place', 'classSession')->findOrFail($validated['session_occurrence_id']);
        } else {
            $place = Place::where('name', $validated['place'] ?? '')->first();
            $session = ClassSession::where('name', $validated['session'] ?? '')
                ->when($place, fn ($q) => $q->where('place_id', $place->id))
                ->firstOrFail();
            $occurrence = $this->generator->ensureOccurrenceForSessionDate($session, $validated['date'] ?? now()->toDateString());
        }

        $approvalRequest = $this->attendanceService->selfSubmit(
            $actor,
            $occurrence,
            $validated['requested_status'],
            $validated['remark'] ?? null,
            $validated['check_in_time'] ?? null,
            $request
        );

        return $this->ok($approvalRequest, 'Self-attendance submitted for approval.', [], 201);
    }

    public function update(Request $request, AttendanceRecord $attendanceRecord): JsonResponse
    {
        $actor = $this->actor($request);
        $attendanceRecord->load('occurrence');
        $this->authz->assertCanMarkAttendance($actor, $attendanceRecord->occurrence);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['PRESENT', 'ABSENT', 'LATE', 'LEAVE'])],
            'check_in_time' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($actor, $attendanceRecord, $validated, $request) {
            $prevStatus = $attendanceRecord->status;
            $prevApproval = $attendanceRecord->approval_status;

            $attendanceRecord->update([
                'status' => $validated['status'],
                'check_in_time' => $validated['check_in_time'] ?? $attendanceRecord->check_in_time,
                'remarks' => $validated['remarks'] ?? $attendanceRecord->remarks,
                'marked_by' => $actor->id,
            ]);

            AttendanceStatusHistory::create([
                'attendance_record_id' => $attendanceRecord->id,
                'previous_status' => $prevStatus,
                'new_status' => $validated['status'],
                'previous_approval_status' => $prevApproval,
                'new_approval_status' => $attendanceRecord->approval_status,
                'changed_by' => $actor->id,
                'reason' => $validated['remarks'] ?? 'Record updated',
                'created_at' => now(),
            ]);

            AuditService::log($actor, 'ATTENDANCE_RECORD_UPDATED', 'AttendanceRecord', $attendanceRecord->id, [
                'previous_status' => $prevStatus,
                'new_status' => $validated['status'],
            ], $request);
        });

        return $this->ok(
            $this->transformRecord($attendanceRecord->fresh(['user', 'occurrence.classSession', 'occurrence.place', 'marker'])),
            'Attendance record updated.'
        );
    }

    private function transformRecord(AttendanceRecord $r): array
    {
        $displayStatus = $r->status ?? $r->approval_status;

        return [
            'id' => $r->id,
            'uuid' => (string) $r->id,
            'id_syntax' => $r->record_code,
            'member' => $r->user?->name ?? '—',
            'member_code' => $r->user?->user_code ?? '',
            'place' => $r->occurrence?->place?->name ?? '',
            'session' => $r->occurrence?->classSession?->name ?? '',
            'date' => $r->occurrence?->session_date?->format('Y-m-d') ?? '',
            'check_in_time' => $r->check_in_time ? substr((string) $r->check_in_time, 0, 5) : '--',
            'markedBy' => $r->marking_source === 'SELF' ? 'Self submission' : ($r->marker?->name ?? 'System'),
            'entry_mode' => $r->marking_source === 'SELF' ? 'Self Submission' : 'Manual',
            'requires_approval' => $r->approval_status === 'PENDING',
            'status' => $displayStatus,
            'approval_status' => $r->approval_status,
            'remarks' => $r->remarks ?? '',
            'created_at' => $r->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $r->updated_at?->format('Y-m-d H:i:s'),
            'updated_by' => $r->marker?->name ?? 'System',
            'details' => [[
                'uuid' => (string) $r->id,
                'member_name' => $r->user?->name ?? '',
                'member_code' => $r->user?->user_code ?? '',
                'status' => $r->status ?? ($r->requested_status ?? 'PRESENT'),
                'check_in_time' => $r->check_in_time ? substr((string) $r->check_in_time, 0, 5) : '',
                'remarks' => $r->remarks ?? '',
            ]],
        ];
    }
}
