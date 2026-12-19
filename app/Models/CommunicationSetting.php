<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommunicationSetting extends Model
{
    protected $fillable = [
        'provider',
        'host',
        'port',
        'encryption',
        'username',
        'encrypted_secret',
        'from_name',
        'from_email',
        'enabled',
        'updated_by',
    ];

    protected $hidden = [
        'encrypted_secret',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'enabled' => 'boolean',
        ];
    }
}
