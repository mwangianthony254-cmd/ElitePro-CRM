<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** Someone paid through payroll. Consultants are paid under their agreements instead. */
class Employee extends BaseModel
{
    protected static ?string $codePrefix = 'EM';

    protected $attributes = ['resident' => true, 'insurance_premium' => 0, 'mortgage_interest' => 0];

    protected $casts = ['basic_salary' => 'float', 'insurance_premium' => 'float', 'mortgage_interest' => 'float', 'resident' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'erased_at' => 'datetime',
        'national_id' => 'encrypted', 'kra_pin' => 'encrypted', 'nssf_no' => 'encrypted', 'shif_no' => 'encrypted', 'pay_account' => 'encrypted'];

    protected $hidden = ['national_id', 'kra_pin', 'nssf_no', 'shif_no', 'pay_account'];

    // Many people can read the audit log, and salaries are private.
    protected array $auditHidden = ['basic_salary', 'insurance_premium', 'mortgage_interest', 'nssf_no', 'shif_no'];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name', 'active');
    }

    public function items()
    {
        return $this->hasMany(PayrollItem::class)->orderBy('id');
    }

    public function payslips()
    {
        return $this->hasMany(Payslip::class);
    }

    /** Employed for at least one day between two dates. */
    public function scopeEmployed(Builder $q, string $from, string $to): void
    {
        $q->whereNull('erased_at')->where(fn ($w) => $w->whereNull('starts_on')->orWhere('starts_on', '<=', $to))->where(fn ($w) => $w->whereNull('ends_on')->orWhere('ends_on', '>=', $from));
    }

    /** What finance should still fill in. None of these stop someone from being paid. */
    public function missing(): array
    {
        return array_values(array_filter([$this->kra_pin ? null : 'KRA PIN', $this->nssf_no ? null : 'NSSF number', $this->shif_no ? null : 'SHA number', $this->pay_account ? null : 'payment account']));
    }
}
