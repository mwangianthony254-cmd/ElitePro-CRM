<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Consultant;
use App\Models\ConsultantAssignment;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\ProjectDecision;
use App\Models\ProjectDeliverable;
use App\Models\ProjectMilestone;
use App\Models\ProjectPayment;
use App\Models\ProjectTask;
use App\Models\User;
use App\Services\DocumentStore;
use App\Services\Onboarding;
use App\Services\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function __construct(private Setup $setup) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $q = Project::visibleTo($user)->withProgress()
            ->with('client:id,code,name', 'serviceCategory:id,name', 'manager', 'assignments.consultant:id,name')
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->service_category_id, fn ($q, $v) => $q->where('service_category_id', $v))
            ->when($request->manager_id, fn ($q, $v) => $q->where('manager_id', $v))
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->boolean('delayed'), fn ($q) => $q->whereIn('status', Project::OPEN)->whereDate('due_date', '<', today()));

        $page = $this->page($request, $this->search($q, $request->search, ['name', 'code'])->orderByRaw('due_date asc nulls last')->orderBy('id'));
        if (! $user->can('projects.view_all')) {
            $page->getCollection()->each->makeHidden(['budget', 'contract_value']);
        }

        return $page;
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $p = Project::visibleTo($user)->withProgress()->findOrFail($id);
        $p->load(['client:id,code,name,county', 'serviceCategory:id,name', 'manager', 'assignments.consultant:id,user_id,code,name,title,availability',
            'milestones.consultant', 'milestones.approver', 'tasks.assignee', 'deliverables.submitter', 'deliverables.approver',
            'deliverables.document.versions.uploader', 'comments.user']);
        $p->setAttribute('next_statuses', $user->can('projects.manage') ? Project::TRANSITIONS[$p->status] : []);
        $p->setAttribute('activity', ActivityLog::with('user')
            ->where(fn ($w) => $w->where(fn ($s) => $s->where('subject_type', 'project')->where('subject_id', $p->id))
                ->orWhere(fn ($s) => $s->where('subject_type', 'project_task')->whereIn('subject_id', $p->tasks->pluck('id')))
                ->orWhere(fn ($s) => $s->where('subject_type', 'project_deliverable')->whereIn('subject_id', $p->deliverables->pluck('id')))
                ->orWhere(fn ($s) => $s->where('subject_type', 'project_milestone')->whereIn('subject_id', $p->milestones->pluck('id')))
                ->orWhere(fn ($s) => $s->where('subject_type', 'project_decision')->whereIn('subject_id', ProjectDecision::where('project_id', $p->id)->select('id')))
                ->orWhere(fn ($s) => $s->where('subject_type', 'project_cost')->whereIn('subject_id', ProjectCost::where('project_id', $p->id)->select('id')))
                ->when($user->can('projects.view_all'), fn ($w) => $w->orWhere(fn ($s) => $s->where('subject_type', 'project_payment')->whereIn('subject_id', ProjectPayment::where('project_id', $p->id)->select('id')))))
            ->latest('id')->limit(40)->get(['id', 'user_id', 'action', 'description', 'created_at']));

        return $user->can('projects.view_all') ? $p : $p->makeHidden(['budget', 'contract_value']);
    }

    public function update(Request $request, int $id)
    {
        $project = $this->projectFor($request, $id);
        $project->update($request->validate([
            'name' => 'required|string|max:255', 'description' => 'nullable|string|max:10000', 'manager_id' => 'required|exists:users,id',
            'start_date' => 'required|date', 'due_date' => 'required|date|after_or_equal:start_date',
            'budget' => 'required|numeric|min:0|max:999999999', 'priority' => 'required|in:low,medium,high,urgent',
        ]));

        return $this->show($request, $id);
    }

    public function status(Request $request, int $id)
    {
        $project = $this->projectFor($request, $id);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(Project::TRANSITIONS))],
            'client_rating' => 'nullable|integer|between:1,5', 'client_feedback' => 'nullable|string|max:5000',
        ]);
        if (! in_array($data['status'], Project::TRANSITIONS[$project->status], true)) {
            $this->refuse('A project cannot move from '.str_replace('_', ' ', $project->status).' to '.str_replace('_', ' ', $data['status']).'.', 'status');
        }
        if ($data['status'] === 'approved') {
            $request->user()->can('engagements.approve') || abort(403, 'You cannot approve projects.');
        }
        $done = $data['status'] === 'completed';
        if ($done) {
            $tasks = $project->tasks()->where('status', '!=', 'done')->count();
            $deliverables = $project->deliverables()->where('status', '!=', 'approved')->count();
            if ($tasks || $deliverables) {
                $this->refuse("Finish the open work first: $tasks task(s) and $deliverables deliverable(s) are outstanding.", 'status');
            }
            if (ProjectDecision::where('project_id', $id)->where('status', 'waiting')->exists()) {
                $this->refuse('The owner still has a decision to answer. Record the answer or withdraw it first.', 'status');
            }
        }
        DB::transaction(function () use ($project, $data, $done) {
            $project->update(['status' => $data['status'], 'completed_at' => $done ? now() : null]
                + ($done ? array_filter(collect($data)->only('client_rating', 'client_feedback')->all()) : []));
            $project->assignments()->with('consultant')->get()->each(fn ($a) => $a->consultant->refreshAvailability());
        });

        return $this->show($request, $id);
    }

    // ---- Team ---------------------------------------------------------------

    public function assign(Request $request, int $id, Onboarding $onboarding)
    {
        $project = $this->projectFor($request, $id);
        $data = $request->validate(['consultant_id' => 'required|exists:consultants,id', 'role' => 'required|string|max:100',
            'allocation' => 'required|integer|between:5,100']);

        DB::transaction(function () use ($request, $project, $data, $onboarding) {
            // Locking the consultant stops two managers over-booking them at once.
            $c = Consultant::lockForUpdate()->findOrFail($data['consultant_id']);
            if ($c->status !== 'active' || in_array($c->availability, ['unavailable', 'suspended'], true)) {
                $this->refuse("{$c->name} is not available for assignments.", 'consultant_id');
            }
            if ($project->assignments()->where('consultant_id', $c->id)->exists()) {
                $this->refuse("{$c->name} is already on this project.", 'consultant_id');
            }
            $free = 100 - (int) $c->activeAssignments()->sum('allocation');
            if ($data['allocation'] > $free) {
                $this->refuse("{$c->name} only has {$free}% of their time free.", 'allocation');
            }
            $a = $project->assignments()->create($data + ['assigned_by' => $request->user()->id]);
            $c->refreshAvailability();
            $onboarding->complete($project->client, 'consultant');
            ActivityLog::record('assigned', $project, "{$c->name} assigned to {$project->name} as {$a->role}");
        });

        return $this->show($request, $id);
    }

    public function unassign(Request $request, int $id, int $assignment)
    {
        $project = $this->projectFor($request, $id);
        $a = $project->assignments()->with('consultant')->findOrFail($assignment);
        DB::transaction(function () use ($project, $a) {
            $a->update(['ended_at' => now()]);
            if ($a->consultant->user_id) {
                $project->tasks()->where('assignee_id', $a->consultant->user_id)->where('status', '!=', 'done')->get()
                    ->each->update(['assignee_id' => null]);
            }
            $a->consultant->refreshAvailability();
            ActivityLog::record('unassigned', $project, "{$a->consultant->name} removed from {$project->name}");
        });

        return $this->show($request, $id);
    }

    // ---- Tasks --------------------------------------------------------------

    public function storeTask(Request $request, int $id)
    {
        $project = $this->projectFor($request, $id);
        $data = $this->taskRules($request, $project);
        $this->started(null, $data);
        $project->tasks()->create($data);

        return $this->show($request, $id);
    }

    public function updateTask(Request $request, int $id, int $task)
    {
        $project = $this->projectFor($request, $id);
        $row = $project->tasks()->findOrFail($task);

        if ($request->user()->can('projects.manage')) {
            $data = $this->taskRules($request, $project);
        } else {
            $this->mustOwn($request, $row);
            $data = $this->settle($request->validate($this->progressRules()));
        }
        $this->started($row, $data);
        $row->update($data);

        return $this->show($request, $id);
    }

    /** Quick status or progress change, open to managers and the task's owner. */
    public function taskProgress(Request $request, int $id, int $task)
    {
        $row = $this->projectFor($request, $id)->tasks()->findOrFail($task);
        if (! $request->user()->can('projects.manage')) {
            $this->mustOwn($request, $row);
        }
        $data = $this->settle($request->validate($this->progressRules()), $row);
        $this->started($row, $data);
        $row->update($data);

        return $this->show($request, $id);
    }

    /** Refuses to begin a task while its stage waits for another one. Work already begun may go on. */
    private function started(?ProjectTask $row, array $data): void
    {
        $stage = array_key_exists('milestone_id', $data) ? $data['milestone_id'] : $row?->milestone_id;
        if ($stage && ($data['status'] ?? 'todo') !== 'todo' && (! $row || $row->status === 'todo' || $row->milestone_id !== (int) $stage)) {
            $this->setup->mayStart((int) $stage);
        }
    }

    public function destroyTask(Request $request, int $id, int $task)
    {
        $this->projectFor($request, $id)->tasks()->findOrFail($task)->delete();

        return $this->show($request, $id);
    }

    private function mustOwn(Request $request, ProjectTask $task): void
    {
        abort_unless($task->assignee_id === $request->user()->id, 403, 'You can only update tasks assigned to you.');
    }

    private function progressRules(): array
    {
        return ['status' => 'sometimes|required|in:todo,in_progress,review,done', 'progress' => 'sometimes|required|integer|between:0,100'];
    }

    /** Status and progress always agree: done means 100% and the reverse. */
    private function settle(array $data, ?ProjectTask $row = null): array
    {
        $status = $data['status'] ?? null;
        if ($status === null && array_key_exists('progress', $data)) {
            $status = $data['progress'] === 100 ? 'done' : ($data['progress'] > 0 && in_array($row?->status, [null, 'todo', 'done'], true) ? 'in_progress' : $row?->status ?? 'todo');
        }
        if ($status) {
            $data['status'] = $status;
            if ($status === 'done') {
                $data['progress'] = 100;
            } elseif ($status === 'todo') {
                $data['progress'] = 0;
            } elseif (($data['progress'] ?? $row?->progress) === 100) {
                $data['progress'] = 90;
            }
            $data['completed_at'] = $status === 'done' ? ($row?->completed_at ?? now()) : null;
        }

        return $data;
    }

    private function taskRules(Request $request, Project $project): array
    {
        $data = $request->validate([
            'title' => 'required|string|max:255', 'description' => 'nullable|string|max:5000', 'priority' => 'required|in:low,medium,high,urgent',
            'start_date' => 'nullable|date', 'due_date' => 'nullable|date|after_or_equal:start_date',
            'milestone_id' => ['nullable', Rule::exists('project_milestones', 'id')->where('project_id', $project->id)],
            'assignee_id' => 'nullable|exists:users,id',
        ] + $this->progressRules());

        if ($data['assignee_id'] ?? null) {
            $onTeam = $project->assignments()->whereHas('consultant', fn ($c) => $c->where('user_id', $data['assignee_id']))->exists();
            if (! $onTeam && ! User::with('role.permissions')->find($data['assignee_id'])->hasPermission('projects.view_all')) {
                $this->refuse('Assign this consultant to the project before giving them tasks.', 'assignee_id');
            }
        }

        return $this->settle($data);
    }

    // ---- Milestones ---------------------------------------------------------

    public function storeMilestone(Request $request, int $id)
    {
        return $this->saveMilestone($request, $id);
    }

    public function updateMilestone(Request $request, int $id, int $milestone)
    {
        return $this->saveMilestone($request, $id, $milestone);
    }

    private function saveMilestone(Request $request, int $id, ?int $milestone = null)
    {
        $project = $this->projectFor($request, $id);
        $row = $milestone ? $project->milestones()->findOrFail($milestone) : null;
        $data = $request->validate([
            'name' => 'required|string|max:255', 'description' => 'nullable|string|max:5000', 'start_date' => 'nullable|date', 'due_date' => 'nullable|date|after_or_equal:start_date',
            'consultant_id' => ['nullable', Rule::exists('consultant_assignments', 'consultant_id')->where('project_id', $project->id)->whereNull('ended_at')],
            'budget' => 'nullable|numeric|min:0|max:99999999999', 'needs_approval' => 'sometimes|boolean',
            'after' => 'sometimes|array', 'after.*' => ['integer', 'distinct', Rule::exists('project_milestones', 'id')->where('project_id', $project->id)],
        ]);
        DB::transaction(function () use ($project, $row, $data) {
            Project::lockForUpdate()->findOrFail($project->id); // two people cannot build a circle between them
            $facts = collect($data)->except('after')->all();
            $row ? $row->update($facts) : $row = $project->milestones()->create($facts);
            if (isset($data['after'])) {
                if ($row->completed_at && ProjectMilestone::whereIn('id', $data['after'])->whereNull('completed_at')->exists()) {
                    $this->refuse('This stage is complete, so it cannot wait for one that is not.', 'after');
                }
                $this->setup->after($row, array_map('intval', $data['after']));
            }
        });

        return $this->show($request, $id);
    }

    public function completeMilestone(Request $request, int $id, int $milestone)
    {
        $this->setup->toggle($this->projectFor($request, $id)->milestones()->findOrFail($milestone), $request->user());

        return $this->show($request, $id);
    }

    public function destroyMilestone(Request $request, int $id, int $milestone)
    {
        $row = $this->projectFor($request, $id)->milestones()->findOrFail($milestone);
        if ($row->costs()->exists() || ProjectPayment::where('milestone_id', $row->id)->exists() || ProjectDecision::where('milestone_id', $row->id)->exists()) {
            $this->refuse('This stage has costs, a planned payment or an owner\'s decision, so it stays on record.');
        }
        $row->delete();

        return $this->show($request, $id);
    }
    // ---- Deliverables -------------------------------------------------------

    public function storeDeliverable(Request $request, int $id)
    {
        $project = $this->projectFor($request, $id);
        $project->deliverables()->create($request->validate([
            'title' => 'required|string|max:255', 'description' => 'nullable|string|max:5000', 'due_date' => 'nullable|date',
            'milestone_id' => ['nullable', Rule::exists('project_milestones', 'id')->where('project_id', $project->id)],
        ]));

        return $this->show($request, $id);
    }

    public function submitDeliverable(Request $request, int $id, int $deliverable, DocumentStore $store)
    {
        $project = $this->projectFor($request, $id);
        $row = $project->deliverables()->findOrFail($deliverable);
        $request->validate(['file' => ['required', ...DocumentStore::fileRules()]]);
        if (! in_array($row->status, ['draft', 'revision_requested'], true)) {
            $this->refuse($row->status === 'approved' ? 'This deliverable is already approved.' : 'This deliverable is already waiting for review.');
        }
        $this->setup->mayStart($row->milestone_id);
        $store->transaction(function () use ($request, $project, $row, $store) {
            $doc = $row->document()->first() ?? $row->document()->create(['title' => $row->title, 'category' => 'deliverable',
                'project_id' => $project->id, 'client_id' => $project->client_id, 'created_by' => $request->user()->id]);
            $store->addVersion($doc, $request->file('file'));
            $row->update(['status' => 'submitted', 'submitted_by' => $request->user()->id, 'submitted_at' => now(), 'review_note' => null]);
            ActivityLog::record('submitted', $row, "Deliverable \"{$row->title}\" submitted for review");
        });

        return $this->show($request, $id);
    }

    public function decideDeliverable(Request $request, int $id, int $deliverable)
    {
        $row = $this->projectFor($request, $id)->deliverables()->findOrFail($deliverable);
        $data = $request->validate(['decision' => 'required|in:approved,revision_requested',
            'note' => 'required_if:decision,revision_requested|nullable|string|max:5000']);
        if ($row->status !== 'submitted') {
            $this->refuse('This deliverable is not waiting for review.');
        }
        $ok = $data['decision'] === 'approved';
        $row->update(['status' => $data['decision'], 'review_note' => $data['note'] ?? null,
            'approved_by' => $ok ? $request->user()->id : null, 'approved_at' => $ok ? now() : null]);

        return $this->show($request, $id);
    }

    public function destroyDeliverable(Request $request, int $id, int $deliverable)
    {
        $row = $this->projectFor($request, $id)->deliverables()->findOrFail($deliverable);
        if ($row->document()->exists()) {
            $this->refuse('Submitted deliverables are kept as part of the project record.');
        }
        $row->delete();

        return $this->show($request, $id);
    }

    public function comment(Request $request, int $id)
    {
        $project = $this->projectFor($request, $id);
        $data = $request->validate(['body' => 'required|string|max:5000',
            'task_id' => ['nullable', Rule::exists('project_tasks', 'id')->where('project_id', $project->id)]]);
        $project->comments()->create($data + ['user_id' => $request->user()->id]);

        return $this->show($request, $id);
    }

    /** What the signed-in person has to do, across all their projects. */
    public function myWork(Request $request)
    {
        $user = $request->user();
        $visible = fn ($q) => $q->visibleTo($user);
        $projects = Project::visibleTo($user)->whereIn('status', Project::OPEN)->withProgress()->with('client:id,name')
            ->when($user->can('projects.view_all'), fn ($q) => $q->where('manager_id', $user->id))->orderBy('due_date')->limit(20)->get();

        return [
            'projects' => $projects->makeHidden(['budget', 'contract_value']),
            'tasks' => ProjectTask::where('assignee_id', $user->id)->where('status', '!=', 'done')->whereHas('project', $visible)
                ->with('project:id,code,name')->orderByRaw('due_date asc nulls last')->limit(50)->get(),
            'completed_tasks' => ProjectTask::where('assignee_id', $user->id)->where('status', 'done')->count(),
            'deliverables' => ProjectDeliverable::whereIn('project_id', $projects->pluck('id'))->where('status', '!=', 'approved')
                ->with('project:id,code,name')->orderByRaw('due_date asc nulls last')->limit(50)->get(),
            'allocation' => $user->consultant ? (int) ConsultantAssignment::where('consultant_id', $user->consultant->id)->whereNull('ended_at')
                ->whereHas('project', fn ($p) => $p->whereIn('status', Project::OPEN))->sum('allocation') : null,
        ];
    }
}
