<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** One client's digital marketing, or the company's own. */
class MarketingAccount extends BaseModel
{
    public const CHANNELS = ['instagram', 'tiktok', 'facebook', 'linkedin', 'youtube', 'whatsapp', 'google_business', 'google_search', 'google_ads', 'website', 'email'];

    protected static ?string $codePrefix = 'MK';

    protected $attributes = ['status' => 'active', 'client_approves' => false];

    protected $casts = ['channels' => 'array', 'client_approves' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'monthly_ad_budget' => 'float'];

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'user_id', 'name');
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name');
    }

    public function quotas()
    {
        return $this->hasMany(ContentQuota::class)->orderBy('id');
    }

    public function campaigns()
    {
        return $this->hasMany(Campaign::class)->orderByDesc('starts_on')->orderByDesc('id');
    }

    public function items()
    {
        return $this->hasMany(ContentItem::class)->orderBy('planned_at')->orderBy('id');
    }

    public function results()
    {
        return $this->hasMany(MarketingResult::class)->orderByDesc('ends_on')->orderByDesc('id');
    }

    public function links()
    {
        return $this->hasMany(MarketingLink::class)->orderBy('id');
    }

    /** Whoever does the work sees their own accounts; managers and office staff see all. */
    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('marketing.manage') && ! $user->hasPermission('projects.view_all')) {
            $q->where(fn ($w) => $w->where('user_id', $user->id)->orWhereHas('consultant', fn ($c) => $c->where('user_id', $user->id)));
        }
    }
}
