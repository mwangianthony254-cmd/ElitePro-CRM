<?php

namespace App\Models;

class ProjectDeliverable extends BaseModel
{
    protected $casts = ['due_date' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'approved_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by')->select('id', 'name');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by')->select('id', 'name');
    }

    public function document()
    {
        return $this->morphOne(Document::class, 'owner');
    }
}
