<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends BaseModel
{
    use SoftDeletes;

    /** Which statuses may follow each status. */
    public const TRANSITIONS = [
        'draft' => ['pending_approval', 'cancelled'],
        'pending_approval' => ['approved', 'draft', 'cancelled'],
        'approved' => ['not_started', 'in_progress', 'on_hold', 'cancelled'],
        'not_started' => ['in_progress', 'on_hold', 'cancelled'],
        'in_progress' => ['under_review', 'on_hold', 'cancelled'],
        'under_review' => ['in_progress', 'on_hold', 'completed', 'cancelled'],
        'on_hold' => ['in_progress', 'cancelled'],
        'completed' => ['under_review'],
        'cancelled' => [],
    ];

    public const OPEN = ['draft', 'pending_approval', 'approved', 'not_started', 'in_progress', 'under_review', 'on_hold'];

    protected static ?string $codePrefix = 'PR';

    protected $casts = ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'budget' => 'float',
        'contract_value' => 'float', 'investment_budget' => 'float', 'completed_at' => 'datetime', 'notify_line' => 'boolean'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function serviceCategory()
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    public function manager()
    {
        return $this->belongsTo(User::class, 'manager_id')->select('id', 'name');
    }

    public function assignments()
    {
        return $this->hasMany(ConsultantAssignment::class)->whereNull('ended_at');
    }

    public function tasks()
    {
        return $this->hasMany(ProjectTask::class)->orderByRaw('due_date asc nulls last')->orderBy('id');
    }

    public function milestones()
    {
        return $this->hasMany(ProjectMilestone::class)->orderByRaw('due_date asc nulls last')->orderBy('id');
    }

    public function deliverables()
    {
        return $this->hasMany(ProjectDeliverable::class)->orderByRaw('due_date asc nulls last')->orderBy('id');
    }

    public function comments()
    {
        return $this->hasMany(ProjectComment::class)->oldest();
    }

    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('projects.view_all')) {
            $q->whereHas('assignments.consultant', fn ($c) => $c->where('user_id', $user->id));
        }
    }

    /** Average task progress, loaded as a subquery so that lists stay to one query. */
    public function scopeWithProgress(Builder $q): void
    {
        $q->withAvg('tasks as progress_avg', 'progress')
            ->withCount(['tasks', 'tasks as open_tasks_count' => fn ($t) => $t->where('status', '!=', 'done')]);
    }
}
