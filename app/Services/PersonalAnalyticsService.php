<?php

namespace App\Services;

use App\Models\AttendanceApprovalRequest;
use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\PlaceAssignment;
use App\Models\SessionOccurrence;
use App\Models\SessionParticipant;
use App\Models\User;
use Carbon\Carbon;

class PersonalAnalyticsService
{
    public function buildForUser(User $actor): array
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $today = $nowIst->toDateString();
        $horizonEnd = $nowIst->copy()->addDays(14)->toDateString();

        $participantRows = SessionParticipant::where('user_id', $actor->id)
            ->where('status', 'ACTIVE')
            ->get();
        $participantClassIds = $participantRows->pluck('class_session_id')->all();

        $assignedPlaceIds = PlaceAssignment::where('user_id', $actor->id)
            ->where('is_active', true)
            ->pluck('place_id')
            ->all();

        $userRecords = AttendanceRecord::with(['occurrence.classSession', 'occurrence.place', 'approvalRequest'])
            ->where('user_id', $actor->id)
            ->get();

        $recordedOccIds = $userRecords->pluck('session_occurrence_id')->unique()->all();

        $occurrences = SessionOccurrence::with(['classSession', 'place'])
            ->where('status', '!=', 'CANCELLED')
            ->where('is_holiday_skipped', false)
            ->where(function ($q) use ($participantClassIds, $assignedPlaceIds, $recordedOccIds, $horizonEnd) {
                $q->whereIn('id', $recordedOccIds);
                if (! empty($participantClassIds)) {
                    $q->orWhere(function ($sub) use ($participantClassIds, $horizonEnd) {
                        $sub->whereIn('class_session_id', $participantClassIds)
                            ->whereDate('session_date', '<=', $horizonEnd);
                    });
                }
                if (! empty($assignedPlaceIds)) {
                    $q->orWhere(function ($sub) use ($assignedPlaceIds, $horizonEnd) {
                        $sub->whereIn('place_id', $assignedPlaceIds)
                            ->whereDate('session_date', '<=', $horizonEnd);
                    });
                }
            })
            ->orderByDesc('session_date')
            ->orderByDesc('start_time')
            ->get();

        $holidays = Holiday::where('skip_sessions', true)->get();
        $recordsByOcc = $userRecords->keyBy('session_occurrence_id');

        $sessionsAttended = 0;
        $sessionsMissed = 0;
        $presentCount = 0;
        $lateStatusCount = 0;
        $absentCount = 0;
        $rejectedCount = 0;
        $unmarkedMissedCount = 0;
        $leaveCount = 0;
        $pendingCount = 0;

        $earlyCount = 0;
        $onTimeCount = 0;
        $lateClockInCount = 0;

        $recentSessions = [];
        $upcomingSessions = [];

