<?php

namespace App\Models;

/** Points added or used. Entries are never edited; a mistake gets a correcting entry. */
class LoyaltyEntry extends BaseModel
{
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Points entry of {$this->points}";
    }
}
