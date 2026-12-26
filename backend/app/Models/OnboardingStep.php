<?php

namespace App\Models;

class OnboardingStep extends BaseModel
{
    protected $casts = ['completed_at' => 'datetime'];

    public function subject()
    {
        return $this->morphTo();
    }

    public function completedBy()
    {
        return $this->belongsTo(User::class, 'completed_by')->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Onboarding step \"{$this->label}\"";
    }
}