        foreach ($occurrences as $occ) {
            $occDate = $occ->session_date->toDateString();

            $isSkippedHoliday = $holidays->contains(function (Holiday $h) use ($occDate, $occ) {
                return $h->holiday_date->toDateString() === $occDate
                    && ($h->place_id === null || (int) $h->place_id === (int) $occ->place_id);
            });
            if ($isSkippedHoliday) {
                continue;
            }

            $rec = $recordsByOcc->get($occ->id);
            $isParticipantActiveOnDate = $participantRows->contains(function (SessionParticipant $sp) use ($occ) {
                return (int) $sp->class_session_id === (int) $occ->class_session_id
                    && $sp->effective_from->lte($occ->session_date)
                    && ($sp->effective_until === null || $sp->effective_until->gte($occ->session_date));
            });
            $isAssignedPlace = in_array($occ->place_id, $assignedPlaceIds, true);

            if (! $rec && ! $isParticipantActiveOnDate && ! $isAssignedPlace) {
                continue;
            }

            $tz = $occ->place?->timezone ?? 'Asia/Kolkata';
            $sessionStart = Carbon::parse($occDate.' '.$occ->start_time, $tz);
            $sessionEnd = Carbon::parse($occDate.' '.$occ->end_time, $tz);
            if ($sessionEnd->lt($sessionStart)) {
                $sessionEnd->addDay();
            }
            $windowStart = $sessionStart->copy()->subMinutes(15);
            $windowEnd = $sessionEnd->copy()->addMinutes(15);
            $nowTz = Carbon::now($tz);

            $req = $rec?->approvalRequest;
            $approvalStatus = $req?->decision ?? $rec?->approval_status ?? null;

            // Build upcoming / today self check-in list
            if ($occDate >= $today && $occDate <= $horizonEnd) {
                $windowOpen = $nowTz->betweenIncluded($windowStart, $windowEnd);
                $canClockIn = $actor->status === 'ACTIVE'
                    && (bool) $actor->self_attendance_allowed
                    && (bool) ($occ->classSession?->self_checkin_allowed)
                    && $windowOpen
                    && $rec === null;

                $upcomingSessions[] = [
                    'id' => $occ->id,
                    'occurrence_code' => $occ->occurrence_code,
                    'class_session_id' => $occ->class_session_id,
                    'session_name' => $occ->classSession?->name ?? 'Session',
                    'session_code' => $occ->classSession?->session_code ?? '',
                    'place_id' => $occ->place_id,
                    'place_name' => $occ->place?->name ?? 'Main Centre',
                    'place_timezone' => $tz,
                    'session_date' => $occDate,
                    'start_time' => substr((string) $occ->start_time, 0, 5),
                    'end_time' => substr((string) $occ->end_time, 0, 5),
                    'self_checkin_allowed' => (bool) ($occ->classSession?->self_checkin_allowed),
                    'window_open' => $windowOpen,
                    'can_clock_in' => $canClockIn,
                    'attendance_status' => $rec?->status,
                    'approval_status' => $approvalStatus,
                    'submitted_at' => $rec?->submitted_at?->toIso8601String(),
                    'approved_at' => $rec?->approved_at?->toIso8601String(),
                    'clock_in_at' => $rec?->clock_in_at?->toIso8601String(),
                    'reviewer_notes' => $req?->reviewer_notes,
                ];
            }

            // Evaluate past / ended / already-recorded sessions for Attended, Missed & Clock-In Timing Ratios
            $hasEnded = $nowTz->gt($sessionEnd);
            if (! $rec && ! $hasEnded) {
                continue;
            }

            $timingBucket = null;
            $checkInMoment = null;
            if ($rec) {
                if ($rec->submitted_at) {
                    $checkInMoment = $rec->submitted_at->copy()->setTimezone($tz);
                } elseif ($rec->clock_in_at) {
                    $checkInMoment = $rec->clock_in_at->copy()->setTimezone($tz);
                } elseif ($rec->check_in_time) {
                    $checkInMoment = Carbon::parse($occDate.' '.$rec->check_in_time, $tz);
                } elseif ($rec->marked_at) {
                    $checkInMoment = $rec->marked_at->copy()->setTimezone($tz);
                }
            }

            $resolvedStatus = 'MISSED';
            if ($rec) {
                if (in_array($rec->status, ['PRESENT', 'LATE'], true)) {
                    $sessionsAttended++;
                    $resolvedStatus = $rec->status;
                    if ($rec->status === 'LATE') {
                        $lateStatusCount++;
                    } else {
                        $presentCount++;
                    }

                    // Timing bucket: Late (> 5 min after start or LATE status), Early (> 5 min before start), On Time ([-5m, +5m])
                    if ($rec->status === 'LATE') {
                        $timingBucket = 'LATE';
                        $lateClockInCount++;
                    } elseif ($checkInMoment !== null) {
                        $diffSeconds = $sessionStart->diffInSeconds($checkInMoment, false);
                        if ($diffSeconds > 300) {
                            $timingBucket = 'LATE';
                            $lateClockInCount++;
                        } elseif ($diffSeconds < -300) {
                            $timingBucket = 'EARLY';
                            $earlyCount++;
                        } else {
                            $timingBucket = 'ON_TIME';
                            $onTimeCount++;
                        }
                    } else {
                        $timingBucket = 'ON_TIME';
                        $onTimeCount++;
                    }
                } elseif ($rec->status === 'ABSENT' || $rec->approval_status === 'REJECTED') {
                    $sessionsMissed++;
                    $resolvedStatus = $rec->approval_status === 'REJECTED' ? 'REJECTED' : 'ABSENT';
                    $timingBucket = 'MISSED';
                    if ($rec->approval_status === 'REJECTED') {
                        $rejectedCount++;
                    } else {
                        $absentCount++;
                    }
                } elseif ($rec->status === 'LEAVE') {
                    $leaveCount++;
                    $resolvedStatus = 'LEAVE';
                    $timingBucket = 'LEAVE';
                } elseif ($rec->approval_status === 'PENDING') {
                    $pendingCount++;
                    $resolvedStatus = 'PENDING';
                    $timingBucket = 'PENDING';
                }
            } else {
                // Past occurrence ended without any record -> missed session
                $sessionsMissed++;
                $unmarkedMissedCount++;
                $resolvedStatus = 'MISSED';
                $timingBucket = 'MISSED';
            }

            if (count($recentSessions) < 12) {
                $recentSessions[] = [
                    'occurrence_id' => $occ->id,
                    'session_name' => $occ->classSession?->name ?? 'Session',
                    'place_name' => $occ->place?->name ?? 'Main Centre',
                    'session_date' => $occDate,
                    'scheduled_start' => substr((string) $occ->start_time, 0, 5),
                    'scheduled_end' => substr((string) $occ->end_time, 0, 5),
                    'clock_in_time' => $checkInMoment ? $checkInMoment->format('H:i') : '--',
                    'status' => $resolvedStatus,
                    'timing_bucket' => $timingBucket,
                ];
            }
        }

