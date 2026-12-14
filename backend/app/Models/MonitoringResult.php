<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonitoringResult extends Model
{
    protected $fillable = [
        'run_id', 'project_id', 'email_account_id', 'incoming_status', 'outgoing_status',
        'overall_status', 'incoming_response_ms', 'outgoing_response_ms',
        'incoming_diagnostic_id', 'outgoing_diagnostic_id', 'tested_at',
    ];

    protected function casts(): array
    {
        return ['tested_at' => 'datetime', 'incoming_response_ms' => 'integer', 'outgoing_response_ms' => 'integer'];
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }
}
