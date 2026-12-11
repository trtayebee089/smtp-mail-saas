<?php

namespace App\Models;

class AuditLog extends BaseModel
{
    public $incrementing = true;

    protected $keyType = 'int';

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function uniqueIds(): array
    {
        return [];
    }
}
