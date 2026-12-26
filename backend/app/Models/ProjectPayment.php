<?php

namespace App\Models;

/** A planned payment by the client, due when the project starts or when a stage is completed. */
class ProjectPayment extends BaseModel
{
    protected $casts = ['amount' => 'float'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function milestone()
    {
        return $this->belongsTo(ProjectMilestone::class, 'milestone_id');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    /** A voided invoice no longer counts, so the payment can be invoiced again. */
    public function invoiced(): bool
    {
        return $this->invoice && ! $this->invoice->voided_at;
    }

    /** upcoming, ready, invoiced or paid. Needs the invoice with its "paid" sum. */
    public function state(): string
    {
        return match (true) {
            $this->invoiced() => (float) $this->invoice->paid >= $this->invoice->total ? 'paid' : 'invoiced',
            $this->milestone_id && ! $this->milestone->completed_at => 'upcoming',
            default => 'ready',
        };
    }
}
