<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AttendanceApprovalRequest;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\Place;
use App\Models\User;
use App\Services\AuditService;
use App\Services\AuthorizationService;
use App\Services\MonthlyReportService;
use App\Services\PersonalAnalyticsService;
use App\Services\XlsxExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends BaseApiController
{
    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly MonthlyReportService $monthlyReportService,
        private readonly XlsxExportService $xlsxExportService,
        private readonly PersonalAnalyticsService $personalAnalytics
    ) {
    }

    public function dashboard(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        if (! $actor->hasRole('ADMIN', 'SUB_ADMIN')) {
            return $this->ok($this->personalAnalytics->buildForUser($actor));
        }

        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $places = Place::where('status', 'ACTIVE')
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('id', $visiblePlaces))
            ->get();

        $recordsQuery = AttendanceRecord::query()
            ->when($actor->hasRole('MEMBER'), fn ($q) => $q->where('user_id', $actor->id))
            ->when(! $actor->isAdmin() && ! $actor->hasRole('MEMBER'), fn ($q) => $q->whereHas('occurrence', fn ($o) => $o->whereIn('place_id', $visiblePlaces ?? [])));

        $records = $recordsQuery->with('occurrence.place')->get();
        $totalMembers = (int) $places->sum('capacity');
        $presentLogs = $records->filter(fn ($r) => in_array($r->status, ['PRESENT', 'LATE'], true))->count();
        $absentLogs = $records->filter(fn ($r) => $r->status === 'ABSENT')->count();

        $pendingApprovals = AttendanceApprovalRequest::with(['submitter', 'attendanceRecord.occurrence.place', 'attendanceRecord.occurrence.classSession'])
            ->where('decision', 'PENDING')
            ->when($actor->hasRole('MEMBER'), fn ($q) => $q->where('submitted_by', $actor->id))
            ->when(! $actor->isAdmin() && ! $actor->hasRole('MEMBER'), fn ($q) => $q->whereHas('attendanceRecord.occurrence', fn ($o) => $o->whereIn('place_id', $visiblePlaces ?? [])))
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn ($a) => [
                'uuid' => (string) $a->id,
                'member' => $a->submitter?->name ?? '—',
                'session' => $a->attendanceRecord?->occurrence?->classSession?->name ?? '',
                'place' => $a->attendanceRecord?->occurrence?->place?->name ?? '',
                'decision' => $a->decision,
            ])->values();

        $placeBreakdown = $places->map(function (Place $p) use ($records) {
            $placeRecords = $records->filter(fn ($r) => (int) $r->occurrence?->place_id === (int) $p->id);
            $scheduled = $placeRecords->count();
            $present = $placeRecords->filter(fn ($r) => in_array($r->status, ['PRESENT', 'LATE'], true))->count();
            $rateNum = $scheduled > 0 ? round(($present / $scheduled) * 100, 1) : 0;

            return [
                'name' => $p->name,
                'scheduled' => $scheduled,
                'present' => $present,
                'rate_num' => $rateNum,
                'rate' => "{$rateNum}%",
            ];
        })->values();

        $sessions = ClassSession::with('place')
            ->where('status', 'ACTIVE')
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('place_id', $visiblePlaces))
            ->limit(6)
            ->get()
            ->map(fn (ClassSession $s) => [
                'uuid' => (string) $s->id,
                'id_syntax' => $s->session_code,
                'name' => $s->name,
                'place' => $s->place?->name ?? '',
                'schedule' => $s->schedule_label ?? $s->frequency,
                'duration' => round($s->duration_minutes / 60, 1) . ' hours',
                'participants' => collect($s->groups_meta ?? [])->sum(fn ($g) => (int) ($g['target_count'] ?? 0)),
                'status' => $s->status,
            ])->values();

        return $this->ok([
            'mode' => 'management',
            'total_members' => $totalMembers,
            'places_count' => $places->count(),
            'present_logs' => $presentLogs,
            'absent_logs' => $absentLogs,
            'total_logs' => $records->count(),
            'pending_approvals_count' => $pendingApprovals->count(),
            'pending_approvals' => $pendingApprovals,
            'place_breakdown' => $placeBreakdown,
            'active_sessions' => $sessions,
        ]);
    }

    public function daily(Request $request): JsonResponse
    {
        return $this->buildSummaryReport($request);
    }

    public function monthly(Request $request): JsonResponse
    {
        return $this->buildSummaryReport($request);
    }

    public function membersMonthly(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $filters = $this->validatedMonthlyFilters($request, $actor);

        $report = $this->monthlyReportService->buildMonthlyReport($actor, $filters);

        return $this->ok($report);
    }

    public function memberMonthlyDetail(Request $request, User $user): JsonResponse
    {
        $actor = $this->actor($request);
        if (! $actor->isAdmin() && $actor->id !== $user->id) {
            $visiblePlaces = $this->authz->visiblePlaceIds($actor) ?? [];
            $targetPlaces = $user->activePlaceIds();
            if (empty(array_intersect($visiblePlaces, $targetPlaces))) {
                abort(403, 'Target member is outside your assigned place scope.');
            }
        }

        $filters = $this->validatedMonthlyFilters($request, $actor);
        $filters['member_id'] = $user->id;

        $report = $this->monthlyReportService->buildMonthlyReport($actor, $filters);

        return $this->ok([
            'month' => $report['month'],
            'member' => [
                'id' => $user->id,
                'user_code' => $user->user_code,
                'member_code' => $user->member_code ?: $user->user_code,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'summary' => $report['member_summaries'][0] ?? [
                'member_id' => $user->id,
                'member_code' => $user->member_code ?: $user->user_code,
                'member_name' => $user->name,
                'total_scheduled' => 0,
                'attended_count' => 0,
                'present_count' => 0,
                'late_count' => 0,
                'absent_count' => 0,
                'leave_count' => 0,
                'pending_count' => 0,
                'rejected_count' => 0,
                'not_marked_count' => 0,
                'attendance_percentage' => 'N/A',
            ],
            'details' => $report['details'],
        ]);
    }

    public function exportMembersMonthly(Request $request): Response
    {
        $actor = $this->actor($request);
        $filters = $this->validatedMonthlyFilters($request, $actor);
        $format = strtolower((string) $request->input('format', 'csv'));
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            $format = 'csv';
        }

        $report = $this->monthlyReportService->buildMonthlyReport($actor, $filters);

        AuditService::log($actor, 'MONTHLY_REPORT_EXPORTED', 'User', $filters['member_id'] ?? null, [
            'month' => $report['month'],
            'format' => $format,
            'place_id' => $filters['place_id'] ?? null,
            'rows_count' => count($report['details']),
        ], $request);

        $rows = [
            [
                'Member Code',
                'Member Name',
                'Place',
                'Session',
                'Date',
                'Start Time',
                'End Time',
                'Attendance Result',
                'Submitted At',
                'Official Clock-In',
                'Approval Status',
                'Reviewer',
            ],
        ];

        foreach ($report['details'] as $row) {
            $rows[] = [
                $row['member_code'] ?? '',
                $row['member_name'] ?? '',
                $row['place'] ?? '',
                $row['session_name'] ?? '',
                $row['session_date'] ?? '',
                $row['scheduled_start'] ?? '',
                $row['scheduled_end'] ?? '',
                $row['attendance_result'] ?? '',
                $row['submitted_at'] ?? '',
                $row['official_clock_in'] ?? '',
                $row['approval_status'] ?? '',
                $row['reviewer'] ?? '',
            ];
        }

        $filename = "baps-attendance-{$report['month']}";

        if ($format === 'xlsx') {
            $binary = $this->xlsxExportService->generate("Attendance {$report['month']}", $rows);

            return response($binary, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}.xlsx\"",
                'Cache-Control' => 'no-store, no-cache',
            ]);
        }

        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $csvRow) {
            fputcsv($handle, $csvRow);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    private function validatedMonthlyFilters(Request $request, User $actor): array
    {
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            'class_session_id' => ['nullable', 'integer', 'exists:class_sessions,id'],
            'member_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', 'string', 'max:30'],
        ]);

        if (! empty($validated['place_id']) && ! $actor->isAdmin()) {
            $this->authz->assertCanAccessPlace($actor, (int) $validated['place_id']);
        }

        return $validated;
    }

    private function buildSummaryReport(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePlaces = $this->authz->visiblePlaceIds($actor);

        $places = Place::when($visiblePlaces !== null, fn ($q) => $q->whereIn('id', $visiblePlaces))->get();
        $sessions = ClassSession::with('place')
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('place_id', $visiblePlaces))
            ->get();

        $recordsQuery = AttendanceRecord::with('occurrence.place', 'occurrence.classSession')
            ->when($actor->hasRole('MEMBER'), fn ($q) => $q->where('user_id', $actor->id))
            ->when(! $actor->isAdmin() && ! $actor->hasRole('MEMBER'), fn ($q) => $q->whereHas('occurrence', fn ($o) => $o->whereIn('place_id', $visiblePlaces ?? [])));

        if ($request->filled('startDate') && $request->filled('endDate')) {
            $start = substr((string) $request->input('startDate'), 0, 10);
            $end = substr((string) $request->input('endDate'), 0, 10);
            $recordsQuery->whereHas('occurrence', fn ($o) => $o->whereBetween('session_date', [$start, $end]));
        }

        $records = $recordsQuery->get();

        $rows = collect();

        foreach ($places as $place) {
            $subset = $records->filter(fn ($r) => (int) $r->occurrence?->place_id === (int) $place->id);
            $rows->push($this->aggregateRow("plc-{$place->id}", $place->name, 'Place', $place->name, $subset));
        }

        foreach ($sessions as $session) {
            $subset = $records->filter(fn ($r) => (int) $r->occurrence?->class_session_id === (int) $session->id);
            $rows->push($this->aggregateRow("ses-{$session->id}", $session->name, 'Session', $session->place?->name ?? '', $subset));
        }

        if ($type = $request->input('type')) {
            if ($type === 'place') {
                $rows = $rows->where('category', 'Place');
            } elseif ($type === 'session') {
                $rows = $rows->where('category', 'Session');
            }
        }

        if ($filter = $request->input('filter')) {
            if ($filter === 'target_met') {
                $rows = $rows->filter(fn ($r) => $r['rate_num'] >= 85);
            } elseif ($filter === 'attention') {
                $rows = $rows->filter(fn ($r) => $r['rate_num'] < 85);
            }
        }

        if ($placeFilter = $request->input('placeFilter')) {
            $rows = $rows->where('place', $placeFilter);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $q = strtolower($search);
            $rows = $rows->filter(fn ($r) => str_contains(strtolower($r['name']), $q) || str_contains(strtolower($r['place']), $q));
        }

        $rows = $rows->values();
        $totalScheduled = $rows->sum('scheduled');
        $totalPresent = $rows->sum('present');
        $overallRate = $totalScheduled > 0 ? round(($totalPresent / $totalScheduled) * 100, 1) . '%' : '0%';

        $perPage = $this->perPage($request);
        $page = max(1, (int) $request->integer('page', 1));
        $sliced = $rows->slice(($page - 1) * $perPage, $perPage)->values();

        return $this->ok($sliced, 'Success', [
            'total' => $rows->count(),
            'per_page' => $perPage,
            'current_page' => $page,
            'secondary_value' => $overallRate,
        ]);
    }

    private function aggregateRow(string $uuid, string $name, string $category, string $placeName, $records): array
    {
        $scheduled = $records->count();
        $present = $records->where('status', 'PRESENT')->count();
        $absent = $records->where('status', 'ABSENT')->count();
        $late = $records->where('status', 'LATE')->count();
        $leave = $records->where('status', 'LEAVE')->count();
        $rateNum = $scheduled > 0 ? round((($present + $late) / $scheduled) * 100, 1) : 0;

        return [
            'uuid' => $uuid,
            'name' => $name,
            'category' => $category,
            'place' => $placeName,
            'scheduled' => $scheduled,
            'present' => $present,
            'absent' => $absent,
            'late' => $late,
            'leave' => $leave,
            'rate_num' => $rateNum,
            'rate' => "{$rateNum}%",
            'date' => now()->toDateString(),
        ];
    }
}
