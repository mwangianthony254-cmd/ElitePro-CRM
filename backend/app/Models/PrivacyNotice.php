<?php

namespace App\Models;

class PrivacyNotice extends BaseModel
{
    protected $casts = ['published_at' => 'datetime'];

    public static function current(string $audience): ?self
    {
        return static::where('audience', $audience)->whereNotNull('version')->orderByDesc('version')->first();
    }

    public function auditLabel(): string
    {
        return "Privacy notice for {$this->audience}".($this->version ? " v{$this->version}" : '');
    }
}
