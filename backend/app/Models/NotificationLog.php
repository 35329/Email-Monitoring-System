<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificationLog extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['status' => 'PENDING'];

    protected $fillable = [
        'project_id', 'recipient', 'notification_type', 'incident_key', 'subject', 'body',
        'status', 'error', 'sent_at',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
