<?php

namespace App\Models;

use App\Models\Concerns\PrivateLink;
use Illuminate\Database\Eloquent\Model;

/** The private page where a client sees and approves content. Not audited, so that the link never reaches the audit log. */
class MarketingLink extends Model
{
    use PrivateLink;

    private const PATH = '/m/';

    protected $guarded = [];

    public function account()
    {
        return $this->belongsTo(MarketingAccount::class, 'marketing_account_id');
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }
}
