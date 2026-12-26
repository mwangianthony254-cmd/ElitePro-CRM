<?php

namespace App\Models;

/** Something the owner is asked to approve or choose. */
class ProjectDecision extends BaseModel
{
    protected $attributes = ['status' => 'waiting'];

    protected array $auditHidden = ['answer_note'];

    protected $casts = ['options' => 'array', 'answer_by' => 'date:Y-m-d', 'answered_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function deliverable()
    {
        return $this->belongsTo(ProjectDeliverable::class, 'deliverable_id');
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id')->select('id', 'name');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'answer_recorded_by')->withTrashed()->select('id', 'name');
    }

    public function late(): bool
    {
        return $this->status === 'waiting' && (bool) $this->answer_by?->lt(today());
    }
}
