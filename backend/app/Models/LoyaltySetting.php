<?php

namespace App\Models;

class LoyaltySetting extends BaseModel
{
    protected $casts = ['points_on' => 'boolean', 'referral_rate' => 'float'];

    public static function current(): self
    {
        return self::firstOrFail();
    }

    public function auditLabel(): string
    {
        return 'Loyalty programme rules';
    }
}
