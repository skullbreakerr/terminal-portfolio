<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AttendanceApprovalRequest;
use App\Services\AttendanceService;
use App\Services\AuthorizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalController extends BaseApiController
{
    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly AttendanceService $attendanceService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return $this->queryApprovals($request, false);
    }

    public function pending(Request $request): JsonResponse
    {
        return $this->queryApprovals($request, true);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->isAdmin(), 403, 'Only Admin can view the global approval queue.');

        return $this->queryApprovals($request, $request->boolean('pendingOnly', false));
    }

    public function subAdminIndex(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->hasRole('ADMIN', 'SUB_ADMIN'), 403, 'Only Sub-admin or Admin can view this approval queue.');

        return $this->queryApprovals($request, $request->boolean('pendingOnly', false));
    }

    public function approve(Request $request, AttendanceApprovalRequest $approvalRequest): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'reviewer_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->attendanceService->reviewApproval(
            $actor,
            $approvalRequest,
            'APPROVED',
            $validated['reviewer_notes'] ?? null,
            $request
        );

        return $this->ok($this->transformApproval($updated), 'Self-attendance request approved.');
    }

    public function reject(Request $request, AttendanceApprovalRequest $approvalRequest): JsonResponse
    {
        $actor = $this->actor($request);
        $validated = $request->validate([
            'reviewer_notes' => ['required', 'string', 'max:1000'],
        ]);

        $updated = $this->attendanceService->reviewApproval(
            $actor,
            $approvalRequest,
            'REJECTED',
            $validated['reviewer_notes'],
            $request
        );

        return $this->ok($this->transformApproval($updated), 'Self-attendance request rejected.');
    }

    private function queryApprovals(Request $request, bool $forcePending): JsonResponse
    {
        $actor = $this->actor($request);
        $canViewApprovals = $actor->hasRole('ADMIN', 'SUB_ADMIN')
            || $actor->placeAssignments->where('is_active', true)->where('can_approve', true)->isNotEmpty();
        abort_unless($canViewApprovals, 403, 'Insufficient permissions to view approval queues.');

        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $query = AttendanceApprovalRequest::with([
            'attendanceRecord.occurrence.place',
            'attendanceRecord.occurrence.classSession',
            'submitter',
            'reviewer',
        ])->when($actor->hasRole('MEMBER'), fn ($q) => $q->where('submitted_by', $actor->id))
            ->when(! $actor->isAdmin() && ! $actor->hasRole('MEMBER'), function ($q) use ($visiblePlaces) {
                $q->whereHas('attendanceRecord.occurrence', fn ($o) => $o->whereIn('place_id', $visiblePlaces ?? []));
            });

        if ($forcePending) {
            $query->where('decision', 'PENDING');
        } elseif ($type = $request->input('type')) {
            if ($type === 'pending') {
                $query->where('decision', 'PENDING');
            } elseif ($type === 'reviewed') {
                $query->where('decision', '!=', 'PENDING');
            }
        }

        if ($filter = $request->input('filter')) {
            if (in_array($filter, ['PENDING', 'APPROVED', 'REJECTED'], true)) {
                $query->where('decision', $filter);
            } else {
                $query->where('requested_status', $filter);
            }
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $query->whereHas('attendanceRecord.occurrence.place', fn ($p) => $p->where('name', $placeFilter));
        }

        if ($decisionFilter = $request->input('decisionFilter')) {
            $query->where('decision', $decisionFilter);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('request_code', 'like', "%{$search}%")
                    ->orWhere('member_remark', 'like', "%{$search}%")
                    ->orWhereHas('submitter', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            });
        }

        $query->orderByDesc('id');
        $pendingCount = (clone $query)->where('decision', 'PENDING')->count();
        $paginated = $query->paginate($this->perPage($request));
        $items = $paginated->getCollection()->map(fn (AttendanceApprovalRequest $a) => $this->transformApproval($a))->values();

        return $this->ok($items, 'Success', [
            'total' => $paginated->total(),
            'per_page' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'secondary_value' => $pendingCount,
        ]);
    }

    private function transformApproval(AttendanceApprovalRequest $a): array
    {
        $rec = $a->attendanceRecord;

        return [
            'id' => $a->id,
            'uuid' => (string) $a->id,
            'id_syntax' => $a->request_code,
            'user_id' => $a->submitter?->id,
            'member' => $a->submitter?->name ?? '—',
            'member_code' => $a->submitter?->member_code ?: ($a->submitter?->user_code ?? ''),
            'user_code' => $a->submitter?->user_code ?? '',
            'place' => $rec?->occurrence?->place?->name ?? '',
            'session' => $rec?->occurrence?->classSession?->name ?? '',
            'date' => $rec?->occurrence?->session_date?->format('Y-m-d') ?? '',
            'requested' => $a->requested_status,
            'check_in_time' => $rec?->check_in_time ? substr((string) $rec->check_in_time, 0, 5) : '--',
            'submitted_at' => ($rec?->submitted_at ?? $a->created_at)?->toIso8601String(),
            'approved_at' => $rec?->approved_at?->toIso8601String() ?? ($a->decision === 'APPROVED' ? $a->reviewed_at?->toIso8601String() : null),
            'reviewed_at' => $a->reviewed_at?->toIso8601String(),
            'clock_in_at' => $rec?->clock_in_at?->toIso8601String(),
            'remark' => $a->member_remark ?? '',
            'reviewer_notes' => $a->reviewer_notes ?? '',
            'decision' => $a->decision,
            'reviewed_by' => $a->reviewer?->name ?? '--',
            'created_at' => $a->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $a->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
