<?php

namespace App\Models;

/** Money deducted from a month's pay, and the employer's share, sent to whoever it is owed to. */
class PayrollRemittance extends BaseModel
{
    public const KINDS = ['paye' => 'PAYE', 'nssf' => 'NSSF', 'shif' => 'SHIF', 'housing' => 'Housing Levy', 'nita' => 'NITA levy', 'pension' => 'Pension', 'third_party' => 'SACCO, loans and court orders'];

    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d'];

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed()->select('id', 'name');
    }
}
