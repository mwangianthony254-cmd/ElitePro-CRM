<?php

namespace App\Models;

class InvoiceItem extends BaseModel
{
    protected $casts = ['quantity' => 'float', 'unit_price' => 'float', 'amount' => 'float'];
}
