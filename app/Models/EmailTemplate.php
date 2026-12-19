<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailTemplate extends Model
{
    protected $fillable = [
        'template_key',
        'name',
        'subject',
        'body_html',
        'body_text',
        'variables_json',
        'active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'variables_json' => 'array',
            'active' => 'boolean',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
