<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique(); // ADMIN, SUB_ADMIN, EMPLOYEE, MEMBER
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'role_id']);
        });

        Schema::create('user_hierarchy', function (Blueprint $table) {
            $table->id();
            $table->foreignId('child_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('manager_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('child_user_id');
            $table->index('manager_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_hierarchy');
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('roles');
    }
};
