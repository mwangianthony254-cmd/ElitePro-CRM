<?php

namespace App\Models;

/** What was promised, for example three Instagram posts each day. */
class ContentQuota extends BaseModel
{
    public const PER = ['day', 'week', 'month'];

    protected $casts = ['quantity' => 'integer'];
}
