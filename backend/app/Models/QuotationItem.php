<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One priced line. The quotation itself is what the audit log follows. */
class QuotationItem extends Model
{
    protected $guarded = [];

    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'amount' => 'float'];
}
