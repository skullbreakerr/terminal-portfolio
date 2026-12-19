<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReminderRule extends Model
{
    protected $fillable = [
        'channel',
        'event_type',
        'lead_minutes',
        'place_id',
        'enabled',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'lead_minutes' => 'integer',
            'enabled' => 'boolean',
        ];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}
