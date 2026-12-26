<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use App\Services\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** What an owner can see and do with their private link. No sign-in, and one project only. */
class ProjectLinkController extends Controller
{
    /** Links stop working this many days after the project ends. */
    private const DAYS = 90;

    public function __construct(private Setup $setup) {}

    public function show(string $token)
    {
        $l = $this->find($token);
        if (! $l->opened_at && ! $this->isStaff()) { // staff looking at the page is not the owner opening it
            $l->update(['opened_at' => now()]);
        }

        return $this->view($l);
    }

    public function answer(Request $request, string $token, int $id)
    {
        $l = $this->find($token);
        $d = $request->validate(SetupController::answerRules());
        if ($l->project->status === 'cancelled') {
            $this->refuse('This project was cancelled.');
        }
        $row = ProjectDecision::where('project_id', $l->project_id)->findOrFail($id);
        $this->clientOnly('Use Record answer on the project.');
        $this->setup->answer($row, $d, $l->contact, 'link');

        return $this->view($this->find($token));
    }

    /** Only files that staff attached to a question for the owner, in the version they were asked about. */
    public function file(string $token, int $id)
    {
        $d = ProjectDecision::where('project_id', $this->find($token)->project_id)->where('status', '!=', 'withdrawn')->with('deliverable.document')->findOrFail($id);
        $v = $d->deliverable?->document?->versions()->where('version', $d->file_version)->first();
        abort_unless($v && Storage::disk('local')->exists($v->path), 404, 'This file is not available.');

        return Storage::disk('local')->download($v->path, $v->original_name, ['Content-Type' => $v->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function find(string $token): ProjectLink
    {
        $l = ProjectLink::where('token_hash', hash('sha256', $token))->with('contact', 'project.client', 'project.manager')->first();
        $p = $l?->project;
        $ended = $p && in_array($p->status, ['completed', 'cancelled'], true) ? ($p->completed_at ?? $p->updated_at) : null;
        abort_if(! $p || $l->contact->erased_at || $ended?->lt(now()->subDays(self::DAYS)), 404, 'This link is not valid any more. Please contact Salons Assured.');

        return $l;
    }

    /** Tasks, comments, what the work costs Salons Assured and anything else internal stay out of this. */
    private function view(ProjectLink $l): array
    {
        /** @var Project $p */
        $p = $l->project;
        $stages = $this->setup->stages($p);
        $decisions = ProjectDecision::where('project_id', $p->id)->where('status', '!=', 'withdrawn')->with('contact')->orderByRaw("status = 'waiting' desc")->orderByRaw('answer_by asc nulls last')->latest('id')->get();

        return ['name' => $l->contact->name, 'business' => $p->client->name, 'project' => $p->name, 'status' => $p->status, 'start_date' => $p->start_date?->toDateString(), 'due_date' => $p->due_date?->toDateString(), 'manager' => $p->manager?->name,
            'progress' => $stages->isEmpty() ? null : (int) round($stages->avg('progress')), 'investment_budget' => $p->investment_budget, 'planned' => (float) $stages->sum('budget'), 'spent' => (float) $stages->sum('spent'),
            'stages' => $stages->map(fn ($s) => collect($s)->only('id', 'name', 'state', 'late', 'start_date', 'due_date', 'responsible', 'progress', 'waits_for', 'budget', 'spent')),
            'decisions' => $decisions->map(fn ($d) => $d->only('id', 'title', 'details', 'options', 'status', 'choice', 'answer_note', 'answered_at') + ['answer_by' => $d->answer_by?->toDateString(), 'late' => $d->late(), 'answered_by' => $d->contact?->name, 'file' => $d->file_version !== null, 'stage' => $stages->firstWhere('id', $d->milestone_id)['name'] ?? null]),
            'payments' => $this->setup->payments($p)->map(fn ($x) => collect($x)->only('id', 'name', 'amount', 'when', 'state')->all() + ['invoice' => $x['invoice'] ? collect($x['invoice'])->except('id')->all() : null])];
    }
}
