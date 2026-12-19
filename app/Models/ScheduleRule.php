<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScheduleRule extends Model
{
    protected $fillable = [
        'rule_code',
        'rule_name',
        'class_session_id',
        'weekday',
        'start_time',
        'end_time',
        'grace_minutes',
        'room_name',
        'effective_from',
        'effective_until',
        'recurrence_type',
        'auto_generate',
        'status',
        'slots_meta',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'grace_minutes' => 'integer',
            'effective_from' => 'date',
            'effective_until' => 'date',
            'auto_generate' => 'boolean',
            'slots_meta' => 'array',
        ];
    }

    public function classSession(): BelongsTo
    {
        return $this->belongsTo(ClassSession::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(SessionOccurrence::class);
    }
}
