<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** One amount owed to a consultant or staff member, and why. */
class Earning extends BaseModel
{
    /** The invoice has been paid in full. */
    private const INVOICE_PAID = 'exists (select 1 from invoices i where i.id = earnings.invoice_id and i.voided_at is null and i.total <= (select coalesce(sum(p.amount), 0) from payments p where p.invoice_id = i.id))';

    public const KINDS = ['delivery', 'acquisition', 'referral', 'performance', 'retainer', 'transport', 'communication', 'reimbursement', 'adjustment'];

    protected static ?string $codePrefix = 'ER';

    protected $attributes = ['status' => 'earned', 'taxable' => true, 'awaits_client' => false];

    protected $casts = ['amount' => 'float', 'base' => 'float', 'rate' => 'float', 'taxable' => 'boolean', 'awaits_client' => 'boolean', 'earned_on' => 'date:Y-m-d', 'settled_on' => 'date:Y-m-d', 'decided_at' => 'datetime'];

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'user_id', 'name', 'code');
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name');
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name');
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->withTrashed()->select('id', 'name');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class)->select('id', 'code', 'client_id', 'voided_at');
    }

    public function visit()
    {
        return $this->belongsTo(Visit::class);
    }

    public function payout()
    {
        return $this->belongsTo(Payout::class)->select('id', 'code', 'status', 'paid_on');
    }

    public function agreement()
    {
        return $this->belongsTo(PayAgreement::class, 'pay_agreement_id');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed()->select('id', 'name');
    }

    /** Adds "stage": earned, waiting (for the client to pay), payable, scheduled (in a payment), paid or rejected. */
    public function scopeWithStage(Builder $q): void
    {
        $q->select('earnings.*')->selectRaw(self::stageSql().' as stage');
    }

    public static function stageSql(): string
    {
        return "case when earnings.status <> 'approved' then earnings.status when earnings.payout_id is not null or earnings.payroll_run_id is not null then 'scheduled'
            when earnings.awaits_client and not ".self::INVOICE_PAID." then 'waiting' else 'payable' end";
    }

    public function scopeStage(Builder $q, string $stage): void
    {
        $q->whereRaw('('.self::stageSql().') = ?', [$stage]);
    }
}
