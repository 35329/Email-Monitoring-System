<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MonitoringMailbox extends Model
{
    /** Same defaults as the database, so a model is complete before it is re-read. */
    protected $attributes = ['status' => 'UNTESTED'];

    protected $fillable = [
        'project_id', 'email_address',
        'smtp_hostname', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password_enc',
        'imap_hostname', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password_enc',
        'status', 'last_checked_at', 'last_error',
    ];

    protected $hidden = ['smtp_password_enc', 'imap_password_enc'];

    protected function casts(): array
    {
        return ['smtp_port' => 'integer', 'imap_port' => 'integer', 'last_checked_at' => 'datetime'];
    }
}
