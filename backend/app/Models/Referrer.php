<?php

namespace App\Models;

use Illuminate\Support\Str;

/** Someone who sends us new business. Clients, consultants and staff keep their details on their own record. */
class Referrer extends BaseModel
{
    public const LINKED = ['client' => 'client_id', 'consultant' => 'consultant_id', 'staff' => 'user_id'];

    public const TYPES = ['client', 'consultant', 'staff', 'professional', 'partner', 'ambassador'];

    public const PERSON = ['client:id,name,code', 'consultant:id,name,code,user_id,erased_at', 'user:id,name,active'];

    protected array $auditHidden = ['phone', 'email'];

    protected $attributes = ['active' => true];

    protected $casts = ['rate' => 'float', 'active' => 'boolean'];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(function (self $r) {
            do {
                $code = substr(str_shuffle(str_repeat('ABCDEFGHJKMNPQRSTUVWXYZ23456789', 3)), 0, 7); // no letters that look like numbers
            } while (self::where('code', $code)->exists());
            $r->code = $code;
        });
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function rewards()
    {
        return $this->hasMany(ReferralReward::class);
    }

    public function leads()
    {
        return $this->hasMany(Lead::class);
    }

    /** Needs the relations in PERSON. */
    public function who(): string
    {
        return $this->name ?? $this->client?->name ?? $this->consultant?->name ?? $this->user?->name ?? 'Unknown';
    }

    public function url(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/r/'.$this->code;
    }

    public function auditLabel(): string
    {
        return Str::headline($this->type)." referrer {$this->code}";
    }
}
