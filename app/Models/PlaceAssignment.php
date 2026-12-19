<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlaceAssignment extends Model
{
    protected $fillable = [
        'place_id',
        'user_id',
        'assignment_type',
        'can_approve',
        'is_active',
        'started_at',
        'ended_at',
        'assigned_by',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'can_approve' => 'boolean',
            'is_active' => 'boolean',
            'started_at' => 'date',
            'ended_at' => 'date',
        ];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
