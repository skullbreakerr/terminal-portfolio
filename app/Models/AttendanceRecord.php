<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AttendanceRecord extends Model
{
    protected $fillable = [
        'record_code',
        'session_occurrence_id',
        'user_id',
        'marking_source',
        'status',
        'requested_status',
        'approval_status',
        'check_in_time',
        'submitted_at',
        'approved_at',
        'clock_in_at',
        'marked_at',
        'approval_request_id',
        'marked_by',
        'reviewed_by',
        'reviewed_at',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'clock_in_at' => 'datetime',
            'marked_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(SessionOccurrence::class, 'session_occurrence_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approvalRequest(): HasOne
    {
        return $this->hasOne(AttendanceApprovalRequest::class)->latestOfMany();
    }

    public function approvalRequests(): HasMany
    {
        return $this->hasMany(AttendanceApprovalRequest::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(AttendanceStatusHistory::class);
    }
}
