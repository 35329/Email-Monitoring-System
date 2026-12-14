<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonitoringJob extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['status' => 'QUEUED', 'attempts' => 0];

    protected $fillable = [
        'run_id', 'email_account_id', 'job_type', 'status', 'attempts', 'available_at',
        'locked_at', 'locked_by', 'active_account_id', 'error',
    ];

    protected function casts(): array
    {
        return ['available_at' => 'datetime', 'locked_at' => 'datetime'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MonitoringRun::class, 'run_id');
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }
}
