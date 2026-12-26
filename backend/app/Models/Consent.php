<?php

namespace App\Models;

class Consent extends BaseModel
{
    /** "privacy_notice" records that the notice was given; the rest are consents a person may withdraw. */
    public const PURPOSES = ['privacy_notice', 'marketing_email', 'marketing_phone', 'testimonials', 'future_roles', 'fieldwork_location'];

    protected $casts = ['given_on' => 'date:Y-m-d', 'withdrawn_at' => 'datetime'];

    protected array $auditHidden = ['evidence', 'withdrawal_note'];

    public function notice()
    {
        return $this->belongsTo(PrivacyNotice::class, 'privacy_notice_id')->select('id', 'audience', 'version');
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return 'Consent "'.str_replace('_', ' ', $this->purpose).'"';
    }
}
