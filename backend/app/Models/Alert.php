<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One audit entry shown to one manager. Not audited itself, or alerts would create alerts. */
class Alert extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['read_at' => 'datetime', 'created_at' => 'datetime'];

    public function log()
    {
        return $this->belongsTo(ActivityLog::class, 'activity_log_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }
}