<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/** Gives a record a secret address of its own. Only the hash is searched; the token itself is encrypted. */
trait PrivateLink
{
    public static function bootPrivateLink(): void
    {
        static::creating(function (self $m) {
            $m->token = Str::random(43);
            $m->token_hash = hash('sha256', $m->token);
        });
    }

    public function initializePrivateLink(): void
    {
        $this->mergeCasts(['token' => 'encrypted', 'opened_at' => 'datetime']);
        $this->hidden = [...$this->hidden, 'token', 'token_hash'];
    }

    public function url(): ?string
    {
        return $this->token ? rtrim(config('app.frontend_url'), '/').self::PATH.$this->token : null;
    }
}
