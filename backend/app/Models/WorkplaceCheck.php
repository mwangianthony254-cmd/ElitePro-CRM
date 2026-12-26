<?php

namespace App\Models;

/** Whether someone uses what they learned, seen by the owner or a trainer at work. */
class WorkplaceCheck extends BaseModel
{
    protected array $auditHidden = ['note'];

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id')->select('id', 'name');
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Workplace check #{$this->id}";
    }
}
