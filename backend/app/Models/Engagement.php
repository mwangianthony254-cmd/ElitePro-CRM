<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class Engagement extends BaseModel
{
    use SoftDeletes;

    protected static ?string $codePrefix = 'EN';

    protected $casts = ['contract_value' => 'float', 'proposed_start' => 'date:Y-m-d', 'proposed_end' => 'date:Y-m-d',
        'decided_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function project()
    {
        return $this->hasOne(Project::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->select('id', 'name');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->select('id', 'name');
    }
}
