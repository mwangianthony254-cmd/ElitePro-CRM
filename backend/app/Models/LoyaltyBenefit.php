<?php

namespace App\Models;

class LoyaltyBenefit extends BaseModel
{
    protected $attributes = ['active' => true];

    protected $casts = ['active' => 'boolean'];
}
