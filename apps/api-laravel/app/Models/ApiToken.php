<?php

namespace App\Models;

/** Bearer token for internal tools. Only the SHA-256 hash is stored. */
class ApiToken extends BaseModel
{
    protected $hidden = ['token_hash'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
