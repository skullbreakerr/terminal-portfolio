<?php

namespace Tests\Feature;

use App\Models\AttendanceApprovalRequest;
use App\Models\AttendanceRecord;
use App\Models\ClassSession;
use App\Models\CommunicationSetting;
use App\Models\EmailOutbox;
use App\Models\Holiday;
use App\Models\Place;
use App\Models\PlaceAssignment;
use App\Models\ReminderRule;
use App\Models\Role;
use App\Models\ScheduleRule;
use App\Models\SessionOccurrence;
use App\Models\SessionParticipant;
use App\Models\User;
use Database\Seeders\CommunicationSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AttendanceSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $subAdmin;
    private User $employee;
    private User $member;
    private Place $placeA;
    private Place $placeB;
    private ClassSession $sessionA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CommunicationSeeder::class);

        $roles = Role::pluck('id', 'name');

        $this->admin = User::create([
            'user_code' => 'T-ADM-1',
            'name' => 'Admin User',
            'email' => 'admin@test.org',
            'password' => Hash::make('Secret@123'),
            'access_type' => 'Staff',
            'self_attendance_allowed' => false,
            'status' => 'ACTIVE',
        ]);
        $this->admin->roles()->sync([$roles['ADMIN']]);

        $this->subAdmin = User::create([
            'user_code' => 'T-SUB-1',
            'name' => 'SubAdmin A',
            'email' => 'subadmin@test.org',
            'password' => Hash::make('Secret@123'),
            'access_type' => 'Staff',
            'self_attendance_allowed' => true,
            'status' => 'ACTIVE',
        ]);
        $this->subAdmin->roles()->sync([$roles['SUB_ADMIN']]);

        $this->employee = User::create([
            'user_code' => 'T-EMP-1',
            'name' => 'Employee A',
            'email' => 'employee@test.org',
            'password' => Hash::make('Secret@123'),
            'access_type' => 'Staff',
            'self_attendance_allowed' => true,
            'status' => 'ACTIVE',
        ]);
        $this->employee->roles()->sync([$roles['EMPLOYEE']]);

        $this->member = User::create([
            'user_code' => 'T-MEM-1',
            'name' => 'Member A',
            'email' => 'member@test.org',
            'password' => Hash::make('Secret@123'),
            'access_type' => 'Member',
            'self_attendance_allowed' => true,
            'status' => 'ACTIVE',
        ]);
        $this->member->roles()->sync([$roles['MEMBER']]);

        $this->placeA = Place::create(['code' => 'P-A', 'name' => 'Place A', 'city' => 'Ahmedabad', 'status' => 'ACTIVE']);
        $this->placeB = Place::create(['code' => 'P-B', 'name' => 'Place B', 'city' => 'Surat', 'status' => 'ACTIVE']);

        PlaceAssignment::create(['place_id' => $this->placeA->id, 'user_id' => $this->subAdmin->id, 'assignment_type' => 'MANAGER', 'can_approve' => true, 'is_active' => true]);
        PlaceAssignment::create(['place_id' => $this->placeA->id, 'user_id' => $this->employee->id, 'assignment_type' => 'EMPLOYEE', 'can_approve' => false, 'is_active' => true]);
        PlaceAssignment::create(['place_id' => $this->placeA->id, 'user_id' => $this->member->id, 'assignment_type' => 'MEMBER', 'can_approve' => false, 'is_active' => true]);

        $this->sessionA = ClassSession::create([
            'session_code' => 'SES-A',
            'place_id' => $this->placeA->id,
            'name' => 'Morning Test Session',
            'category' => 'Regular',
            'duration_minutes' => 120,
            'frequency' => 'Daily',
            'self_checkin_allowed' => true,
            'status' => 'ACTIVE',
        ]);

        SessionParticipant::create([
            'class_session_id' => $this->sessionA->id,
            'user_id' => $this->member->id,
            'effective_from' => '2026-12-01',
            'status' => 'ACTIVE',
        ]);
    }

    public function test_auth_login_me_and_logout_lifecycle(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);

        $login = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'admin@test.org',
            'password' => 'Secret@123',
        ])->assertStatus(200);

        $token = $login->json('data.token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('data.role', 'ADMIN');

        $this->withToken($token)->postJson('/api/v1/auth/logout')
            ->assertStatus(200);
    }

    public function test_rbac_blocks_cross_place_access_and_privilege_escalation(): void
    {
        // Sub-admin cannot assign ADMIN role
        $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson('/api/v1/users', [
                'name' => 'Escalated User',
                'email' => 'escalated@test.org',
                'role' => 'ADMIN',
            ])->assertStatus(403);

        // Sub-admin cannot update Place B (unassigned)
        $this->actingAs($this->subAdmin, 'sanctum')
            ->putJson("/api/v1/places/{$this->placeB->id}", [
                'name' => 'Place B Hacked',
                'city' => 'Surat',
            ])->assertStatus(403);

        // Employee cannot view audit logs
        $this->actingAs($this->employee, 'sanctum')
            ->getJson('/api/v1/audit-logs')
            ->assertStatus(403);
    }

    public function test_hierarchy_prevents_self_parenting_and_cycles(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/users/{$this->employee->id}/manager", [
                'manager_id' => $this->subAdmin->id,
            ])->assertStatus(200);

        // Assigning employee as manager of subAdmin creates cycle -> 422
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/users/{$this->subAdmin->id}/manager", [
                'manager_id' => $this->employee->id,
            ])->assertStatus(422);
    }

    public function test_occurrence_generation_skips_holidays_and_prevents_duplicates(): void
    {
        $monday = now()->startOfWeek(); // Monday

        ScheduleRule::create([
            'rule_code' => 'R-MON',
            'rule_name' => 'Monday Rule',
            'class_session_id' => $this->sessionA->id,
            'weekday' => 1,
            'start_time' => '07:00:00',
            'end_time' => '09:00:00',
            'effective_from' => $monday->toDateString(),
            'auto_generate' => true,
            'status' => 'ACTIVE',
        ]);

        // Holiday on next Monday
        $nextMonday = $monday->copy()->addWeek();
        Holiday::create([
            'holiday_code' => 'H-1',
            'place_id' => null,
            'scope' => 'ORGANIZATION',
            'title' => 'Org Holiday',
            'holiday_date' => $nextMonday->toDateString(),
            'skip_sessions' => true,
        ]);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/session-occurrences/generate', [
                'from_date' => $monday->toDateString(),
                'to_date' => $nextMonday->toDateString(),
            ])->assertStatus(200);

        $this->assertEquals(1, $res->json('data.created_count'));
        $this->assertEquals(1, $res->json('data.skipped_holidays'));

        // Re-running generation must not duplicate
        $res2 = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/session-occurrences/generate', [
                'from_date' => $monday->toDateString(),
                'to_date' => $nextMonday->toDateString(),
            ])->assertStatus(200);

        $this->assertEquals(0, $res2->json('data.created_count'));
    }

    public function test_manual_marking_self_submit_and_approval_state_machine(): void
    {
        $nowIst = now('Asia/Kolkata');
        $occurrence = SessionOccurrence::create([
            'class_session_id' => $this->sessionA->id,
            'place_id' => $this->placeA->id,
            'session_date' => $nowIst->toDateString(),
            'start_time' => $nowIst->copy()->subMinutes(5)->format('H:i:s'),
            'end_time' => $nowIst->copy()->addHours(1)->format('H:i:s'),
            'status' => 'SCHEDULED',
        ]);

        // Member self-submits
        $submitRes = $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/attendance/self-submit', [
                'session_occurrence_id' => $occurrence->id,
                'requested_status' => 'PRESENT',
                'remark' => 'Present in hall',
            ])->assertStatus(201);

        $approvalId = $submitRes->json('data.id');
        $record = AttendanceRecord::where('session_occurrence_id', $occurrence->id)
            ->where('user_id', $this->member->id)
            ->firstOrFail();

        $this->assertNull($record->status);
        $this->assertEquals('PENDING', $record->approval_status);

        // Employee without can_approve cannot approve -> 403
        $this->actingAs($this->employee, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/approve")
            ->assertStatus(403);

        // Member cannot approve own submission -> 403
        $this->actingAs($this->member, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/approve")
            ->assertStatus(403);

        // Sub-admin in Place A approves -> atomically sets status = PRESENT
        $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/approve", [
                'reviewer_notes' => 'Verified',
            ])->assertStatus(200)
            ->assertJsonPath('data.decision', 'APPROVED');

        $record->refresh();
        $this->assertEquals('PRESENT', $record->status);
        $this->assertEquals('APPROVED', $record->approval_status);
        $this->assertDatabaseHas('attendance_status_history', [
            'attendance_record_id' => $record->id,
            'new_status' => 'PRESENT',
            'new_approval_status' => 'APPROVED',
        ]);
    }

    public function test_member_strict_dashboard_boundary_and_clock_in_workflow(): void
    {
        // Member must receive 403 on all non-member management/reporting endpoints
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/users')->assertStatus(403);
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/places')->assertStatus(403);
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/reports/members/monthly')->assertStatus(403);
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/attendance/approvals')->assertStatus(403);
        $this->actingAs($this->member, 'sanctum')->getJson('/api/v1/admin/communication/settings')->assertStatus(403);

        $activeOcc = SessionOccurrence::create([
            'class_session_id' => $this->sessionA->id,
            'place_id' => $this->placeA->id,
            'session_date' => now('Asia/Kolkata')->toDateString(),
            'start_time' => now('Asia/Kolkata')->subMinutes(5)->format('H:i:s'),
            'end_time' => now('Asia/Kolkata')->addHours(1)->format('H:i:s'),
            'status' => 'SCHEDULED',
        ]);

        // Outside 15-min grace window (tomorrow) -> blocked 422
        $futureOcc = SessionOccurrence::create([
            'class_session_id' => $this->sessionA->id,
            'place_id' => $this->placeA->id,
            'session_date' => now('Asia/Kolkata')->addDay()->toDateString(),
            'start_time' => '07:00:00',
            'end_time' => '09:00:00',
            'status' => 'SCHEDULED',
        ]);

        $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/v1/member/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.current_session.id', $activeOcc->id)
            ->assertJsonPath('data.current_session.can_clock_in', true);

        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/member/clock-in', ['occurrence_id' => $futureOcc->id])
            ->assertStatus(422);

        $clockInRes = $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/member/clock-in', [
                'occurrence_id' => $activeOcc->id,
                'remark' => 'Checked in at Sabhamandap',
            ])->assertStatus(201);

        $approvalId = $clockInRes->json('data.id');
        $record = AttendanceRecord::where('session_occurrence_id', $activeOcc->id)
            ->where('user_id', $this->member->id)
            ->firstOrFail();

        $this->assertNotNull($record->submitted_at);
        $this->assertNull($record->approved_at);
        $this->assertNull($record->clock_in_at);
        $this->assertNull($record->status);

        // Duplicate tap while pending -> 409 Conflict
        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/member/clock-in', ['occurrence_id' => $activeOcc->id])
            ->assertStatus(409);

        // Rejection requires mandatory reason -> 422
        $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/reject", [])
            ->assertStatus(422);

        // Reject with reason -> clock_in_at remains NULL, resubmission stays disabled (409)
        $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/reject", [
                'reviewer_notes' => 'Member was not present in hall',
            ])->assertStatus(200)
            ->assertJsonPath('data.decision', 'REJECTED');

        $record->refresh();
        $this->assertNull($record->approved_at);
        $this->assertNull($record->clock_in_at);

        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/member/clock-in', ['occurrence_id' => $activeOcc->id])
            ->assertStatus(409);
    }

    public function test_approval_sets_clock_in_at_equal_to_approved_at_and_queues_email(): void
    {
        $occurrence = SessionOccurrence::create([
            'class_session_id' => $this->sessionA->id,
            'place_id' => $this->placeA->id,
            'session_date' => now('Asia/Kolkata')->toDateString(),
            'start_time' => now('Asia/Kolkata')->subMinutes(10)->format('H:i:s'),
            'end_time' => now('Asia/Kolkata')->addHours(1)->format('H:i:s'),
            'status' => 'SCHEDULED',
        ]);

        $res = $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/member/clock-in', ['occurrence_id' => $occurrence->id])
            ->assertStatus(201);

        $approvalId = $res->json('data.id');

        $approveRes = $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson("/api/v1/attendance/approvals/{$approvalId}/approve", [
                'reviewer_notes' => 'Confirmed at gate',
            ])->assertStatus(200);

        $record = AttendanceRecord::where('session_occurrence_id', $occurrence->id)
            ->where('user_id', $this->member->id)
            ->firstOrFail();

        $this->assertNotNull($record->approved_at);
        $this->assertNotNull($record->clock_in_at);
        $this->assertEquals($record->approved_at->toIso8601String(), $record->clock_in_at->toIso8601String());
        $this->assertEquals($approveRes->json('data.approved_at'), $approveRes->json('data.clock_in_at'));

        // Verify Member profile endpoint (`GET /users/{id}`) resolves `approvalRequest` relation without error
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/users/{$this->member->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->member->id);

        $this->assertDatabaseHas('email_outbox', [
            'recipient_email' => $this->member->email,
            'template_key' => 'approval_outcome',
            'status' => 'SENT',
        ]);
    }

    public function test_monthly_member_report_calculations_and_exports_audit_logged(): void
    {
        $month = now('Asia/Kolkata')->format('Y-m');
        $d1 = now('Asia/Kolkata')->startOfMonth()->toDateString();
        $d2 = now('Asia/Kolkata')->startOfMonth()->addDays(1)->toDateString();
        $d3 = now('Asia/Kolkata')->startOfMonth()->addDays(2)->toDateString();
        $d4 = now('Asia/Kolkata')->startOfMonth()->addDays(3)->toDateString();

        $occ1 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $d1, 'start_time' => '07:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occ2 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $d2, 'start_time' => '07:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occ3 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $d3, 'start_time' => '07:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occ4 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $d4, 'start_time' => '07:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);

        AttendanceRecord::create(['record_code' => 'R-1', 'session_occurrence_id' => $occ1->id, 'user_id' => $this->member->id, 'marking_source' => 'MANUAL', 'status' => 'PRESENT', 'approval_status' => 'NOT_REQUIRED']);
        AttendanceRecord::create(['record_code' => 'R-2', 'session_occurrence_id' => $occ2->id, 'user_id' => $this->member->id, 'marking_source' => 'MANUAL', 'status' => 'LATE', 'approval_status' => 'NOT_REQUIRED']);
        AttendanceRecord::create(['record_code' => 'R-3', 'session_occurrence_id' => $occ3->id, 'user_id' => $this->member->id, 'marking_source' => 'MANUAL', 'status' => 'ABSENT', 'approval_status' => 'NOT_REQUIRED']);
        // $occ4 intentionally unmarked -> stays NOT MARKED

        $res = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/members/monthly?month={$month}&place_id={$this->placeA->id}")
            ->assertStatus(200);

        $summary = collect($res->json('data.member_summaries'))->firstWhere('member_id', $this->member->id);
        $this->assertNotNull($summary);
        $this->assertEquals(4, $summary['total_scheduled']);
        $this->assertEquals(1, $summary['present_count']);
        $this->assertEquals(1, $summary['late_count']);
        $this->assertEquals(2, $summary['attended_count']);
        $this->assertEquals(1, $summary['absent_count']);
        $this->assertEquals(1, $summary['not_marked_count']);
        $this->assertEquals('50%', $summary['attendance_percentage']);

        // CSV Export
        $this->actingAs($this->admin, 'sanctum')
            ->get("/api/v1/reports/members/monthly/export?month={$month}&format=csv")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        // XLSX Export (Pure PHP STORE ZIP starts with 'PK')
        $xlsxRes = $this->actingAs($this->admin, 'sanctum')
            ->get("/api/v1/reports/members/monthly/export?month={$month}&format=xlsx")
            ->assertStatus(200);
        $this->assertStringStartsWith('PK', $xlsxRes->getContent());

        $this->assertDatabaseHas('audit_logs', ['action' => 'MONTHLY_REPORT_EXPORTED']);
    }

    public function test_admin_password_reset_token_lifecycle_without_plaintext_leaks(): void
    {
        // Sub-admin blocked from admin password-reset endpoint -> 403
        $this->actingAs($this->subAdmin, 'sanctum')
            ->postJson("/api/v1/users/{$this->member->id}/password-reset", ['mode' => 'reset_link'])
            ->assertStatus(403);

        // Admin issues single-use reset link
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/users/{$this->member->id}/password-reset", [
                'mode' => 'reset_link',
                'revoke_sessions' => true,
            ])->assertStatus(200);

        $tokenRow = DB::table('password_reset_tokens')->where('email', $this->member->email)->first();
        $this->assertNotNull($tokenRow);

        $outbox = EmailOutbox::where('recipient_email', $this->member->email)
            ->where('template_key', 'password_reset')
            ->latest('id')
            ->firstOrFail();

        // Outbox metadata payload_json must mask reset_url and tokens
        $this->assertArrayNotHasKey('reset_url', $outbox->payload_json ?? []);
        $this->assertArrayNotHasKey('token', $outbox->payload_json ?? []);

        // Set temporary password & enforce force_password_change
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/users/{$this->member->id}/password-reset", [
                'mode' => 'temporary_password',
                'temporary_password' => 'TempPass@2026',
            ])->assertStatus(200)
            ->assertJsonPath('data.force_password_change', true);

        $this->member->refresh();
        $this->assertTrue($this->member->force_password_change);

        // Member changes forced password via /auth/change-password
        $this->actingAs($this->member, 'sanctum')
            ->postJson('/api/v1/auth/change-password', [
                'password' => 'NewMemberPass@2026',
                'password_confirmation' => 'NewMemberPass@2026',
            ])->assertStatus(200)
            ->assertJsonPath('data.force_password_change', false);
    }

    public function test_admin_only_communication_center_and_employee_boundaries(): void
    {
        // Non-admins blocked from communication endpoints -> 403
        $this->actingAs($this->subAdmin, 'sanctum')->getJson('/api/v1/admin/communication/settings')->assertStatus(403);
        $this->actingAs($this->employee, 'sanctum')->getJson('/api/v1/admin/communication/logs')->assertStatus(403);

        // Employee blocked from master/scheduling mutations -> 403
        $this->actingAs($this->employee, 'sanctum')
            ->postJson('/api/v1/places', ['name' => 'Unauthorized', 'city' => 'Surat'])
            ->assertStatus(403);

        $this->actingAs($this->employee, 'sanctum')
            ->postJson('/api/v1/class-sessions', ['name' => 'No', 'place_id' => $this->placeA->id, 'duration_minutes' => 60])
            ->assertStatus(403);

        // Admin updates simplified sender email + password (auto-detects Gmail SMTP settings) and hides secret
        $saveRes = $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/v1/admin/communication/settings', [
                'from_email' => 'coordinator@gmail.com',
                'secret' => 'SuperSecretSmtpPass',
                'from_name' => 'BAPS AMS',
                'enabled' => true,
            ])->assertStatus(200)
            ->assertJsonPath('data.provider', 'smtp')
            ->assertJsonPath('data.host', 'smtp.gmail.com')
            ->assertJsonPath('data.port', 587)
            ->assertJsonPath('data.has_secret', true)
            ->assertJsonPath('data.secret_masked', '********');

        $this->assertArrayNotHasKey('encrypted_secret', $saveRes->json('data'));
        $setting = CommunicationSetting::firstOrFail();
        $this->assertNotEquals('SuperSecretSmtpPass', $setting->encrypted_secret);

        // Admin triggers session reminders for upcoming occurrence within 24h -> deduplicated on second call
        SessionOccurrence::create([
            'class_session_id' => $this->sessionA->id,
            'place_id' => $this->placeA->id,
            'session_date' => now('Asia/Kolkata')->addHours(2)->toDateString(),
            'start_time' => now('Asia/Kolkata')->addHours(2)->format('H:i:s'),
            'end_time' => now('Asia/Kolkata')->addHours(3)->format('H:i:s'),
            'status' => 'SCHEDULED',
        ]);

        ReminderRule::where('lead_minutes', 1440)->update(['enabled' => true]);

        $r1 = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/communication/send-reminders')
            ->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $r1->json('data.queued'));

        $r2 = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/communication/send-reminders')
            ->assertStatus(200);
        $this->assertEquals(0, $r2->json('data.queued'));
    }

    public function test_role_wise_dashboard_analytics_and_attendance_records_only_for_employee_and_member(): void
    {
        // Admin and Sub-admin get management dashboard
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/reports/attendance/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.mode', 'management');

        $this->actingAs($this->subAdmin, 'sanctum')
            ->getJson('/api/v1/reports/attendance/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.mode', 'management');

        // Employee and Member are blocked (403) from all restricted modules
        foreach ([$this->employee, $this->member] as $limitedUser) {
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/users')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/places')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/class-sessions')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/schedule-rules')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/holidays')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/attendance/mark-participants')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/attendance/approvals')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/reports/attendance/daily')->assertStatus(403);
            $this->actingAs($limitedUser, 'sanctum')->getJson('/api/v1/reports/members/monthly')->assertStatus(403);
        }

        // Create 4 evaluated occurrences + 1 missed occurrence for $this->member:
        // 1 Early (25%), 1 On-Time (25%), 2 Late (50%) = 4 attended + 1 ABSENT missed
        $baseDay = now('Asia/Kolkata')->subDays(6);
        $occEarly = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $baseDay->copy()->toDateString(), 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occOnTime = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $baseDay->copy()->addDay()->toDateString(), 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occLate1 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $baseDay->copy()->addDays(2)->toDateString(), 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occLate2 = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $baseDay->copy()->addDays(3)->toDateString(), 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);
        $occMissed = SessionOccurrence::create(['class_session_id' => $this->sessionA->id, 'place_id' => $this->placeA->id, 'session_date' => $baseDay->copy()->addDays(4)->toDateString(), 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'SCHEDULED']);

        AttendanceRecord::create(['record_code' => 'P-E1', 'session_occurrence_id' => $occEarly->id, 'user_id' => $this->member->id, 'marking_source' => 'SELF', 'status' => 'PRESENT', 'approval_status' => 'APPROVED', 'check_in_time' => '07:45:00']);
        AttendanceRecord::create(['record_code' => 'P-O1', 'session_occurrence_id' => $occOnTime->id, 'user_id' => $this->member->id, 'marking_source' => 'SELF', 'status' => 'PRESENT', 'approval_status' => 'APPROVED', 'check_in_time' => '08:01:00']);
        AttendanceRecord::create(['record_code' => 'P-L1', 'session_occurrence_id' => $occLate1->id, 'user_id' => $this->member->id, 'marking_source' => 'SELF', 'status' => 'LATE', 'approval_status' => 'APPROVED', 'check_in_time' => '08:15:00']);
        AttendanceRecord::create(['record_code' => 'P-L2', 'session_occurrence_id' => $occLate2->id, 'user_id' => $this->member->id, 'marking_source' => 'SELF', 'status' => 'PRESENT', 'approval_status' => 'APPROVED', 'check_in_time' => '08:12:00']);
        AttendanceRecord::create(['record_code' => 'P-M1', 'session_occurrence_id' => $occMissed->id, 'user_id' => $this->member->id, 'marking_source' => 'MANUAL', 'status' => 'ABSENT', 'approval_status' => 'NOT_REQUIRED']);

        // Other user's record must NEVER leak into $this->member's or $this->employee's /attendance listing
        AttendanceRecord::create(['record_code' => 'E-O1', 'session_occurrence_id' => $occEarly->id, 'user_id' => $this->employee->id, 'marking_source' => 'MANUAL', 'status' => 'PRESENT', 'approval_status' => 'NOT_REQUIRED', 'check_in_time' => '08:00:00']);

        $memberDash = $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/v1/reports/attendance/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.mode', 'personal')
            ->assertJsonPath('data.summary.sessions_attended', 4)
            ->assertJsonPath('data.summary.sessions_missed', 1)
            ->assertJsonPath('data.clock_in_ratios.total_clocked_sessions', 4);

        $this->assertEquals(25.0, (float) $memberDash->json('data.clock_in_ratios.early_percentage'));
        $this->assertEquals(25.0, (float) $memberDash->json('data.clock_in_ratios.on_time_percentage'));
        $this->assertEquals(50.0, (float) $memberDash->json('data.clock_in_ratios.late_percentage'));

        // Employee personal dashboard works too
        $this->actingAs($this->employee, 'sanctum')
            ->getJson('/api/v1/reports/attendance/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.mode', 'personal')
            ->assertJsonPath('data.summary.sessions_attended', 1);

        // Employee and Member can access /attendance and strictly see only their own records
        $empRecords = $this->actingAs($this->employee, 'sanctum')
            ->getJson('/api/v1/attendance')
            ->assertStatus(200);
        $this->assertCount(1, $empRecords->json('data'));
        $this->assertEquals('E-O1', $empRecords->json('data.0.id_syntax'));

        $memRecords = $this->actingAs($this->member, 'sanctum')
            ->getJson('/api/v1/attendance')
            ->assertStatus(200);
        $this->assertCount(5, $memRecords->json('data'));
    }
}
