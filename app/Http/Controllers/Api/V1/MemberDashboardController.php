<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\SessionOccurrence;
use App\Services\AttendanceService;
use App\Services\PersonalAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MemberDashboardController extends BaseApiController
{
    public function __construct(
        private readonly AttendanceService $attendanceService,
        private readonly PersonalAnalyticsService $personalAnalytics
    ) {
    }

    public function dashboard(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        return $this->ok($this->personalAnalytics->buildForUser($actor));
    }

    public function clockIn(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'occurrence_id' => ['required', 'integer', 'exists:session_occurrences,id'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        $occurrence = SessionOccurrence::with(['classSession', 'place'])->findOrFail($validated['occurrence_id']);

        $approval = $this->attendanceService->selfSubmit(
            $actor,
            $occurrence,
            'PRESENT',
            $validated['remark'] ?? null,
            null,
            $request
        );

        $rec = $approval->attendanceRecord;
        $occ = $rec?->occurrence;

        return $this->ok([
            'id' => $approval->id,
            'request_code' => $approval->request_code,
            'session_occurrence_id' => $rec?->session_occurrence_id ?? $occurrence->id,
            'session_name' => $occ?->classSession?->name ?? 'Session',
            'place_name' => $occ?->place?->name ?? 'Main Centre',
            'session_date' => $occ?->session_date?->toDateString(),
            'requested_status' => $approval->requested_status,
            'approval_status' => $approval->decision,
            'submitted_at' => ($rec?->submitted_at ?? $approval->created_at)?->toIso8601String(),
            'approved_at' => null,
            'clock_in_at' => null,
        ], 'Clock-in request submitted for approval.', [], 201);
    }
}
