<?php

namespace App\Models;

class RetentionRule extends BaseModel
{
    protected $casts = ['active' => 'boolean', 'reviewed_at' => 'datetime'];

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return 'Retention rule "'.str_replace('_', ' ', $this->key).'"';
    }
}
