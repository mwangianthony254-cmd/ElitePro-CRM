<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A contact's private link to one visit. Not audited, so that the link never reaches the audit log. */
class VisitInvite extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'token_hash'];

    protected $casts = ['token' => 'encrypted', 'opened_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $i) {
            $i->token = Str::random(43);
            $i->token_hash = hash('sha256', $i->token);
        });
    }

    public function visit()
    {
        return $this->belongsTo(Visit::class);
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }

    public function url(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/v/'.$this->token;
    }
}
