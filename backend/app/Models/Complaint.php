<?php

namespace App\Models;

class Complaint extends BaseModel
{
    public const KINDS = ['incomplete_work', 'quality', 'conduct', 'scheduling', 'billing', 'incident', 'other'];

    /** Days allowed to resolve each severity before management is told. */
    public const DAYS = ['high' => 1, 'medium' => 3, 'low' => 7];

    protected static ?string $codePrefix = 'CP';

    protected $attributes = ['status' => 'open', 'severity' => 'medium'];

    protected $casts = ['follow_up_on' => 'date:Y-m-d', 'due_at' => 'datetime', 'escalated_at' => 'datetime', 'resolved_at' => 'datetime'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $c) {
            if (! $c->exists || $c->isDirty('severity')) {
                $c->due_at = ($c->created_at ?? now())->copy()->addDays(self::DAYS[$c->severity]);
            }
        });
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function visit()
    {
        return $this->belongsTo(Visit::class)->select('id', 'code', 'title', 'starts_at', 'ends_at');
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'name');
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id')->select('id', 'name', 'phone');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed()->select('id', 'name');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed()->select('id', 'name');
    }
}
