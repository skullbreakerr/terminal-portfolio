<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SessionOccurrence extends Model
{
    protected $fillable = [
        'class_session_id',
        'schedule_rule_id',
        'place_id',
        'session_date',
        'start_time',
        'end_time',
        'status',
        'is_holiday_skipped',
    ];

    protected function casts(): array
    {
        return [
            'session_date' => 'date',
            'is_holiday_skipped' => 'boolean',
        ];
    }

    public function classSession(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class);
    }

    public function scheduleRule(): BelongsTo
    {
        return $this->belongsTo(ScheduleRule::class);
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }
}
