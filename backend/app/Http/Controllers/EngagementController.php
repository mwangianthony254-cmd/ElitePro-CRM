<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Engagement;
use App\Models\Project;
use App\Services\Onboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EngagementController extends Controller
{
    private const WITH = ['client:id,code,name', 'serviceCategory:id,name', 'creator', 'decider', 'project:id,engagement_id,code,name,status'];

    public function index(Request $request)
    {
        $q = Engagement::with(self::WITH)
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->service_category_id, fn ($q, $v) => $q->where('service_category_id', $v))
            ->when($request->search, fn ($q, $v) => $q->where(fn ($w) => $w->where('title', 'ilike', "%$v%")
                ->orWhere('code', 'ilike', "%$v%")->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', "%$v%"))));

        return $this->page($request, $q->latest('id'));
    }

    public function store(Request $request)
    {
        $e = Engagement::create($this->rules($request) + ['created_by' => $request->user()->id]);

        return response()->json($e->refresh()->load(self::WITH), 201);
    }

    public function update(Request $request, Engagement $engagement)
    {
        if (! in_array($engagement->status, ['draft', 'rejected'], true)) {
            $this->refuse('Only draft or rejected engagements can be edited.');
        }
        $engagement->update($this->rules($request) + ['status' => 'draft']);

        return $engagement->load(self::WITH);
    }

    public function submit(Engagement $engagement)
    {
        if ($engagement->status !== 'draft') {
            $this->refuse('Only a draft can be submitted for approval.');
        }
        $engagement->update(['status' => 'pending_approval']);

        return $engagement->load(self::WITH);
    }

    public function decide(Request $request, Engagement $engagement, Onboarding $onboarding)
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'required_if:decision,rejected|nullable|string|max:1000']);
        if ($engagement->status !== 'pending_approval') {
            $this->refuse('This engagement is not waiting for approval.');
        }
        DB::transaction(function () use ($request, $engagement, $data, $onboarding) {
            $engagement->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null]);
            if ($data['decision'] === 'approved') {
                $onboarding->complete($engagement->client, 'proposal');
            }
        });
        ActivityLog::record($data['decision'], $engagement, "Engagement {$engagement->code} {$data['decision']}");

        return $engagement->load(self::WITH);
    }

    public function convert(Request $request, Engagement $engagement, Onboarding $onboarding)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255', 'manager_id' => 'required|exists:users,id',
            'start_date' => 'required|date', 'due_date' => 'required|date|after_or_equal:start_date',
            'budget' => 'required|numeric|min:0|max:999999999', 'priority' => 'required|in:low,medium,high,urgent',
        ]);

        return DB::transaction(function () use ($engagement, $data, $onboarding) {
            $engagement = Engagement::lockForUpdate()->findOrFail($engagement->id);
            if ($engagement->status !== 'approved') {
                $this->refuse($engagement->status === 'converted' ? 'This engagement already has a project.' : 'Only an approved engagement can become a project.');
            }
            $project = Project::create($data + ['engagement_id' => $engagement->id, 'client_id' => $engagement->client_id,
                'service_category_id' => $engagement->service_category_id, 'description' => $engagement->scope,
                'contract_value' => $engagement->contract_value, 'status' => 'not_started']);
            $engagement->update(['status' => 'converted']);
            $onboarding->complete($engagement->client, 'project');

            return response()->json($project->fresh(), 201);
        });
    }

    private function rules(Request $request): array
    {
        return $request->validate([
            'client_id' => 'required|exists:clients,id', 'service_category_id' => 'required|exists:service_categories,id',
            'title' => 'required|string|max:255', 'scope' => 'nullable|string|max:10000',
            'contract_value' => 'required|numeric|min:0|max:999999999',
            'proposed_start' => 'nullable|date', 'proposed_end' => 'nullable|date|after_or_equal:proposed_start',
        ]);
    }
}
