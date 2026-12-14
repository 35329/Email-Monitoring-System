<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Incident extends Model
{
    protected $attributes = ['notified' => false];

    protected $fillable = [
        'project_id', 'email_account_id', 'monitoring_mailbox_id', 'incident_key', 'open_key', 'type',
        'severity', 'summary', 'notified', 'opened_at', 'last_seen_at', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['notified' => 'boolean', 'opened_at' => 'datetime', 'last_seen_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
