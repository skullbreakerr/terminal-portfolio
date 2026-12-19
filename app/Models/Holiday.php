<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Holiday extends Model
{
    protected $fillable = [
        'holiday_code',
        'place_id',
        'scope',
        'title',
        'holiday_date',
        'skip_sessions',
        'created_by',
        'places_meta',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'holiday_date' => 'date',
            'skip_sessions' => 'boolean',
            'places_meta' => 'array',
        ];
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
