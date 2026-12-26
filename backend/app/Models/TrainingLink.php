<?php

namespace App\Models;

use App\Models\Concerns\PrivateLink;
use Illuminate\Database\Eloquent\Model;

/** The business owner's page about one class. Not audited, so that the link never reaches the audit log. */
class TrainingLink extends Model
{
    use PrivateLink;

    private const PATH = '/t/';

    protected $guarded = [];

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }
}
