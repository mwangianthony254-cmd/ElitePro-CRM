<?php

namespace App\Models;

class ClientContact extends BaseModel
{
    protected $casts = ['is_primary' => 'boolean'];

    protected static function booted(): void
    {
        parent::booted();
        static::deleted(fn (self $c) => Consent::where(['subject_type' => 'client_contact', 'subject_id' => $c->id])->delete());
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
