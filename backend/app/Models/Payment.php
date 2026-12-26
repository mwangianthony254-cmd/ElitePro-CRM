<?php

namespace App\Models;

class Payment extends BaseModel
{
    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d'];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }
}
