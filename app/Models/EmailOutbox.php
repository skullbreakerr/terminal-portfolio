<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailOutbox extends Model
{
    protected $table = 'email_outbox';

    protected $fillable = [
        'recipient_email',
        'template_key',
        'subject',
        'body_rendered',
        'payload_json',
        'status',
        'scheduled_at',
        'sent_at',
        'attempts',
        'last_error',
        'provider_message_id',
        'related_user_id',
        'related_occurrence_id',
        'dedup_key',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payload_json' => 'array',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function relatedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'related_user_id');
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(SessionOccurrence::class, 'related_occurrence_id');
    }
}
