<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MonitoringRun extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = [
        'status' => 'QUEUED', 'total_accounts' => 0, 'passed_accounts' => 0, 'failed_accounts' => 0,
        'inconclusive_accounts' => 0, 'pending_accounts' => 0,
    ];

    protected $fillable = [
        'project_id', 'run_type', 'status', 'started_at', 'completed_at', 'total_accounts',
        'passed_accounts', 'failed_accounts', 'inconclusive_accounts', 'pending_accounts',
        'active_project_id',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(MonitoringResult::class, 'run_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(MonitoringJob::class, 'run_id');
    }
}
