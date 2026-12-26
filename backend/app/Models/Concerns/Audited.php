<?php

namespace App\Models\Concerns;

use App\Models\ActivityLog;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Writes an audit entry whenever a model is created, changed or deleted. */
trait Audited
{
    private const REDACTED = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes',
        'national_id', 'kra_pin', 'pay_account', 'references'];

    private const IGNORED = ['created_at', 'updated_at', 'last_login_at', 'two_factor_last_step', 'remember_token'];

    public static function bootAudited(): void
    {
        static::created(fn ($m) => ActivityLog::record('created', $m, $m->auditLabel().' created'));

        static::updating(function ($m) {
            if ($m->getRawOriginal('erased_at')) {
                throw ValidationException::withMessages(['form' => 'Personal details were erased from this record, so it can no longer be changed.']);
            }
        });

        static::updated(function ($m) {
            $changes = [];
            foreach (array_diff_key($m->getChanges(), array_flip(self::IGNORED)) as $key => $new) {
                $changes[$key] = in_array($key, [...self::REDACTED, ...(property_exists($m, 'auditHidden') ? $m->auditHidden : [])], true)
                    ? ['from' => '[hidden]', 'to' => '[hidden]']
                    : ['from' => $m->getRawOriginal($key), 'to' => $new];
            }
            if ($changes) {
                ActivityLog::record('updated', $m, $m->auditLabel().' updated', $changes);
            }
        });

        static::deleted(fn ($m) => ActivityLog::record('deleted', $m, $m->auditLabel().' deleted'));
    }

    public function auditLabel(): string
    {
        $type = Str::headline(class_basename($this));
        $name = $this->getAttribute('name') ?? $this->getAttribute('title')
            ?? $this->getAttribute('business_name') ?? $this->getAttribute('code') ?? '#'.$this->getKey();

        return Str::limit("$type \"$name\"", 200);
    }
}
