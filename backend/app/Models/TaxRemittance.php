<?php

namespace App\Models;

/** Withheld tax that finance has paid to KRA. */
class TaxRemittance extends BaseModel
{
    protected static ?string $codePrefix = 'TR';

    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d'];

    public function payouts()
    {
        return $this->hasMany(Payout::class);
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed()->select('id', 'name');
    }
}
