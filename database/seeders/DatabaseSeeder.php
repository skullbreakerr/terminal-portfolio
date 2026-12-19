<?php

namespace Database\Seeders;

use App\Models\AttendanceApprovalRequest;
use App\Models\AttendanceRecord;
use App\Models\AttendanceStatusHistory;
use App\Models\ClassSession;
use App\Models\Holiday;
use App\Models\Place;
use App\Models\PlaceAssignment;
use App\Models\Role;
use App\Models\ScheduleRule;
use App\Models\SessionParticipant;
use App\Models\User;
use App\Models\UserHierarchy;
use App\Services\OccurrenceGeneratorService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RoleSeeder::class);
        $this->call(CommunicationSeeder::class);

        $roles = Role::pluck('id', 'name');
        $adminPassword = env('BOOTSTRAP_ADMIN_PASSWORD') ?: Str::password(16);
        $staffPassword = env('SEED_STAFF_PASSWORD') ?: Str::password(16);

        $admin = User::updateOrCreate(
            ['email' => env('BOOTSTRAP_ADMIN_EMAIL', 'dhruv@baps-attendance.org')],
            [
                'user_code' => 'USR-2026-001',
                'employee_code' => 'EMP-001',
                'name' => 'Dhruv Patel',
                'phone' => '+91 98765 43210',
                'password' => Hash::make($adminPassword),
                'access_type' => 'Staff',
                'joining_date' => '2026-01-15',
                'self_attendance_allowed' => false,
                'status' => 'ACTIVE',
                'address' => 'Shahibaug Road, Ahmedabad',
                'remarks' => 'Organization-wide system administrator',
            ]
        );
        $admin->roles()->sync([$roles['ADMIN'] => ['assigned_by' => $admin->id]]);

        $riya = User::updateOrCreate(
            ['email' => 'riya@baps-attendance.org'],
            [
                'user_code' => 'USR-2026-002',
                'employee_code' => 'EMP-002',
                'name' => 'Riya Shah',
                'phone' => '+91 98765 43211',
                'password' => Hash::make($staffPassword),
                'access_type' => 'Staff',
                'joining_date' => '2026-02-01',
                'self_attendance_allowed' => true,
                'status' => 'ACTIVE',
                'address' => 'Navrangpura, Ahmedabad',
                'remarks' => 'Main Centre coordinator',
            ]
        );
        $riya->roles()->sync([$roles['SUB_ADMIN'] => ['assigned_by' => $admin->id]]);

        $aarav = User::updateOrCreate(
            ['email' => 'aarav@baps-attendance.org'],
            [
                'user_code' => 'USR-2026-003',
                'employee_code' => 'EMP-003',
                'name' => 'Aarav Mehta',
                'phone' => '+91 98765 43212',
                'password' => Hash::make($staffPassword),
                'access_type' => 'Staff',
                'joining_date' => '2026-03-10',
                'self_attendance_allowed' => true,
                'status' => 'ACTIVE',
                'address' => 'Satellite, Ahmedabad',
                'remarks' => 'Attendance marker for West Branch',
            ]
        );
        $aarav->roles()->sync([$roles['EMPLOYEE'] => ['assigned_by' => $riya->id]]);

        $kavya = User::updateOrCreate(
            ['email' => 'kavya@baps-attendance.org'],
            [
                'user_code' => 'USR-2026-005',
                'employee_code' => 'EMP-004',
                'name' => 'Kavya Patel',
                'phone' => '+91 98765 43214',
                'password' => Hash::make($staffPassword),
                'access_type' => 'Staff',
                'joining_date' => '2026-03-20',
                'self_attendance_allowed' => true,
                'status' => 'ACTIVE',
                'address' => 'Sector 11, Gandhinagar',
                'remarks' => 'East Branch place manager',
            ]
        );
        $kavya->roles()->sync([$roles['SUB_ADMIN'] => ['assigned_by' => $admin->id]]);

        $anaya = User::updateOrCreate(
            ['email' => 'anaya@baps-attendance.org'],
            [
                'user_code' => 'USR-2026-004',
                'member_code' => 'MEM-001',
                'name' => 'Anaya Desai',
                'phone' => '+91 98765 43213',
                'password' => Hash::make($staffPassword),
                'access_type' => 'Member',
                'joining_date' => '2026-04-01',
                'self_attendance_allowed' => true,
                'status' => 'ACTIVE',
                'address' => 'Prahlad Nagar, Ahmedabad',
                'remarks' => 'Regular morning attendee',
            ]
        );
        $anaya->roles()->sync([$roles['MEMBER'] => ['assigned_by' => $aarav->id]]);

        $vivaan = User::updateOrCreate(
            ['email' => 'vivaan@baps-attendance.org'],
            [
                'user_code' => 'USR-2026-006',
                'member_code' => 'MEM-002',
                'name' => 'Vivaan Shah',
                'phone' => '+91 98765 43215',
                'password' => Hash::make($staffPassword),
                'access_type' => 'Member',
                'joining_date' => '2026-04-15',
                'self_attendance_allowed' => true,
                'status' => 'ACTIVE',
                'address' => 'Bopal, Ahmedabad',
                'remarks' => 'Weekend batch member',
            ]
        );
        $vivaan->roles()->sync([$roles['MEMBER'] => ['assigned_by' => $aarav->id]]);

        // Hierarchy
        UserHierarchy::updateOrCreate(['child_user_id' => $riya->id], ['manager_user_id' => $admin->id, 'assigned_by' => $admin->id]);
        UserHierarchy::updateOrCreate(['child_user_id' => $kavya->id], ['manager_user_id' => $admin->id, 'assigned_by' => $admin->id]);
        UserHierarchy::updateOrCreate(['child_user_id' => $aarav->id], ['manager_user_id' => $riya->id, 'assigned_by' => $admin->id]);
        UserHierarchy::updateOrCreate(['child_user_id' => $anaya->id], ['manager_user_id' => $aarav->id, 'assigned_by' => $riya->id]);
        UserHierarchy::updateOrCreate(['child_user_id' => $vivaan->id], ['manager_user_id' => $aarav->id, 'assigned_by' => $riya->id]);

        // Places
        $mainCentre = Place::updateOrCreate(
            ['code' => 'LOC-001'],
            [
                'name' => 'Main Centre',
                'place_type' => 'Main Centre',
                'city' => 'Ahmedabad',
                'state' => 'Gujarat',
                'phone' => '+91 79 2286 1100',
                'email' => 'maincentre@baps-attendance.org',
                'address' => 'Shahibaug Mandir Campus, Ahmedabad',
                'timezone' => 'Asia/Kolkata',
                'capacity' => 470,
                'status' => 'ACTIVE',
                'remarks' => 'Primary hub with assembly halls',
                'rooms_meta' => [
                    ['room_name' => 'Sabha Hall A', 'capacity' => 300, 'coordinator_name' => 'Riya Shah', 'floor' => 'Ground Floor', 'status' => 'ACTIVE', 'remarks' => 'Main morning session hall'],
                    ['room_name' => 'Seminar Room B', 'capacity' => 170, 'coordinator_name' => 'Aarav Mehta', 'floor' => '1st Floor', 'status' => 'ACTIVE', 'remarks' => 'Youth briefing hall'],
                ],
            ]
        );

        $westBranch = Place::updateOrCreate(
            ['code' => 'LOC-002'],
            [
                'name' => 'West Branch',
                'place_type' => 'Sub Branch',
                'city' => 'Ahmedabad',
                'state' => 'Gujarat',
                'phone' => '+91 79 2675 2200',
                'email' => 'westbranch@baps-attendance.org',
                'address' => 'Satellite Road, West Ahmedabad',
                'timezone' => 'Asia/Kolkata',
                'capacity' => 330,
                'status' => 'ACTIVE',
                'remarks' => 'Weekend & youth hub',
                'rooms_meta' => [
                    ['room_name' => 'West Assembly Hall', 'capacity' => 330, 'coordinator_name' => 'Aarav Mehta', 'floor' => 'Ground Floor', 'status' => 'ACTIVE', 'remarks' => 'Assembly hall'],
                ],
            ]
        );

        $eastBranch = Place::updateOrCreate(
            ['code' => 'LOC-003'],
            [
                'name' => 'East Branch',
                'place_type' => 'Sub Branch',
                'city' => 'Gandhinagar',
                'state' => 'Gujarat',
                'phone' => '+91 79 2324 3300',
                'email' => 'eastbranch@baps-attendance.org',
                'address' => 'Sector 11, Gandhinagar',
                'timezone' => 'Asia/Kolkata',
                'capacity' => 245,
                'status' => 'ACTIVE',
                'remarks' => 'Evening Satsang centre',
                'rooms_meta' => [
                    ['room_name' => 'Satsang Hall', 'capacity' => 245, 'coordinator_name' => 'Kavya Patel', 'floor' => 'Ground Floor', 'status' => 'ACTIVE', 'remarks' => 'Sunday evening hall'],
                ],
            ]
        );

        // Place Assignments
        PlaceAssignment::updateOrCreate(['place_id' => $mainCentre->id, 'user_id' => $admin->id], ['assignment_type' => 'MANAGER', 'can_approve' => true, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $admin->id]);
        PlaceAssignment::updateOrCreate(['place_id' => $mainCentre->id, 'user_id' => $riya->id], ['assignment_type' => 'MANAGER', 'can_approve' => true, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $admin->id]);
        PlaceAssignment::updateOrCreate(['place_id' => $mainCentre->id, 'user_id' => $anaya->id], ['assignment_type' => 'MEMBER', 'can_approve' => false, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $riya->id]);
        PlaceAssignment::updateOrCreate(['place_id' => $westBranch->id, 'user_id' => $aarav->id], ['assignment_type' => 'EMPLOYEE', 'can_approve' => false, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $admin->id]);
        PlaceAssignment::updateOrCreate(['place_id' => $westBranch->id, 'user_id' => $vivaan->id], ['assignment_type' => 'MEMBER', 'can_approve' => false, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $aarav->id]);
        PlaceAssignment::updateOrCreate(['place_id' => $eastBranch->id, 'user_id' => $kavya->id], ['assignment_type' => 'MANAGER', 'can_approve' => true, 'is_active' => true, 'started_at' => '2026-12-01', 'assigned_by' => $admin->id]);

        // Class Sessions
        $morningSession = ClassSession::updateOrCreate(
            ['session_code' => 'SES-001'],
            [
                'place_id' => $mainCentre->id,
                'name' => 'Morning Session',
                'category' => 'Regular',
                'duration_minutes' => 120,
                'frequency' => 'Daily',
                'schedule_label' => 'Mon–Fri',
                'self_checkin_allowed' => true,
                'status' => 'ACTIVE',
                'description' => 'Daily morning assembly and attendance tracking',
                'groups_meta' => [
                    ['group_name' => 'Karyakar Group A', 'place_name' => 'Main Centre', 'coordinator' => 'Riya Shah', 'target_count' => 50, 'status' => 'ACTIVE', 'remarks' => 'Core morning group'],
                    ['group_name' => 'Yuvak Mandal', 'place_name' => 'Main Centre', 'coordinator' => 'Aarav Mehta', 'target_count' => 35, 'status' => 'ACTIVE', 'remarks' => 'Youth wing'],
                ],
            ]
        );

        $weekendSession = ClassSession::updateOrCreate(
            ['session_code' => 'SES-002'],
            [
                'place_id' => $westBranch->id,
                'name' => 'Weekend Session',
                'category' => 'Regular',
                'duration_minutes' => 120,
                'frequency' => 'Weekend',
                'schedule_label' => 'Saturday',
                'self_checkin_allowed' => true,
                'status' => 'ACTIVE',
                'description' => 'Saturday morning study & community gathering',
                'groups_meta' => [
                    ['group_name' => 'West Weekend Batch', 'place_name' => 'West Branch', 'coordinator' => 'Aarav Mehta', 'target_count' => 64, 'status' => 'ACTIVE', 'remarks' => 'Saturday 9 AM batch'],
                ],
            ]
        );

        $eveningSession = ClassSession::updateOrCreate(
            ['session_code' => 'SES-003'],
            [
                'place_id' => $eastBranch->id,
                'name' => 'Evening Session',
                'category' => 'Special Event',
                'duration_minutes' => 120,
                'frequency' => 'Weekly',
                'schedule_label' => 'Sunday',
                'self_checkin_allowed' => false,
                'status' => 'ACTIVE',
                'description' => 'Weekly Sunday evening Sabha',
                'groups_meta' => [
                    ['group_name' => 'East General Sabha', 'place_name' => 'East Branch', 'coordinator' => 'Kavya Patel', 'target_count' => 112, 'status' => 'ACTIVE', 'remarks' => 'Sunday evening gathering'],
                ],
            ]
        );

        // Schedule Rules
        ScheduleRule::updateOrCreate(
            ['rule_code' => 'SCH-001'],
            [
                'rule_name' => 'Main Centre Weekday Rule',
                'class_session_id' => $morningSession->id,
                'weekday' => 1,
                'start_time' => '07:00:00',
                'end_time' => '09:00:00',
                'grace_minutes' => 15,
                'room_name' => 'Sabha Hall A',
                'effective_from' => '2026-12-01',
                'recurrence_type' => 'Weekly',
                'auto_generate' => true,
                'status' => 'ACTIVE',
                'remarks' => 'Generates Monday morning occurrences',
                'slots_meta' => [
                    ['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '09:00', 'grace_minutes' => 15, 'room_name' => 'Sabha Hall A', 'remarks' => 'Standard morning timing'],
                ],
            ]
        );

        ScheduleRule::updateOrCreate(
            ['rule_code' => 'SCH-002'],
            [
                'rule_name' => 'West Saturday Rule',
                'class_session_id' => $weekendSession->id,
                'weekday' => 6,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
                'grace_minutes' => 10,
                'room_name' => 'West Assembly Hall',
                'effective_from' => '2026-12-01',
                'recurrence_type' => 'Weekly',
                'auto_generate' => true,
                'status' => 'ACTIVE',
                'remarks' => 'Saturday weekend rule',
                'slots_meta' => [
                    ['weekday' => 'Saturday', 'start_time' => '09:00', 'end_time' => '11:00', 'grace_minutes' => 10, 'room_name' => 'West Assembly Hall', 'remarks' => 'Weekend check-in'],
                ],
            ]
        );

        ScheduleRule::updateOrCreate(
            ['rule_code' => 'SCH-003'],
            [
                'rule_name' => 'East Sunday Evening Rule',
                'class_session_id' => $eveningSession->id,
                'weekday' => 7,
                'start_time' => '17:30:00',
                'end_time' => '19:30:00',
                'grace_minutes' => 15,
                'room_name' => 'Satsang Hall',
                'effective_from' => '2026-12-01',
                'recurrence_type' => 'Weekly',
                'auto_generate' => true,
                'status' => 'ACTIVE',
                'remarks' => 'Sunday evening rule',
                'slots_meta' => [
                    ['weekday' => 'Sunday', 'start_time' => '17:30', 'end_time' => '19:30', 'grace_minutes' => 15, 'room_name' => 'Satsang Hall', 'remarks' => 'Evening Sabha'],
                ],
            ]
        );

        // Holidays
        Holiday::updateOrCreate(
            ['holiday_code' => 'HOL-001'],
            [
                'place_id' => null,
                'scope' => 'ORGANIZATION',
                'title' => 'Year-End Samagam Break',
                'holiday_date' => '2026-12-25',
                'skip_sessions' => true,
                'created_by' => $admin->id,
                'remarks' => 'No scheduled attendance sessions across branches',
                'places_meta' => [],
            ]
        );

        Holiday::updateOrCreate(
            ['holiday_code' => 'HOL-002'],
            [
                'place_id' => $westBranch->id,
                'scope' => 'PLACE',
                'title' => 'Local Foundation Day',
                'holiday_date' => '2026-12-19',
                'skip_sessions' => true,
                'created_by' => $riya->id,
                'remarks' => 'West Branch anniversary celebration',
                'places_meta' => [
                    ['place_name' => 'West Branch', 'notify_members' => true, 'remarks' => 'Special event'],
                ],
            ]
        );

        // Session Participants
        SessionParticipant::updateOrCreate(
            ['class_session_id' => $morningSession->id, 'user_id' => $anaya->id],
            ['effective_from' => '2026-12-01', 'status' => 'ACTIVE', 'remarks' => 'Enrolled morning member']
        );
        SessionParticipant::updateOrCreate(
            ['class_session_id' => $weekendSession->id, 'user_id' => $vivaan->id],
            ['effective_from' => '2026-12-01', 'status' => 'ACTIVE', 'remarks' => 'Enrolled weekend member']
        );

        // Generate concrete occurrences for Dec 2026 - Jan 2027
        $generator = app(OccurrenceGeneratorService::class);
        $generator->generateForHorizon(Carbon::parse('2026-12-01'), Carbon::parse('2027-01-15'));

        $todayOcc = $generator->ensureOccurrenceForSessionDate($morningSession, now()->toDateString());
        $weekendOcc = $generator->ensureOccurrenceForSessionDate($weekendSession, now()->subDays(2)->toDateString());

        // Sample Attendance Records & Approval Request
        $manualRec = AttendanceRecord::updateOrCreate(
            ['session_occurrence_id' => $todayOcc->id, 'user_id' => $anaya->id],
            [
                'record_code' => 'ATT-2026-101',
                'marking_source' => 'MANUAL',
                'status' => 'PRESENT',
                'requested_status' => null,
                'approval_status' => 'NOT_REQUIRED',
                'check_in_time' => '07:04:00',
                'marked_at' => now(),
                'clock_in_at' => now(),
                'marked_by' => $aarav->id,
                'remarks' => 'On time',
            ]
        );

        AttendanceStatusHistory::firstOrCreate(
            ['attendance_record_id' => $manualRec->id, 'new_status' => 'PRESENT'],
            [
                'previous_status' => null,
                'previous_approval_status' => null,
                'new_approval_status' => 'NOT_REQUIRED',
                'changed_by' => $aarav->id,
                'reason' => 'Seeded manual attendance',
                'created_at' => now(),
            ]
        );

        $selfRec = AttendanceRecord::updateOrCreate(
            ['session_occurrence_id' => $weekendOcc->id, 'user_id' => $vivaan->id],
            [
                'record_code' => 'ATT-2026-102',
                'marking_source' => 'SELF',
                'status' => null,
                'requested_status' => 'PRESENT',
                'approval_status' => 'PENDING',
                'check_in_time' => '09:05:00',
                'marked_by' => $vivaan->id,
                'remarks' => 'Self check-in awaiting reviewer',
            ]
        );

        $selfReq = AttendanceApprovalRequest::updateOrCreate(
            ['request_code' => 'REQ-2026-011'],
            [
                'attendance_record_id' => $selfRec->id,
                'submitted_by' => $vivaan->id,
                'requested_status' => 'PRESENT',
                'decision' => 'PENDING',
                'member_remark' => 'Attended the full session in Assembly Hall',
            ]
        );
        $selfRec->update([
            'submitted_at' => now()->subDays(2),
            'approval_request_id' => $selfReq->id,
            'clock_in_at' => null,
        ]);
    }
}
