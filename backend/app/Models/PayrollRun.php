<?php

namespace App\Models;

/** One month's salaries: prepared by finance, approved by someone else, then recorded once the money has been sent. */
class PayrollRun extends BaseModel
{
    protected static ?string $codePrefix = 'PR';

    protected $attributes = ['status' => 'prepared'];

    protected $casts = ['gross' => 'float', 'commission' => 'float', 'expenses_repaid' => 'float', 'employer_cost' => 'float', 'net' => 'float', 'rates' => 'array', 'pay_on' => 'date:Y-m-d', 'cost_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d',
        'paid_on' => 'date:Y-m-d', 'approved_at' => 'datetime'];

    public function payslips()
    {
        return $this->hasMany(Payslip::class)->orderBy('id');
    }

    public function remittances()
    {
        return $this->hasMany(PayrollRemittance::class)->orderBy('id');
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by')->withTrashed()->select('id', 'name');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed()->select('id', 'name');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by')->withTrashed()->select('id', 'name');
    }
}
