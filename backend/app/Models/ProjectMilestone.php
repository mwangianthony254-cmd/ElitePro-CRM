<?php

namespace App\Models;

class ProjectMilestone extends BaseModel
{
    protected $casts = ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'completed_at' => 'datetime', 'budget' => 'float', 'needs_approval' => 'boolean'];

    /** Stages that must be completed before this one can start. */
    public function needs()
    {
        return $this->belongsToMany(self::class, 'milestone_dependencies', 'milestone_id', 'needs_id');
    }

    public function neededBy()
    {
        return $this->belongsToMany(self::class, 'milestone_dependencies', 'needs_id', 'milestone_id');
    }

    public function tasks()
    {
        return $this->hasMany(ProjectTask::class, 'milestone_id');
    }

    public function costs()
    {
        return $this->hasMany(ProjectCost::class, 'milestone_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->select('id', 'name');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by')->select('id', 'name');
    }
}
