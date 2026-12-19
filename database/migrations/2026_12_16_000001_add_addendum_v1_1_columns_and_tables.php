<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('member_code', 40)->nullable()->unique()->after('user_code');
            $table->string('employee_code', 40)->nullable()->unique()->after('member_code');
            $table->date('joining_date')->nullable()->after('access_type');
            $table->boolean('force_password_change')->default(false)->after('password');
            $table->timestamp('password_changed_at')->nullable()->after('force_password_change');
            $table->foreignId('account_created_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('check_in_time');
            $table->timestamp('approved_at')->nullable()->after('submitted_at');
            $table->timestamp('clock_in_at')->nullable()->after('approved_at');
            $table->timestamp('marked_at')->nullable()->after('clock_in_at');
            $table->unsignedBigInteger('approval_request_id')->nullable()->after('marked_at')->index();
        });

        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('template_key', 80)->unique();
            $table->string('name', 120);
            $table->string('subject');
            $table->longText('body_html');
            $table->longText('body_text')->nullable();
            $table->json('variables_json')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('communication_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40)->default('log'); // smtp | log
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('encryption', 20)->nullable(); // tls | ssl | null
            $table->string('username')->nullable();
            $table->text('encrypted_secret')->nullable();
            $table->string('from_name')->default('BAPS Attendance Management');
            $table->string('from_email')->default('noreply@baps-attendance.org');
            $table->boolean('enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('email_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('recipient_email');
            $table->string('template_key', 80)->nullable();
            $table->string('subject');
            $table->longText('body_rendered');
            $table->json('payload_json')->nullable();
            $table->enum('status', ['QUEUED', 'SENT', 'FAILED'])->default('QUEUED')->index();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->foreignId('related_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('related_occurrence_id')->nullable()->constrained('session_occurrences')->nullOnDelete();
            $table->string('dedup_key', 150)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('reminder_rules', function (Blueprint $table) {
            $table->id();
            $table->enum('channel', ['EMAIL'])->default('EMAIL');
            $table->string('event_type', 60)->default('UPCOMING_SESSION');
            $table->unsignedInteger('lead_minutes'); // e.g., 1440 (24h), 60 (1h)
            $table->foreignId('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_rules');
        Schema::dropIfExists('email_outbox');
        Schema::dropIfExists('communication_settings');
        Schema::dropIfExists('email_templates');

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn(['submitted_at', 'approved_at', 'clock_in_at', 'marked_at', 'approval_request_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['account_created_by']);
            $table->dropColumn(['member_code', 'employee_code', 'joining_date', 'force_password_change', 'password_changed_at', 'account_created_by']);
        });
    }
};
