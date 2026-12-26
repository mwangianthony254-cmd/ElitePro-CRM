<?php

namespace App\Models;

/** What a channel achieved in one period, typed in from the platform. */
class MarketingResult extends BaseModel
{
    public const COUNTS = ['reach', 'engagement', 'followers', 'website_visits', 'leads', 'bookings', 'sales', 'reviews'];

    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'review_score' => 'float', 'ad_spend' => 'float', 'ad_income' => 'float'];

    public function campaign()
    {
        return $this->belongsTo(Campaign::class)->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Results for {$this->channel}";
    }
}
