<?php

namespace App\Models;

/** One withholding tax treatment. Changing its figures removes the confirmation. */
class TaxCategory extends BaseModel
{
    protected $attributes = ['active' => true, 'remit_days' => 5];

    protected $casts = ['rate' => 'float', 'monthly_exemption' => 'float', 'active' => 'boolean', 'confirmed_at' => 'datetime'];

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by')->withTrashed()->select('id', 'name');
    }
}
