<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryEvent extends Model
{
    protected $fillable = [
        'project_id', 'email_account_id', 'run_id', 'job_id', 'test_id', 'direction', 'sender', 'recipient',
        'message_id', 'delivery_status', 'smtp_response_code', 'enhanced_status_code',
        'smtp_accepted_at', 'delivered_at', 'delivery_seconds', 'error_summary',
        'deadline_at', 'last_checked_at', 'failure',
    ];

    protected function casts(): array
    {
        return [
            'smtp_accepted_at' => 'datetime', 'delivered_at' => 'datetime', 'delivery_seconds' => 'float',
            'deadline_at' => 'datetime', 'last_checked_at' => 'datetime',
            'failure' => 'array', // sanitized server replies (App\Monitoring\Failure); never credentials
        ];
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }
}
