<?php

namespace App\Models;

class ImprovementPlan extends BaseModel
{
    protected $casts = ['target_date' => 'date:Y-m-d'];

    public function auditLabel(): string
    {
        return "Improvement plan for \"{$this->area}\"";
    }
}
