<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A person who may sign in. Every change to role, password or status is made explicitly, never by mass assignment. */
class User extends Authenticatable
{
    public const ADMIN = 'admin';

    public const STAFF = 'staff';

    protected $fillable = ['name', 'email'];

    protected $hidden = ['password'];

    protected $rememberTokenName = '';   // "remember me" is deliberately not offered

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'must_change_password' => 'boolean'];
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ADMIN;
    }
}
