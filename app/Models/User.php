<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'user_code',
        'member_code',
        'employee_code',
        'name',
        'email',
        'phone',
        'password',
        'force_password_change',
        'password_changed_at',
        'access_type',
        'joining_date',
        'self_attendance_allowed',
        'status',
        'address',
        'remarks',
        'account_created_by',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'force_password_change' => 'boolean',
            'password_changed_at' => 'datetime',
            'joining_date' => 'date',
            'self_attendance_allowed' => 'boolean',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    public function hierarchyParent(): HasOne
    {
        return $this->hasOne(UserHierarchy::class, 'child_user_id');
    }

    public function hierarchyChildren(): HasMany
    {
        return $this->hasMany(UserHierarchy::class, 'manager_user_id');
    }

    public function placeAssignments(): HasMany
    {
        return $this->hasMany(PlaceAssignment::class);
    }

    public function sessionParticipants(): HasMany
    {
        return $this->hasMany(SessionParticipant::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function primaryRole(): string
    {
        return $this->roles->first()?->name ?? 'MEMBER';
    }

    public function hasRole(string ...$roleNames): bool
    {
        $names = $this->roles->pluck('name')->all();
        foreach ($roleNames as $role) {
            if (in_array($role, $names, true)) {
                return true;
            }
        }
        return false;
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('ADMIN');
    }

    public function activePlaceIds(): array
    {
        return $this->placeAssignments()
            ->where('is_active', true)
            ->pluck('place_id')
            ->all();
    }

    public function canApproveInPlace(int $placeId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if ($this->hasRole('SUB_ADMIN')) {
            return $this->placeAssignments()
                ->where('place_id', $placeId)
                ->where('is_active', true)
                ->exists();
        }
        if ($this->hasRole('EMPLOYEE')) {
            return $this->placeAssignments()
                ->where('place_id', $placeId)
                ->where('is_active', true)
                ->where('can_approve', true)
                ->exists();
        }
        return false;
    }
}
