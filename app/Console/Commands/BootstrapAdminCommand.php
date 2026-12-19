<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class BootstrapAdminCommand extends Command
{
    protected $signature = 'app:bootstrap-admin {--email=} {--name=Dhruv Patel} {--password=}';

    protected $description = 'Securely create or update the initial organization ADMIN user';

    public function handle(): int
    {
        $email = $this->option('email') ?: env('BOOTSTRAP_ADMIN_EMAIL', 'dhruv@baps-attendance.org');
        $name = $this->option('name') ?: 'Dhruv Patel';
        $password = $this->option('password') ?: env('BOOTSTRAP_ADMIN_PASSWORD');

        if (! $password) {
            $password = Str::password(14);
            $this->warn("No password provided; generated secure password: {$password}");
        }

        $adminRole = Role::firstOrCreate(
            ['name' => 'ADMIN'],
            ['description' => 'Full organization administrator']
        );

        $user = DB::transaction(function () use ($email, $name, $password, $adminRole) {
            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'user_code' => 'USR-2026-001',
                    'name' => $name,
                    'phone' => '+91 98765 43210',
                    'password' => Hash::make($password),
                    'access_type' => 'Staff',
                    'self_attendance_allowed' => false,
                    'status' => 'ACTIVE',
                    'address' => 'Shahibaug Road, Ahmedabad',
                    'remarks' => 'Bootstrapped organization administrator',
                ]
            );

            $user->roles()->sync([$adminRole->id => ['assigned_by' => $user->id]]);
            AuditService::log($user, 'ADMIN_BOOTSTRAPPED', 'User', $user->id, ['email' => $email]);

            return $user;
        });

        $this->info("ADMIN user ready: {$user->name} <{$user->email}> (ID: {$user->id})");

        return self::SUCCESS;
    }
}
