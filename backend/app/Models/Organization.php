<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Organization extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['status' => 'active'];

    protected $fillable = ['name', 'description', 'status'];

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function emailAccounts(): HasManyThrough
    {
        return $this->hasManyThrough(EmailAccount::class, Project::class);
    }
}
