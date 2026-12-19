<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\SessionOccurrence;
use App\Models\SessionParticipant;
use App\Models\User;
use Carbon\Carbon;

class MonthlyReportService
{
    public function __construct(private readonly AuthorizationService $authz)
    {
    }

    public function buildMonthlyReport(User $actor, array $filters): array
    {
        $month = $filters['month'] ?? now()->format('Y-m');
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $visiblePlaces = $this->authz->visiblePlaceIds($actor);
        $placeIdFilter = ! empty($filters['place_id']) ? (int) $filters['place_id'] : null;
        $sessionIdFilter = ! empty($filters['class_session_id']) ? (int) $filters['class_session_id'] : null;
        $memberIdFilter = ! empty($filters['member_id']) ? (int) $filters['member_id'] : null;
        $statusFilter = ! empty($filters['status']) ? strtoupper((string) $filters['status']) : null;

        if ($placeIdFilter && $visiblePlaces !== null && ! in_array($placeIdFilter, $visiblePlaces, true)) {
            $visiblePlaces = [-1]; // outside scope -> empty
        }

        $holidays = Holiday::whereBetween('holiday_date', [$start->toDateString(), $end->toDateString()])
            ->where('skip_sessions', true)
            ->get();

        $occurrences = SessionOccurrence::with(['classSession', 'place'])
            ->whereBetween('session_date', [$start->toDateString(), $end->toDateString()])
            ->where('status', '!=', 'CANCELLED')
            ->when($visiblePlaces !== null, fn ($q) => $q->whereIn('place_id', $visiblePlaces))
            ->when($placeIdFilter, fn ($q) => $q->where('place_id', $placeIdFilter))
            ->when($sessionIdFilter, fn ($q) => $q->where('class_session_id', $sessionIdFilter))
            ->orderBy('session_date')
            ->orderBy('start_time')
            ->get()
            ->filter(function (SessionOccurrence $occ) use ($holidays) {
                $dateStr = $occ->session_date->toDateString();

                return ! $holidays->contains(fn (Holiday $h) => $h->holiday_date->toDateString() === $dateStr
                    && ($h->place_id === null || (int) $h->place_id === (int) $occ->place_id));
            })
            ->values();

        $sessionIds = $occurrences->pluck('class_session_id')->unique()->all();

        $participantsQuery = SessionParticipant::with(['user.roles'])
            ->whereIn('class_session_id', $sessionIds)
            ->where('status', 'ACTIVE')
            ->when($memberIdFilter, fn ($q) => $q->where('user_id', $memberIdFilter));

        $participants = $participantsQuery->get();

        // Also include any attendance records recorded directly for occurrences even if participant row wasn't created
        $records = AttendanceRecord::with(['user', 'reviewer'])
            ->whereIn('session_occurrence_id', $occurrences->pluck('id')->all())
            ->when($memberIdFilter, fn ($q) => $q->where('user_id', $memberIdFilter))
            ->get();

        $recordsByOccUser = $records->keyBy(fn (AttendanceRecord $r) => "{$r->session_occurrence_id}:{$r->user_id}");

        $detailRows = collect();
        $memberBuckets = [];

        $initBucket = function (User $user) use (&$memberBuckets) {
            if (! isset($memberBuckets[$user->id])) {
                $memberBuckets[$user->id] = [
                    'member_id' => $user->id,
                    'member_code' => $user->member_code ?: $user->user_code,
                    'member_name' => $user->name,
                    'email' => $user->email,
                    'total_scheduled' => 0,
                    'present_count' => 0,
                    'late_count' => 0,
                    'attended_count' => 0,
                    'absent_count' => 0,
                    'leave_count' => 0,
                    'pending_count' => 0,
                    'rejected_count' => 0,
                    'not_marked_count' => 0,
                    'attendance_percentage' => 'N/A',
                ];
            }
        };

        foreach ($occurrences as $occ) {
            $occParticipants = $participants->filter(function (SessionParticipant $sp) use ($occ) {
                if ((int) $sp->class_session_id !== (int) $occ->class_session_id) {
                    return false;
                }
                $d = $occ->session_date;

                return $sp->effective_from->lte($d) && (! $sp->effective_until || $sp->effective_until->gte($d));
            });

            $userMap = [];
            foreach ($occParticipants as $sp) {
                if ($sp->user) {
                    $userMap[$sp->user->id] = $sp->user;
                }
            }
            foreach ($records->where('session_occurrence_id', $occ->id) as $rec) {
                if ($rec->user) {
                    $userMap[$rec->user->id] = $rec->user;
                }
            }

            foreach ($userMap as $user) {
                $initBucket($user);
                $memberBuckets[$user->id]['total_scheduled']++;

                /** @var AttendanceRecord|null $rec */
                $rec = $recordsByOccUser->get("{$occ->id}:{$user->id}");
                $tz = $occ->place?->timezone ?? 'Asia/Kolkata';

                if (! $rec) {
                    $result = 'NOT MARKED';
                    $approvalState = 'NOT_REQUIRED';
                    $officialClockIn = null;
                    $submittedAt = null;
                    $reviewerName = null;
                    $memberBuckets[$user->id]['not_marked_count']++;
                } elseif ($rec->approval_status === 'PENDING') {
                    $result = 'PENDING';
                    $approvalState = 'PENDING';
                    $officialClockIn = null;
                    $submittedAt = $rec->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
                    $reviewerName = null;
                    $memberBuckets[$user->id]['pending_count']++;
                } elseif ($rec->approval_status === 'REJECTED') {
                    $result = 'REJECTED';
                    $approvalState = 'REJECTED';
                    $officialClockIn = null;
                    $submittedAt = $rec->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
                    $reviewerName = $rec->reviewer?->name;
                    $memberBuckets[$user->id]['rejected_count']++;
                } else {
                    $result = $rec->status ?: 'NOT MARKED';
                    $approvalState = $rec->approval_status;
                    $officialClockIn = $rec->clock_in_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
                    $submittedAt = $rec->submitted_at?->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
                    $reviewerName = $rec->reviewer?->name;

                    if ($result === 'PRESENT') {
                        $memberBuckets[$user->id]['present_count']++;
                        $memberBuckets[$user->id]['attended_count']++;
                    } elseif ($result === 'LATE') {
                        $memberBuckets[$user->id]['late_count']++;
                        $memberBuckets[$user->id]['attended_count']++;
                    } elseif ($result === 'ABSENT') {
                        $memberBuckets[$user->id]['absent_count']++;
                    } elseif ($result === 'LEAVE') {
                        $memberBuckets[$user->id]['leave_count']++;
                    } else {
                        $memberBuckets[$user->id]['not_marked_count']++;
                    }
                }

                if ($statusFilter && $result !== $statusFilter) {
                    continue;
                }

                $detailRows->push([
                    'occurrence_id' => $occ->id,
                    'member_id' => $user->id,
                    'member_code' => $user->member_code ?: $user->user_code,
                    'member_name' => $user->name,
                    'place' => $occ->place?->name ?? '',
                    'session_name' => $occ->classSession?->name ?? '',
                    'session_date' => $occ->session_date->format('Y-m-d'),
                    'scheduled_start' => substr((string) $occ->start_time, 0, 5),
                    'scheduled_end' => substr((string) $occ->end_time, 0, 5),
                    'attendance_result' => $result,
                    'official_clock_in' => $officialClockIn,
                    'submitted_at' => $submittedAt,
                    'approval_status' => $approvalState,
                    'reviewer' => $reviewerName ?? '—',
                ]);
            }
        }

        // Compute per-member attendance % = attended / (scheduled - approved leave) * 100
        foreach ($memberBuckets as &$bucket) {
            $denom = $bucket['total_scheduled'] - $bucket['leave_count'];
            $bucket['attendance_percentage'] = $denom > 0
                ? round(($bucket['attended_count'] / $denom) * 100, 1).'%'
                : 'N/A';
        }
        unset($bucket);

        $memberSummaries = array_values($memberBuckets);

        $totals = [
            'total_scheduled' => collect($memberSummaries)->sum('total_scheduled'),
            'attended_count' => collect($memberSummaries)->sum('attended_count'),
            'present_count' => collect($memberSummaries)->sum('present_count'),
            'late_count' => collect($memberSummaries)->sum('late_count'),
            'absent_count' => collect($memberSummaries)->sum('absent_count'),
            'leave_count' => collect($memberSummaries)->sum('leave_count'),
            'pending_count' => collect($memberSummaries)->sum('pending_count'),
            'rejected_count' => collect($memberSummaries)->sum('rejected_count'),
            'not_marked_count' => collect($memberSummaries)->sum('not_marked_count'),
        ];
        $overallDenom = $totals['total_scheduled'] - $totals['leave_count'];
        $totals['attendance_percentage'] = $overallDenom > 0
            ? round(($totals['attended_count'] / $overallDenom) * 100, 1).'%'
            : 'N/A';

        return [
            'month' => $month,
            'totals' => $totals,
            'member_summaries' => $memberSummaries,
            'details' => $detailRows->values()->all(),
        ];
    }
}
