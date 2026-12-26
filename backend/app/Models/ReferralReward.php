<?php

namespace App\Models;

class ReferralReward extends BaseModel
{
    protected static ?string $codePrefix = 'RW';

    protected $casts = ['value' => 'float', 'rate' => 'float', 'amount' => 'float', 'decided_at' => 'datetime', 'paid_on' => 'date:Y-m-d'];

    public function lead()
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }

    public function referrer()
    {
        return $this->belongsTo(Referrer::class);
    }

    public function earning()
    {
        return $this->belongsTo(Earning::class);
    }
}
