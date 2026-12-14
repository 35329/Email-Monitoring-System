<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryEvent extends Model
{
    protected $fillable = [
        'project_id', 'email_account_id', 'run_id', 'test_id', 'direction', 'sender', 'recipient',
        'message_id', 'delivery_status', 'smtp_response_code', 'enhanced_status_code',
        'smtp_accepted_at', 'delivered_at', 'delivery_seconds', 'error_summary',
    ];

    protected function casts(): array
    {
        return ['smtp_accepted_at' => 'datetime', 'delivered_at' => 'datetime', 'delivery_seconds' => 'float'];
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }
}
