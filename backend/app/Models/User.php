<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['status' => 'active', 'is_super_admin' => false];

    protected $fillable = ['full_name', 'email', 'password', 'is_super_admin', 'status', 'last_login_at'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    // No "remember me" cookie: sessions expire after the idle timeout.
    public function getRememberTokenName()
    {
        return '';
    }
}
