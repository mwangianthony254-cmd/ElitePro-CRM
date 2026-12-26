<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Lead extends BaseModel
{
    use SoftDeletes;

    public const SOURCES = ['website', 'instagram', 'tiktok', 'facebook', 'linkedin', 'google', 'whatsapp', 'phone', 'qr_code', 'social_media', 'referral',
        'event', 'direct_marketing', 'field_visit', 'other'];

    public const STAGES = ['new_enquiry', 'contacted', 'consultation_scheduled', 'consultation_completed',
        'assessment_required', 'proposal_prepared', 'proposal_sent', 'negotiation', 'won', 'lost'];

    /** The stages grouped the way the pipeline shows them. */
    public const PIPELINE = [
        'enquiry' => ['new_enquiry', 'contacted'],
        'consultation' => ['consultation_scheduled', 'consultation_completed', 'assessment_required'],
        'proposal' => ['proposal_prepared', 'proposal_sent'],
        'negotiation' => ['negotiation'],
        'won' => ['won'],
    ];

    public const LAST_ACTIVITY = "greatest(leads.updated_at, (select max(i.created_at) from interactions i where i.subject_type = 'lead' and i.subject_id = leads.id))";

    /** Open stages show everything open today. Won shows what was won in the period. */
    public static function pipeline(callable $leads, array $period)
    {
        return collect(self::PIPELINE)->map(function ($stages, $key) use ($leads, $period) {
            $q = $leads()->whereIn('stage', $stages)->when($key === 'won', fn ($q) => $q->whereBetween('closed_at', $period));

            return ['key' => $key, 'count' => (clone $q)->count(), 'value' => (float) (clone $q)->sum('estimated_value'),
                'leads' => $q->select('id', 'business_name', 'estimated_value')->selectRaw(self::LAST_ACTIVITY.' as last_activity')
                    ->orderByRaw('estimated_value desc nulls last')->orderBy('id')->limit(3)->get()->each->countIdleDays()];
        })->values();
    }

    public function countIdleDays(): void
    {
        $this->setAttribute('idle_days', (int) Carbon::parse($this->last_activity)->startOfDay()->diffInDays(today()));
    }

    protected static ?string $codePrefix = 'LD';

    protected $casts = ['next_follow_up' => 'date:Y-m-d', 'closed_at' => 'datetime', 'estimated_value' => 'float', 'referral_rate' => 'float', 'referred_at' => 'datetime'];

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to')->select('id', 'name');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    /** The mapped business this enquiry came from or is about. */
    public function business()
    {
        return $this->belongsTo(Client::class, 'business_id');
    }

    public function interactions()
    {
        return $this->morphMany(Interaction::class, 'subject')->latest();
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class)->latest('scheduled_at');
    }

    public function referrer()
    {
        return $this->belongsTo(Referrer::class);
    }

    public function reward()
    {
        return $this->hasOne(ReferralReward::class);
    }

    public function quotations()
    {
        return $this->hasMany(Quotation::class)->latest('id');
    }
}
