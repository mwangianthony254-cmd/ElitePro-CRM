<?php

namespace App\Models;

class DataRequest extends BaseModel
{
    /**
     * Days allowed to respond under Kenya's Data Protection (General) Regulations, 2021
     * (regulations 7 to 12). Counted from the day the request was received.
     */
    public const DAYS = ['access' => 7, 'correction' => 14, 'deletion' => 14, 'objection' => 14, 'restriction' => 14, 'portability' => 30];

    protected static ?string $codePrefix = 'DR';

    protected $casts = ['received_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'verified_at' => 'datetime', 'closed_at' => 'datetime', 'erased_at' => 'datetime'];

    protected array $auditHidden = ['requester_name', 'contact', 'details', 'verification', 'outcome'];

    public function people()
    {
        return $this->hasMany(DataRequestPerson::class)->orderBy('id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to')->select('id', 'name');
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by')->withTrashed()->select('id', 'name');
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed()->select('id', 'name');
    }
}
