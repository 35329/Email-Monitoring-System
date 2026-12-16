<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailAccount extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = [
        'authentication_method' => 'password', 'connection_timeout_s' => 20, 'delivery_timeout_s' => 300,
        'is_active' => true, 'save_sent_copy' => false, 'incoming_status' => 'NOT_CONFIGURED', 'outgoing_status' => 'NOT_CONFIGURED',
        'overall_status' => 'UNKNOWN',
    ];

    protected $fillable = [
        'project_id', 'employee_id', 'email_address', 'provider', 'provider_label',
        'smtp_hostname', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password_enc',
        'imap_hostname', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password_enc',
        'authentication_method', 'connection_timeout_s', 'delivery_timeout_s', 'is_active', 'save_sent_copy',
        'incoming_status', 'outgoing_status', 'overall_status', 'last_checked_at',
        'last_successful_incoming_at', 'last_successful_outgoing_at',
    ];

    // Ciphertext never leaves the server, not even encrypted.
    protected $hidden = ['smtp_password_enc', 'imap_password_enc'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'save_sent_copy' => 'boolean',
            'smtp_port' => 'integer',
            'imap_port' => 'integer',
            'connection_timeout_s' => 'integer',
            'delivery_timeout_s' => 'integer',
            'last_checked_at' => 'datetime',
            'last_successful_incoming_at' => 'datetime',
            'last_successful_outgoing_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
