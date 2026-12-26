<?php

namespace App\Models;

/** A payment to one consultant: prepared by finance, approved by someone else, then recorded once the money has been sent. */
class Payout extends BaseModel
{
    protected static ?string $codePrefix = 'PO';

    protected $attributes = ['status' => 'prepared'];

    protected $casts = ['gross' => 'float', 'taxable' => 'float', 'tax_base' => 'float', 'tax_rate' => 'float', 'tax' => 'float', 'net' => 'float', 'pay_on' => 'date:Y-m-d', 'paid_on' => 'date:Y-m-d',
        'tax_due_on' => 'date:Y-m-d', 'approved_at' => 'datetime', 'payee_name' => 'encrypted', 'payee_pin' => 'encrypted'];

    protected $hidden = ['payee_pin'];

    protected array $auditHidden = ['payee_name', 'payee_pin'];

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed();
    }

    public function earnings()
    {
        return $this->hasMany(Earning::class)->orderBy('earned_on')->orderBy('id');
    }

    public function taxCategory()
    {
        return $this->belongsTo(TaxCategory::class);
    }

    public function remittance()
    {
        return $this->belongsTo(TaxRemittance::class, 'tax_remittance_id');
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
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
