<?php

namespace App\Models;

/** What one consultant or staff member has agreed to be paid. */
class PayAgreement extends BaseModel
{
    public const COMMISSIONS = ['delivery', 'acquisition'];

    public const MONTHLY = ['retainer', 'transport', 'communication'];

    protected static ?string $codePrefix = 'AG';

    protected $attributes = ['status' => 'pending', 'payable_when' => 'approved'];

    protected $casts = ['rate' => 'float', 'amount' => 'float', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'decided_at' => 'datetime'];

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'user_id', 'name', 'code');
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name');
    }

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class)->select('id', 'name');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed()->select('id', 'name');
    }

    /** Approved and in force on some day between the two dates. */
    public function scopeInForce($q, $from, $to = null): void
    {
        $q->where('status', 'approved')->whereDate('starts_on', '<=', $to ?? $from)->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from));
    }
}
