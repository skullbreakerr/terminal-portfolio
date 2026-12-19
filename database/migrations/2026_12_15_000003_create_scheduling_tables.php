<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_code', 40)->unique();
            $table->foreignId('place_id')->constrained('places')->restrictOnDelete();
            $table->string('name');
            $table->enum('category', ['Regular', 'Special Event'])->default('Regular');
            $table->unsignedInteger('duration_minutes')->default(120);
            $table->enum('frequency', ['Daily', 'Weekly', 'Weekend'])->default('Weekly');
            $table->string('schedule_label', 100)->nullable();
            $table->boolean('self_checkin_allowed')->default(true);
            $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE')->index();
            $table->json('groups_meta')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement('ALTER TABLE class_sessions ADD CONSTRAINT chk_class_sessions_duration CHECK (duration_minutes > 0)');

        Schema::create('schedule_rules', function (Blueprint $table) {
            $table->id();
            $table->string('rule_code', 40)->unique();
            $table->string('rule_name')->nullable();
            $table->foreignId('class_session_id')->constrained('class_sessions')->restrictOnDelete();
            $table->unsignedTinyInteger('weekday'); // 1=Monday .. 7=Sunday
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedInteger('grace_minutes')->default(15);
            $table->string('room_name', 120)->nullable();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->enum('recurrence_type', ['Weekly', 'Custom'])->default('Weekly');
            $table->boolean('auto_generate')->default(true);
            $table->enum('status', ['ACTIVE', 'PAUSED'])->default('ACTIVE')->index();
            $table->json('slots_meta')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->index(['class_session_id', 'weekday', 'status']);
        });

        DB::statement('ALTER TABLE schedule_rules ADD CONSTRAINT chk_schedule_rules_weekday CHECK (weekday BETWEEN 1 AND 7)');

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->string('holiday_code', 40)->unique();
            $table->foreignId('place_id')->nullable()->constrained('places')->restrictOnDelete();
            $table->enum('scope', ['ORGANIZATION', 'PLACE'])->default('ORGANIZATION');
            $table->string('title');
            $table->date('holiday_date')->index();
            $table->boolean('skip_sessions')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('places_meta')->nullable();
            $table->text('remarks')->nullable();
            $table->timestamps();
        });

        Schema::create('session_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_session_id')->constrained('class_sessions')->restrictOnDelete();
            $table->foreignId('schedule_rule_id')->nullable()->constrained('schedule_rules')->restrictOnDelete();
            $table->foreignId('place_id')->constrained('places')->restrictOnDelete();
            $table->date('session_date')->index();
            $table->time('start_time');
            $table->time('end_time');
            $table->enum('status', ['SCHEDULED', 'COMPLETED', 'CANCELLED'])->default('SCHEDULED')->index();
            $table->boolean('is_holiday_skipped')->default(false);
            $table->timestamps();

            $table->unique(['schedule_rule_id', 'session_date']);
            $table->index(['place_id', 'session_date']);
        });

        Schema::create('session_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_session_id')->constrained('class_sessions')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->enum('status', ['ACTIVE', 'INACTIVE'])->default('ACTIVE');
            $table->text('remarks')->nullable();
            $table->timestamps();

            $table->unique(['class_session_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_participants');
        Schema::dropIfExists('session_occurrences');
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('schedule_rules');
        Schema::dropIfExists('class_sessions');
    }
};
