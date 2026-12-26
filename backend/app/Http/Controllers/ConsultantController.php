<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Consultant;
use App\Models\ProjectTask;
use App\Models\Role;
use App\Models\User;
use App\Services\Onboarding;
use App\Support\Kenya;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ConsultantController extends Controller
{
    public const FEE_UNITS = ['hour', 'session', 'day', 'month', 'project'];

    private const SENSITIVE = ['national_id', 'references', 'address', 'kra_pin', 'tax_certificate_expires_on'];

    public function index(Request $request)
    {
        $q = Consultant::with('specialisations:id,name')
            ->withSum('activeAssignments as allocation', 'allocation')->withCount('activeAssignments as projects_count')
            ->withCount(['onboardingSteps as steps_done' => fn ($s) => $s->whereNotNull('completed_at'), 'onboardingSteps as steps_total'])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v), fn ($q) => $q->where('status', '!=', 'erased'))
            ->when($request->county, fn ($q, $v) => $q->where(fn ($w) => $w->where('county', $v)->orWhereJsonContains('counties_served', $v)))
            ->when($request->availability, fn ($q, $v) => $q->where('availability', $v))
            ->when($request->specialisation_id, fn ($q, $v) => $q->whereHas('specialisations', fn ($s) => $s->whereKey($v)));

        return $this->page($request, $this->search($q, $request->search, ['name', 'code', 'title', 'email', 'county'])->orderBy('name'));
    }

    public function show(Request $request, Consultant $consultant)
    {
        $consultant->load('specialisations:id,name', 'onboardingSteps.completedBy', 'interviews.interviewer',
            'assignments.project:id,code,name,status,client_rating,due_date,completed_at');
        if ($request->user()->can('consultants.view_sensitive')) {
            $consultant->makeVisible(self::SENSITIVE);
        }
        $consultant->setAttribute('allocation', (int) $consultant->activeAssignments()->sum('allocation'));

        return $consultant->setAttribute('performance', $this->performance($consultant));
    }

    public function store(Request $request, Onboarding $onboarding)
    {
        $data = $this->rules($request);

        return DB::transaction(function () use ($request, $data, $onboarding) {
            $c = Consultant::create(collect($data)->except('specialisation_ids')->all());
            $c->specialisations()->sync($data['specialisation_ids']);
            $onboarding->start($c);
            $onboarding->complete($c, 'application');

            return response()->json($this->show($request, $c->fresh()), 201);
        });
    }

    public function update(Request $request, Consultant $consultant)
    {
        $data = $this->rules($request, $consultant);
        if (! $request->user()->can('consultants.view_sensitive')) {
            $data = array_diff_key($data, array_flip(self::SENSITIVE));
        }
        DB::transaction(function () use ($consultant, $data) {
            $consultant->update(collect($data)->except('specialisation_ids')->all());
            $consultant->specialisations()->sync($data['specialisation_ids']);
        });

        return $this->show($request, $consultant->fresh());
    }

    public function step(Request $request, Consultant $consultant, string $key, Onboarding $onboarding)
    {
        $data = $request->validate(['note' => 'nullable|string|max:500']);
        $onboarding->completeManually($consultant, $key, $data['note'] ?? null);

        return $this->show($request, $consultant->fresh());
    }

    public function interview(Request $request, Consultant $consultant, Onboarding $onboarding)
    {
        $data = $request->validate(['scheduled_at' => 'required|date', 'channel' => 'required|in:in_person,phone,video', 'interviewer_id' => 'required|exists:users,id']);
        $onboarding->requireReached($consultant, 'interview');
        $consultant->interviews()->create($data);
        $onboarding->complete($consultant, 'interview');

        return $this->show($request, $consultant->fresh());
    }

    public function evaluate(Request $request, Consultant $consultant, int $interview, Onboarding $onboarding)
    {
        $data = $request->validate(['score' => 'required|integer|between:1,10', 'evaluation' => 'required|string|max:5000',
            'recommendation' => 'required|in:hire,hold,reject']);
        $consultant->interviews()->findOrFail($interview)->update($data);
        $onboarding->complete($consultant, 'evaluation');

        return $this->show($request, $consultant->fresh());
    }

    public function decide(Request $request, Consultant $consultant, Onboarding $onboarding)
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'required_if:decision,rejected|nullable|string|max:500']);
        if ($consultant->status !== 'applicant') {
            $this->refuse('A decision has already been made on this application.');
        }
        if ($data['decision'] === 'approved') {
            $onboarding->requireReached($consultant, 'decision');
        }
        DB::transaction(function () use ($consultant, $data, $onboarding) {
            $consultant->update(['status' => $data['decision']]);
            if ($data['decision'] === 'approved') {
                $onboarding->complete($consultant, 'decision', $data['note'] ?? null);
            }
            ActivityLog::record($data['decision'], $consultant, "{$consultant->name} {$data['decision']} as a consultant", ['note' => $data['note'] ?? null]);
        });

        return $this->show($request, $consultant->fresh());
    }

    /** Creates the sign-in account and emails a link to choose a password. */
    public function activate(Request $request, Consultant $consultant, Onboarding $onboarding)
    {
        $onboarding->requireReached($consultant, 'activation');
        if ($consultant->user_id) {
            $this->refuse('This consultant already has an account.');
        }
        if (User::withTrashed()->where('email', $consultant->email)->exists()) {
            $this->refuse('Another account already uses this email address.');
        }
        $user = DB::transaction(function () use ($consultant, $onboarding) {
            $user = User::create(['name' => $consultant->name, 'email' => $consultant->email, 'phone' => $consultant->phone,
                'password' => Str::random(40), 'role_id' => Role::where('key', 'consultant')->value('id')]);
            $consultant->update(['user_id' => $user->id, 'status' => 'active', 'availability' => 'available']);
            $onboarding->complete($consultant, 'activation');
            $onboarding->complete($consultant, 'available');

            return $user;
        });
        Password::sendResetLink(['email' => $user->email]);

        return $this->show($request, $consultant->fresh());
    }

    public function availability(Request $request, Consultant $consultant)
    {
        $data = $request->validate(['availability' => 'required|in:available,unavailable,suspended']);
        if ($consultant->status !== 'active') {
            $this->refuse('Finish onboarding before setting availability.');
        }
        $consultant->update($data);
        $consultant->refreshAvailability();

        return $this->show($request, $consultant->fresh());
    }

    private function performance(Consultant $c): array
    {
        $projects = $c->assignments->pluck('project')->filter()->unique('id');
        $completed = $projects->where('status', 'completed');
        $tasks = $c->user_id ? ProjectTask::where('assignee_id', $c->user_id)->where('status', 'done')->get(['due_date', 'completed_at']) : collect();
        $dated = $tasks->whereNotNull('due_date');
        $rated = $completed->whereNotNull('client_rating');

        return [
            'projects_completed' => $completed->count(),
            'tasks_completed' => $tasks->count(),
            'on_time' => $dated->count() ? (int) round(100 * $dated->filter(fn ($t) => $t->completed_at->lte($t->due_date->copy()->endOfDay()))->count() / $dated->count()) : null,
            'average_rating' => $rated->count() ? round($rated->avg('client_rating'), 1) : null,
        ];
    }

    private function rules(Request $request, ?Consultant $c = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:255', 'email' => ['required', 'email', 'max:255', Rule::unique('consultants')->ignore($c)],
            'phone' => 'required|string|max:30', 'national_id' => 'nullable|string|max:30', 'county' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255', 'title' => 'required|string|max:255', 'qualifications' => 'nullable|string|max:5000',
            'certifications' => 'nullable|string|max:5000', 'years_experience' => 'nullable|integer|between:0,60',
            'experience' => 'nullable|string|max:10000', 'references' => 'nullable|string|max:5000',
            'portfolio_url' => 'nullable|url:http,https|max:255',
            'counties_served' => 'nullable|array', 'counties_served.*' => ['distinct', Rule::in(Kenya::COUNTIES)],
            'expected_fee' => 'nullable|numeric|min:0|max:9999999', 'fee_unit' => ['nullable', 'required_with:expected_fee', Rule::in(self::FEE_UNITS)],
            'kra_pin' => ['nullable', 'regex:/^[A-Za-z]\d{9}[A-Za-z]$/'], 'tax_certificate_expires_on' => 'nullable|date',
            'specialisation_ids' => 'required|array|min:1', 'specialisation_ids.*' => 'exists:specialisations,id',
        ]);
    }
}
