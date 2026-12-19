<?php

namespace App\Services;

use App\Models\AttendanceApprovalRequest;
use App\Models\AttendanceRecord;
use App\Models\AttendanceStatusHistory;
use App\Models\Holiday;
use App\Models\PlaceAssignment;
use App\Models\SessionOccurrence;
use App\Models\SessionParticipant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class AttendanceService
{
    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly CommunicationService $comm
    ) {
    }

    public function markManual(
        User $actor,
        SessionOccurrence $occurrence,
        array $entries,
        ?Request $request = null
    ): array {
        $this->authz->assertCanMarkAttendance($actor, $occurrence);

        return DB::transaction(function () use ($actor, $occurrence, $entries, $request) {
            $saved = [];
            $now = now();

            foreach ($entries as $entry) {
                $userId = (int) $entry['user_id'];
                $newStatus = strtoupper($entry['status']);
                $checkInTime = $entry['check_in_time'] ?? null;
                $remarks = $entry['remarks'] ?? null;
                $clockInAt = in_array($newStatus, ['PRESENT', 'LATE'], true) ? $now : null;

                $existing = AttendanceRecord::where('session_occurrence_id', $occurrence->id)
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $prevStatus = $existing->status;
                    $prevApproval = $existing->approval_status;

                    $existing->update([
                        'marking_source' => 'MANUAL',
                        'status' => $newStatus,
                        'requested_status' => null,
                        'approval_status' => 'NOT_REQUIRED',
                        'check_in_time' => $checkInTime ?: $existing->check_in_time,
                        'marked_at' => $now,
                        'clock_in_at' => $clockInAt,
                        'marked_by' => $actor->id,
                        'remarks' => $remarks,
                    ]);

                    AttendanceStatusHistory::create([
                        'attendance_record_id' => $existing->id,
                        'previous_status' => $prevStatus,
                        'new_status' => $newStatus,
                        'previous_approval_status' => $prevApproval,
                        'new_approval_status' => 'NOT_REQUIRED',
                        'changed_by' => $actor->id,
                        'reason' => $remarks ?? 'Manual attendance update',
                        'created_at' => $now,
                    ]);

                    AuditService::log($actor, 'ATTENDANCE_MANUAL_UPDATED', 'AttendanceRecord', $existing->id, [
                        'previous_status' => $prevStatus,
                        'new_status' => $newStatus,
                    ], $request);

                    $saved[] = $existing->fresh(['user', 'occurrence.classSession', 'occurrence.place', 'marker']);
                } else {
                    $record = AttendanceRecord::create([
                        'record_code' => $this->nextRecordCode(),
                        'session_occurrence_id' => $occurrence->id,
                        'user_id' => $userId,
                        'marking_source' => 'MANUAL',
                        'status' => $newStatus,
                        'requested_status' => null,
                        'approval_status' => 'NOT_REQUIRED',
                        'check_in_time' => $checkInTime,
                        'marked_at' => $now,
                        'clock_in_at' => $clockInAt,
                        'marked_by' => $actor->id,
                        'remarks' => $remarks,
                    ]);

                    AttendanceStatusHistory::create([
                        'attendance_record_id' => $record->id,
                        'previous_status' => null,
                        'new_status' => $newStatus,
                        'previous_approval_status' => null,
                        'new_approval_status' => 'NOT_REQUIRED',
                        'changed_by' => $actor->id,
                        'reason' => $remarks ?? 'Initial manual attendance marking',
                        'created_at' => $now,
                    ]);

                    AuditService::log($actor, 'ATTENDANCE_MANUAL_CREATED', 'AttendanceRecord', $record->id, [
                        'status' => $newStatus,
                        'occurrence_id' => $occurrence->id,
                    ], $request);

                    $saved[] = $record->fresh(['user', 'occurrence.classSession', 'occurrence.place', 'marker']);
                }
            }

            return $saved;
        });
    }

    public function selfSubmit(
        User $actor,
        SessionOccurrence $occurrence,
        string $requestedStatus = 'PRESENT',
        ?string $remark = null,
        ?string $checkInTime = null,
        ?Request $request = null
    ): AttendanceApprovalRequest {
        if ($actor->status !== 'ACTIVE' || ! $actor->self_attendance_allowed) {
            throw new AccessDeniedHttpException('Self clock-in is disabled for your account.');
        }

        if ($occurrence->status === 'CANCELLED' || $occurrence->is_holiday_skipped) {
            throw new UnprocessableEntityHttpException('This session occurrence is cancelled or skipped for a holiday.');
        }

        if (! $occurrence->classSession->self_checkin_allowed) {
            throw new AccessDeniedHttpException('Self check-in is not allowed for this session.');
        }

        $hasHoliday = Holiday::whereDate('holiday_date', $occurrence->session_date->toDateString())
            ->where('skip_sessions', true)
            ->where(fn ($q) => $q->whereNull('place_id')->orWhere('place_id', $occurrence->place_id))
            ->exists();

        if ($hasHoliday) {
            throw new UnprocessableEntityHttpException('Self clock-in is blocked on an active holiday.');
        }

        $occDate = $occurrence->session_date;
        $isParticipant = SessionParticipant::where('class_session_id', $occurrence->class_session_id)
            ->where('user_id', $actor->id)
            ->where('status', 'ACTIVE')
            ->whereDate('effective_from', '<=', $occDate)
            ->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $occDate))
            ->exists();

        $isAssignedToPlace = PlaceAssignment::where('place_id', $occurrence->place_id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->exists();

        if (! $isParticipant && ! $isAssignedToPlace && ! $actor->isAdmin()) {
            throw new AccessDeniedHttpException('You are not an active participant for this session occurrence.');
        }

        // Approved decision: 15-minute early/late grace window around [start_time, end_time] in place timezone
        $timezone = $occurrence->place->timezone ?? 'Asia/Kolkata';
        $sessionStart = Carbon::parse($occurrence->session_date->toDateString().' '.$occurrence->start_time, $timezone);
        $sessionEnd = Carbon::parse($occurrence->session_date->toDateString().' '.$occurrence->end_time, $timezone);
        if ($sessionEnd->lt($sessionStart)) {
            $sessionEnd->addDay();
        }
        $windowStart = $sessionStart->copy()->subMinutes(15);
        $windowEnd = $sessionEnd->copy()->addMinutes(15);
        $nowTz = Carbon::now($timezone);

        if ($nowTz->lt($windowStart) || $nowTz->gt($windowEnd)) {
            throw new UnprocessableEntityHttpException('Self clock-in is only allowed within 15 minutes before start through 15 minutes after session end.');
        }

        return DB::transaction(function () use ($actor, $occurrence, $requestedStatus, $remark, $checkInTime, $request) {
            $record = AttendanceRecord::where('session_occurrence_id', $occurrence->id)
                ->where('user_id', $actor->id)
                ->lockForUpdate()
                ->first();

            if ($record) {
                if ($record->approval_status === 'PENDING') {
                    throw new ConflictHttpException('You have already submitted a pending clock-in request for this session.');
                }
                if ($record->approval_status === 'APPROVED' || ($record->marking_source === 'MANUAL' && $record->status !== null)) {
                    throw new ConflictHttpException('Attendance for this session is already finalized.');
                }
                if ($record->approval_status === 'REJECTED') {
                    throw new ConflictHttpException('Resubmission after rejection is disabled for this session.');
                }
            }

            $tapTimestamp = now();

            $record = AttendanceRecord::create([
                'record_code' => $this->nextRecordCode(),
                'session_occurrence_id' => $occurrence->id,
                'user_id' => $actor->id,
                'marking_source' => 'SELF',
                'status' => null, // NULL until reviewer approves
                'requested_status' => strtoupper($requestedStatus),
                'approval_status' => 'PENDING',
                'check_in_time' => $checkInTime ?: $tapTimestamp->format('H:i:s'),
                'submitted_at' => $tapTimestamp,
                'approved_at' => null,
                'clock_in_at' => null, // Official clock_in_at MUST remain NULL until approved
                'marked_by' => $actor->id,
                'remarks' => $remark,
            ]);

            $approvalRequest = AttendanceApprovalRequest::create([
                'request_code' => $this->nextRequestCode(),
                'attendance_record_id' => $record->id,
                'submitted_by' => $actor->id,
                'requested_status' => strtoupper($requestedStatus),
                'decision' => 'PENDING',
                'member_remark' => $remark,
            ]);

            $record->update(['approval_request_id' => $approvalRequest->id]);

            AttendanceStatusHistory::create([
                'attendance_record_id' => $record->id,
                'previous_status' => null,
                'new_status' => null,
                'previous_approval_status' => null,
                'new_approval_status' => 'PENDING',
                'changed_by' => $actor->id,
                'reason' => 'Member tapped self clock-in',
                'created_at' => $tapTimestamp,
            ]);

            AuditService::log($actor, 'MEMBER_CLOCK_IN_SUBMITTED', 'AttendanceApprovalRequest', $approvalRequest->id, [
                'attendance_record_id' => $record->id,
                'occurrence_id' => $occurrence->id,
                'submitted_at' => $tapTimestamp->toIso8601String(),
            ], $request);

            return $approvalRequest->fresh(['attendanceRecord.occurrence.classSession', 'attendanceRecord.occurrence.place', 'submitter']);
        });
    }

    public function reviewApproval(
        User $actor,
        AttendanceApprovalRequest $approvalRequest,
        string $decision,
        ?string $reviewerNotes = null,
        ?Request $request = null
    ): AttendanceApprovalRequest {
        $normalized = strtoupper($decision);
        if (! in_array($normalized, ['APPROVED', 'REJECTED'], true)) {
            throw new UnprocessableEntityHttpException('Invalid approval decision.');
        }

        if ($normalized === 'REJECTED' && trim((string) $reviewerNotes) === '') {
            throw new UnprocessableEntityHttpException('A rejection reason is required.');
        }

        $result = DB::transaction(function () use ($actor, $approvalRequest, $normalized, $reviewerNotes, $request) {
            $lockedRequest = AttendanceApprovalRequest::with('attendanceRecord.occurrence.classSession', 'attendanceRecord.occurrence.place', 'submitter')
                ->where('id', $approvalRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $record = AttendanceRecord::where('id', $lockedRequest->attendance_record_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authz->assertCanApproveOccurrence($actor, $lockedRequest->attendanceRecord->occurrence, $record->user_id);

            if ($lockedRequest->decision !== 'PENDING') {
                throw new ConflictHttpException('This approval request has already been reviewed.');
            }

            $approvalTimestamp = now();
            $prevStatus = $record->status;
            $prevApproval = $record->approval_status;

            $lockedRequest->update([
                'decision' => $normalized,
                'reviewer_id' => $actor->id,
                'reviewed_at' => $approvalTimestamp,
                'reviewer_notes' => $reviewerNotes,
            ]);

            $newStatus = $normalized === 'APPROVED' ? $lockedRequest->requested_status : null;
            $officialClockIn = $normalized === 'APPROVED' ? $approvalTimestamp : null;

            $record->update([
                'status' => $newStatus,
                'approval_status' => $normalized,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $approvalTimestamp,
                'approved_at' => $normalized === 'APPROVED' ? $approvalTimestamp : null,
                'clock_in_at' => $officialClockIn, // MUST equal approved_at for approved self clock-in; NULL on reject
                'check_in_time' => $officialClockIn ? $officialClockIn->format('H:i:s') : $record->check_in_time,
                'remarks' => $reviewerNotes ?: $record->remarks,
            ]);

            AttendanceStatusHistory::create([
                'attendance_record_id' => $record->id,
                'previous_status' => $prevStatus,
                'new_status' => $newStatus,
                'previous_approval_status' => $prevApproval,
                'new_approval_status' => $normalized,
                'changed_by' => $actor->id,
                'reason' => $reviewerNotes ?? "Request {$normalized}",
                'created_at' => $approvalTimestamp,
            ]);

            AuditService::log($actor, "APPROVAL_{$normalized}", 'AttendanceApprovalRequest', $lockedRequest->id, [
                'attendance_record_id' => $record->id,
                'new_status' => $newStatus,
                'approved_at' => $normalized === 'APPROVED' ? $approvalTimestamp->toIso8601String() : null,
            ], $request);

            return $lockedRequest->fresh([
                'attendanceRecord.occurrence.classSession',
                'attendanceRecord.occurrence.place',
                'submitter',
                'reviewer',
            ]);
        });

        // Queue optional outcome email if submitter has email
        if ($result->submitter?->email) {
            $occ = $result->attendanceRecord?->occurrence;
            $this->comm->queueFromTemplate(
                $result->submitter->email,
                'approval_outcome',
                [
                    'name' => $result->submitter->name,
                    'session_name' => $occ?->classSession?->name ?? '',
                    'session_date' => $occ?->session_date?->format('d M Y') ?? '',
                    'decision' => $normalized,
                    'reviewer_notes' => $reviewerNotes ?? '',
                    'clock_in_at' => $result->attendanceRecord?->clock_in_at?->format('d M Y H:i:s') ?? 'N/A',
                ],
                $actor,
                $result->submitter->id,
                $occ?->id
            );
        }

        return $result;
    }

    private function nextRecordCode(): string
    {
        return 'ATT-'.now()->format('Y').'-'.str_pad((string) (AttendanceRecord::count() + 101), 3, '0', STR_PAD_LEFT).'-'.substr(uniqid(), -3);
    }

    private function nextRequestCode(): string
    {
        return 'REQ-'.now()->format('Y').'-'.str_pad((string) (AttendanceApprovalRequest::count() + 11), 3, '0', STR_PAD_LEFT).'-'.substr(uniqid(), -3);
    }
}
