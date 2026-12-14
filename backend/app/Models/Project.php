<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['timezone' => 'UTC', 'monitoring_enabled' => true, 'monitoring_time' => '09:00:00', 'status' => 'active'];

    protected $fillable = [
        'organization_id', 'name', 'description', 'timezone', 'monitoring_enabled',
        'monitoring_time', 'status', 'last_run_at', 'next_run_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'monitoring_enabled' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function emailAccounts(): HasMany
    {
        return $this->hasMany(EmailAccount::class);
    }
}
