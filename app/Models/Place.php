<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Place extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'place_type',
        'city',
        'state',
        'phone',
        'email',
        'address',
        'timezone',
        'capacity',
        'rooms_meta',
        'status',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'rooms_meta' => 'array',
            'capacity' => 'integer',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PlaceAssignment::class);
    }

    public function classSessions(): HasMany
    {
        return $this->hasMany(ClassSession::class);
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class);
    }

    public function occurrences(): HasMany
    {
        return $this->hasMany(SessionOccurrence::class);
    }
}
