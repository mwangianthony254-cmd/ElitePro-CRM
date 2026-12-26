<?php

namespace App\Models;

class ConsultantAssignment extends BaseModel
{
    protected $casts = ['ended_at' => 'datetime'];

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed();
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }
}
