<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Diagnostic extends Model
{
    protected $fillable = [
        'project_id', 'email_account_id', 'monitoring_run_id', 'test_id', 'protocol', 'operation',
        'error_stage', 'category', 'status', 'certainty', 'severity', 'confidence',
        'retry_recommended', 'explanation', 'possible_causes', 'recommended_action', 'technical',
    ];

    protected function casts(): array
    {
        return ['retry_recommended' => 'boolean', 'possible_causes' => 'array', 'technical' => 'array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }
}
