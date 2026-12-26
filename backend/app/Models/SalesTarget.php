<?php

namespace App\Models;

class SalesTarget extends BaseModel
{
    protected $casts = ['year' => 'integer', 'amount' => 'float'];

    /** Uses the account number, not the name, so the audit log needs no change if the person is erased. */
    public function auditLabel(): string
    {
        return "Sales target {$this->year} for ".($this->user_id ? "user #{$this->user_id}" : 'the company');
    }
}