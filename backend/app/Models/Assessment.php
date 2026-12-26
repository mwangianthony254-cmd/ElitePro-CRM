<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Assessment extends BaseModel
{
    use SoftDeletes;

    protected static ?string $codePrefix = 'AS';

    protected $casts = ['scores' => 'array', 'completed_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function assessor()
    {
        return $this->belongsTo(User::class, 'assessor_id')->select('id', 'name');
    }

    public function responses()
    {
        return $this->hasMany(AssessmentResponse::class)->orderBy('position')->orderBy('id');
    }

    public function improvementPlans()
    {
        return $this->hasMany(ImprovementPlan::class)
            ->orderByRaw("case priority when 'high' then 1 when 'medium' then 2 else 3 end")->orderBy('id');
    }
}
