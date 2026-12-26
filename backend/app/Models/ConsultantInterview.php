<?php

namespace App\Models;

class ConsultantInterview extends BaseModel
{
    protected $casts = ['scheduled_at' => 'datetime'];

    public function interviewer()
    {
        return $this->belongsTo(User::class, 'interviewer_id')->select('id', 'name');
    }
}
