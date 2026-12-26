<?php

namespace App\Models;

class Invoice extends BaseModel
{
    protected static ?string $codePrefix = 'INV';

    protected $casts = ['invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'subtotal' => 'float',
        'tax' => 'float', 'total' => 'float', 'voided_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class);
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->latest('paid_on');
    }
}
