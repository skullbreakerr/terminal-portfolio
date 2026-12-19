<?php

use App\Http\Controllers\Api\V1\ApprovalController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClassSessionController;
use App\Http\Controllers\Api\V1\CommunicationController;
use App\Http\Controllers\Api\V1\HolidayController;
use App\Http\Controllers\Api\V1\MemberDashboardController;
use App\Http\Controllers\Api\V1\PlaceController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

// Public Authentication Routes (throttled)
Route::prefix('auth')->middleware('throttle:login')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);
});

// Authenticated Routes (All roles: Role-wise Dashboard, Self Clock-In, and Own Attendance Records)
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);
    });

    // Role-wise Dashboard (Admin/Sub-Admin: Org/Place overview; Employee/Member: Personal session & clock-in analytics)
    Route::get('/reports/attendance/dashboard', [ReportController::class, 'dashboard']);

    // Attendance Records (Admin/Sub-Admin: Scoped records; Employee/Member: Strictly own records only)
    Route::get('/attendance', [AttendanceController::class, 'index']);

    // Self Clock-In & Member/Employee self-service endpoints
    Route::prefix('member')->group(function () {
        Route::get('/dashboard', [MemberDashboardController::class, 'dashboard']);
        Route::post('/clock-in', [MemberDashboardController::class, 'clockIn']);
    });
    Route::post('/attendance/self-submit', [AttendanceController::class, 'selfSubmit']);

    // Restricted Management Modules (ADMIN & SUB_ADMIN ONLY; EMPLOYEE & MEMBER receive 403)
    Route::middleware('admin.subadmin')->group(function () {
        // Users, Roles, Hierarchy & Security Actions
        Route::get('/roles', [UserController::class, 'roles']);
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::put('/users/{user}/manager', [UserController::class, 'updateManager']);
        Route::post('/users/{user}/password-reset', [UserController::class, 'initiatePasswordReset']);
        Route::post('/users/{user}/activation-email', [UserController::class, 'sendActivationEmail']);

        // Places & Assignments
        Route::get('/places', [PlaceController::class, 'index']);
        Route::post('/places', [PlaceController::class, 'store']);
        Route::get('/places/{place}', [PlaceController::class, 'show']);
        Route::put('/places/{place}', [PlaceController::class, 'update']);
        Route::delete('/places/{place}', [PlaceController::class, 'destroy']);
        Route::post('/places/{place}/assignments', [PlaceController::class, 'assignUser']);

        // Class Sessions & Participants
        Route::get('/class-sessions', [ClassSessionController::class, 'index']);
        Route::post('/class-sessions', [ClassSessionController::class, 'store']);
        Route::put('/class-sessions/{classSession}', [ClassSessionController::class, 'update']);
        Route::delete('/class-sessions/{classSession}', [ClassSessionController::class, 'destroy']);
        Route::post('/class-sessions/{classSession}/schedule-rules', [ClassSessionController::class, 'storeScheduleRule']);
        Route::post('/class-sessions/{classSession}/participants', [ClassSessionController::class, 'assignParticipants']);

        // Schedule Rules & Session Occurrences
        Route::get('/schedule-rules', [ScheduleController::class, 'index']);
        Route::post('/schedule-rules', [ScheduleController::class, 'store']);
        Route::put('/schedule-rules/{scheduleRule}', [ScheduleController::class, 'update']);
        Route::delete('/schedule-rules/{scheduleRule}', [ScheduleController::class, 'destroy']);
        Route::get('/session-occurrences', [ScheduleController::class, 'occurrences']);
        Route::post('/session-occurrences/generate', [ScheduleController::class, 'generateOccurrences']);

        // Holidays
        Route::get('/holidays', [HolidayController::class, 'index']);
        Route::post('/holidays', [HolidayController::class, 'store']);
        Route::put('/holidays/{holiday}', [HolidayController::class, 'update']);
        Route::delete('/holidays/{holiday}', [HolidayController::class, 'destroy']);

        // Manual Attendance Marking, Editing & Approvals
        Route::get('/attendance/mark-participants', [AttendanceController::class, 'markParticipants']);
        Route::post('/attendance/manual', [AttendanceController::class, 'storeManual']);
        Route::put('/attendance/{attendanceRecord}', [AttendanceController::class, 'update']);

        Route::get('/attendance/approvals', [ApprovalController::class, 'index']);
        Route::get('/attendance/approvals/pending', [ApprovalController::class, 'pending']);
        Route::get('/admin/approvals', [ApprovalController::class, 'adminIndex']);
        Route::get('/sub-admin/approvals', [ApprovalController::class, 'subAdminIndex']);
        Route::post('/attendance/approvals/{approvalRequest}/approve', [ApprovalController::class, 'approve']);
        Route::post('/attendance/approvals/{approvalRequest}/reject', [ApprovalController::class, 'reject']);

        // Reports & Exports
        Route::get('/reports/attendance/daily', [ReportController::class, 'daily']);
        Route::get('/reports/attendance/monthly', [ReportController::class, 'monthly']);
        Route::get('/reports/members/monthly', [ReportController::class, 'membersMonthly']);
        Route::get('/reports/members/monthly/export', [ReportController::class, 'exportMembersMonthly']);
        Route::get('/reports/members/{user}/monthly', [ReportController::class, 'memberMonthlyDetail']);

        // Audit Logs
        Route::get('/audit-logs', [AuditLogController::class, 'index']);

        // Admin-Only Communication Center
        Route::prefix('admin/communication')->group(function () {
            Route::get('/settings', [CommunicationController::class, 'getSettings']);
            Route::put('/settings', [CommunicationController::class, 'updateSettings']);
            Route::get('/templates', [CommunicationController::class, 'templates']);
            Route::put('/templates/{template}', [CommunicationController::class, 'updateTemplate']);
            Route::post('/test-email', [CommunicationController::class, 'testEmail']);
            Route::get('/logs', [CommunicationController::class, 'logs']);
            Route::get('/reminder-rules', [CommunicationController::class, 'reminderRules']);
            Route::put('/reminder-rules', [CommunicationController::class, 'upsertReminderRule']);
            Route::post('/send-reminders', [CommunicationController::class, 'sendReminders']);
        });
    });
});
