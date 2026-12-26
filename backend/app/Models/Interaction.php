<?php

namespace App\Models;

class Interaction extends BaseModel
{
    public function subject()
    {
        return $this->morphTo();
    }

    public function user()
    {
        return $this->belongsTo(User::class)->select('id', 'name');
    }
}
