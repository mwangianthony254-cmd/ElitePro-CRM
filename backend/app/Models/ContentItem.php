<?php

namespace App\Models;

/** One planned piece of content, from the idea to proof that it was published. */
class ContentItem extends BaseModel
{
    public const KINDS = ['post', 'story', 'reel', 'video', 'article', 'advert', 'profile_update', 'engagement'];

    public const TOPICS = ['educational', 'promotional', 'testimonial', 'behind_scenes', 'other'];

    protected static ?string $codePrefix = 'CT';

    protected $attributes = ['status' => 'draft', 'quantity' => 1, 'shows_people' => false];

    protected $casts = ['planned_at' => 'datetime', 'decided_at' => 'datetime', 'published_at' => 'datetime', 'shows_people' => 'boolean', 'quantity' => 'integer', 'published_quantity' => 'integer'];

    public function account()
    {
        return $this->belongsTo(MarketingAccount::class, 'marketing_account_id');
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class)->select('id', 'name');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed()->select('id', 'name');
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id')->select('id', 'name');
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
    }
}
