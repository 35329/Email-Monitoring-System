<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectNotificationSetting extends Model
{
    protected $primaryKey = 'project_id';

    public $incrementing = false;

    protected $fillable = ['project_id', 'enabled', 'recipients', 'types', 'min_severity', 'daily_report'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'daily_report' => 'boolean', 'recipients' => 'array', 'types' => 'array'];
    }
}