        // Order upcoming ascending by date/time
        usort($upcomingSessions, function ($a, $b) {
            return [$a['session_date'], $a['start_time']] <=> [$b['session_date'], $b['start_time']];
        });

        $currentSession = collect($upcomingSessions)->first(fn ($item) => $item['window_open'])
            ?? collect($upcomingSessions)->first(fn ($item) => $item['session_date'] === $today);

        $totalEvaluated = $sessionsAttended + $sessionsMissed;
        $attendanceRate = $totalEvaluated > 0 ? round(($sessionsAttended / $totalEvaluated) * 100, 1) : 0;

        $totalClocked = $earlyCount + $onTimeCount + $lateClockInCount;
        $earlyPct = $totalClocked > 0 ? round(($earlyCount / $totalClocked) * 100, 1) : 0;
        $onTimePct = $totalClocked > 0 ? round(($onTimeCount / $totalClocked) * 100, 1) : 0;
        $latePct = $totalClocked > 0 ? round(($lateClockInCount / $totalClocked) * 100, 1) : 0;

        $recentRequests = AttendanceApprovalRequest::with([
            'attendanceRecord.occurrence.classSession',
            'attendanceRecord.occurrence.place',
        ])
            ->where('submitted_by', $actor->id)
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (AttendanceApprovalRequest $req) {
                $rec = $req->attendanceRecord;
                $occ = $rec?->occurrence;

                return [
                    'id' => $req->id,
                    'request_code' => $req->request_code,
                    'session_occurrence_id' => $rec?->session_occurrence_id,
                    'session_name' => $occ?->classSession?->name ?? 'Session',
                    'place_name' => $occ?->place?->name ?? 'Main Centre',
                    'session_date' => $occ?->session_date?->toDateString(),
                    'start_time' => $occ ? substr((string) $occ->start_time, 0, 5) : null,
                    'end_time' => $occ ? substr((string) $occ->end_time, 0, 5) : null,
                    'requested_status' => $req->requested_status,
                    'approval_status' => $req->decision,
                    'submitted_at' => ($rec?->submitted_at ?? $req->created_at)?->toIso8601String(),
                    'approved_at' => $rec?->approved_at?->toIso8601String(),
                    'clock_in_at' => $rec?->clock_in_at?->toIso8601String(),
                    'reviewer_notes' => $req->reviewer_notes,
                ];
            })
            ->values();

        return [
            'mode' => 'personal',
            'role' => $actor->primaryRole(),
            'profile' => [
                'id' => $actor->id,
                'user_code' => $actor->user_code,
                'member_code' => $actor->member_code,
                'employee_code' => $actor->employee_code,
                'name' => $actor->name,
                'email' => $actor->email,
                'self_attendance_allowed' => (bool) $actor->self_attendance_allowed,
            ],
            'summary' => [
                'total_evaluated_sessions' => $totalEvaluated,
                'sessions_attended' => $sessionsAttended,
                'sessions_missed' => $sessionsMissed,
                'present_count' => $presentCount,
                'late_status_count' => $lateStatusCount,
                'absent_count' => $absentCount,
                'rejected_count' => $rejectedCount,
                'unmarked_missed_count' => $unmarkedMissedCount,
                'leave_count' => $leaveCount,
                'pending_count' => $pendingCount,
                'attendance_rate' => $attendanceRate,
            ],
            'clock_in_ratios' => [
                'total_clocked_sessions' => $totalClocked,
                'early_count' => $earlyCount,
                'on_time_count' => $onTimeCount,
                'late_count' => $lateClockInCount,
                'early_percentage' => $earlyPct,
                'on_time_percentage' => $onTimePct,
                'late_percentage' => $latePct,
            ],
            'recent_sessions' => $recentSessions,
            'current_session' => $currentSession,
            'upcoming_sessions' => $upcomingSessions,
            'request_statuses' => $recentRequests,
        ];
    }
}
