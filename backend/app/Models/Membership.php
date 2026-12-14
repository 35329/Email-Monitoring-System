<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Membership extends Model
{
    public const RANK = ['viewer' => 1, 'project_admin' => 2, 'org_admin' => 3];

    protected $fillable = ['user_id', 'role', 'organization_id', 'project_id'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'organization_id' => 'integer', 'project_id' => 'integer'];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
