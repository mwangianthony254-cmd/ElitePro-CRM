<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** Something added to or taken from one person's pay, every month or for some months. */
class PayrollItem extends BaseModel
{
    /** allowance: every month. extra: bonus or overtime. unpaid: time not worked. reimbursement: not taxed. pension: before tax. advance: money owed to the company. third_party: SACCO, loan or court order. */
    public const KINDS = ['allowance', 'extra', 'unpaid', 'reimbursement', 'pension', 'advance', 'third_party'];

    protected $casts = ['amount' => 'float'];

    protected array $auditHidden = ['amount'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function scopeIn(Builder $q, string $month): void
    {
        $q->where('from_month', '<=', $month)->where(fn ($w) => $w->whereNull('to_month')->orWhere('to_month', '>=', $month));
    }
}
