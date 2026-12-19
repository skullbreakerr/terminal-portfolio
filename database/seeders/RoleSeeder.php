<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'ADMIN', 'description' => 'Full configuration and organization-wide management'],
            ['name' => 'SUB_ADMIN', 'description' => 'Manage assigned places, users, schedules, and approvals'],
            ['name' => 'EMPLOYEE', 'description' => 'Mark attendance and view operational records for assigned sessions'],
            ['name' => 'MEMBER', 'description' => 'View own schedule/attendance and submit self-attendance requests'],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(['name' => $role['name']], $role);
        }
    }
}
