<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Client extends BaseModel
{
    use SoftDeletes;

    protected static ?string $codePrefix = 'CL';

    /** Businesses with these statuses are known to us but are not clients yet. */
    public const PROSPECT = ['prospect', 'lead'];

    /** What the business earns, charges and plans. Never shown to consultants. */
    public const COMMERCIAL = ['registration_number', 'referral_source', 'revenue_range', 'price_level', 'investment_range', 'tier_id', 'tier'];

    protected $casts = ['social_links' => 'array', 'client_since' => 'date:Y-m-d', 'latitude' => 'float', 'longitude' => 'float'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $c) {
            if (! $c->client_since && ! in_array($c->status ?? 'prospect', self::PROSPECT, true)) {
                $c->client_since = today();
            }
        });
    }

    public function tier()
    {
        return $this->belongsTo(BusinessTier::class)->select('id', 'name');
    }

    public function leads()
    {
        return $this->hasMany(Lead::class, 'business_id')->latest('id');
    }

    public function contacts()
    {
        return $this->hasMany(ClientContact::class)->orderByDesc('is_primary')->orderBy('id');
    }

    public function primaryContact()
    {
        return $this->hasOne(ClientContact::class)->where('is_primary', true);
    }

    public function services()
    {
        return $this->belongsToMany(ServiceCategory::class);
    }

    public function accountManager()
    {
        return $this->belongsTo(User::class, 'account_manager_id')->select('id', 'name');
    }

    public function onboardingSteps()
    {
        return $this->morphMany(OnboardingStep::class, 'subject')->orderBy('position');
    }

    public function interactions()
    {
        return $this->morphMany(Interaction::class, 'subject')->latest();
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class)->latest('scheduled_at');
    }

    public function assessments()
    {
        return $this->hasMany(Assessment::class)->latest();
    }

    public function engagements()
    {
        return $this->hasMany(Engagement::class)->latest();
    }

    public function projects()
    {
        return $this->hasMany(Project::class)->latest();
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class)->latest('invoice_date');
    }

    /** Consultants only see clients whose projects they are assigned to. */
    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('projects.view_all')) {
            $q->whereHas('projects', fn ($p) => $p->visibleTo($user));
        }
    }

    public function quotations()
    {
        return $this->hasMany(Quotation::class)->latest('id');
    }
}
