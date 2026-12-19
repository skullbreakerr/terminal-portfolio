<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->string('record_code', 40)->unique();
            $table->foreignId('session_occurrence_id')->constrained('session_occurrences')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->enum('marking_source', ['MANUAL', 'SELF'])->default('MANUAL');
            $table->enum('status', ['PRESENT', 'ABSENT', 'LATE', 'LEAVE'])->nullable()->index();
            $table->enum('requested_status', ['PRESENT', 'ABSENT', 'LATE', 'LEAVE'])->nullable();
            $table->enum('approval_status', ['NOT_REQUIRED', 'PENDING', 'APPROVED', 'REJECTED'])->default('NOT_REQUIRED')->index();
            $table->time('check_in_time')->nullable();
            $table->foreignId('marked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->unique(['session_occurrence_id', 'user_id']);
        });

        Schema::create('attendance_approval_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_code', 40)->unique();
            $table->foreignId('attendance_record_id')->constrained('attendance_records')->restrictOnDelete();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->enum('requested_status', ['PRESENT', 'ABSENT', 'LATE', 'LEAVE']);
            $table->enum('decision', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING')->index();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('member_remark')->nullable();
            $table->text('reviewer_notes')->nullable();
            $table->timestamps();

            $table->index(['attendance_record_id', 'decision']);
        });

        Schema::create('attendance_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_record_id')->constrained('attendance_records')->restrictOnDelete();
            $table->string('previous_status', 20)->nullable();
            $table->string('new_status', 20)->nullable();
            $table->string('previous_approval_status', 20)->nullable();
            $table->string('new_approval_status', 20)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80)->index();
            $table->string('entity_type', 80)->index();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('attendance_status_history');
        Schema::dropIfExists('attendance_approval_requests');
        Schema::dropIfExists('attendance_records');
    }
};
