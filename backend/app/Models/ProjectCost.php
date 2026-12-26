<?php

namespace App\Models;

/** Something the owner paid for. It is their money, so it is never one of the company's expenses. */
class ProjectCost extends BaseModel
{
    protected $casts = ['amount' => 'float', 'spent_on' => 'date:Y-m-d'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Owner's cost \"{$this->description}\"";
    }
}
