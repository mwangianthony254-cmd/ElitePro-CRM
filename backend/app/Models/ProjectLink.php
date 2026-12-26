<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One contact's private link to one project. Not audited, so that the link never reaches the audit log. */
class ProjectLink extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'token_hash'];

    protected $casts = ['token' => 'encrypted', 'opened_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $l) {
            $l->token = Str::random(43);
            $l->token_hash = hash('sha256', $l->token);
        });
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }

    public function url(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/p/'.$this->token;
    }
}
