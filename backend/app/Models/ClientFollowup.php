<?php

namespace App\Models;

/** One promise to contact a client again, and what came of it. */
class ClientFollowup extends BaseModel
{
    public const REASONS = ['renewal', 'quiet', 'low_rating', 'complaint', 'service', 'referral', 'other'];

    public const OUTCOMES = ['renewed', 'interested', 'resolved', 'not_interested', 'no_answer'];

    protected $casts = ['due_on' => 'date:Y-m-d', 'done_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed()->select('id', 'name');
    }

    public function package()
    {
        return $this->belongsTo(SupportPackage::class, 'support_package_id')->select('id', 'name', 'ends_on');
    }

    public function auditLabel(): string
    {
        return 'Client follow-up';
    }
}
