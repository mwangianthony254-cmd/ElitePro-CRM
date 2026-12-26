<?php

namespace App\Models;

class Campaign extends BaseModel
{
    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'budget' => 'float'];
}
