<?php

namespace App\Models;

class Consultation extends BaseModel
{
    protected $casts = ['scheduled_at' => 'datetime'];

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function host()
    {
        return $this->belongsTo(User::class, 'host_id')->select('id', 'name');
    }
}
