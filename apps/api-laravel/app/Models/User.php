<?php

namespace App\Models;

/** Panel administrator. role: owner | admin | operator | viewer. */
class User extends BaseModel
{
    protected $hidden = ['password_hash'];

    protected $casts = [
        'disabled_at' => 'datetime',
        'last_login_at' => 'datetime',
        'created_at' => 'datetime',
    ];
}
