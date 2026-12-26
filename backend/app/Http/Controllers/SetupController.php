<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\ClientContact;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use App\Models\ProjectPayment;
use App\Models\Quotation;
use App\Services\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Stages, the owner's budget and decisions, and payments of one project. */
class SetupController extends Controller
{
    public function __construct(private Setup $setup) {}

    public function show(Request $request, int $id)
    {
        $p = $this->projectFor($request, $id)->load('manager');
        $stages = $this->setup->stages($p);
        $out = ['investment_budget' => $p->investment_budget, 'planned' => (float) $stages->sum('budget'), 'spent' => (float) $stages->sum('spent'), 'stages' => $stages,
            'costs' => ProjectCost::where('project_id', $id)->with('creator')->latest('spent_on')->latest('id')->get(),
            'decisions' => ProjectDecision::where('project_id', $id)->with('contact', 'creator', 'recorder', 'deliverable:id,title')->latest('id')->get()->each(fn ($d) => $d->setAttribute('late', $d->late()))];
        if ($stages->isEmpty() && $request->user()->can('projects.manage')) {
            $out['template'] = collect(Setup::TEMPLATE)->map(fn ($s, $key) => ['value' => $key, 'label' => $s[0]])->values();
        }
        // Prices and the owner's links are for the office, not for consultants on the project.
        if ($request->user()->can('projects.view_all')) {
            $out += ['contract_value' => $p->contract_value, 'payments' => $this->setup->payments($p), 'quotation' => $p->engagement_id ? Quotation::where('engagement_id', $p->engagement_id)->first()?->only('id', 'code', 'tax_rate') : null,
                'contacts' => ClientContact::where('client_id', $p->client_id)->whereNull('erased_at')->orderByDesc('is_primary')->orderBy('id')->get(['id', 'name', 'email']),
                'links' => ProjectLink::where('project_id', $id)->with('contact:id,name,email')->orderBy('id')->get()->map(fn ($l) => $l->only('id', 'client_contact_id', 'email_status', 'opened_at') + ['name' => $l->contact->name, 'url' => $request->user()->can('projects.manage') ? $l->url() : null])];
        }

        return $out;
    }

    public function plan(Request $request, int $id)
    {
        $d = $request->validate(['stages' => 'required|array|min:1', 'stages.*' => ['distinct', Rule::in(array_keys(Setup::TEMPLATE))], 'investment_budget' => 'nullable|numeric|min:0|max:99999999999']);
        $this->setup->plan($this->projectFor($request, $id), $d['stages'], $d['investment_budget'] ?? null);

        return $this->show($request, $id);
    }

    public function budget(Request $request, int $id)
    {
        $this->projectFor($request, $id)->update($request->validate(['investment_budget' => 'present|nullable|numeric|min:0|max:99999999999']));

        return $this->show($request, $id);
    }

    // ---- What the owner has spent ----------------------------------------------------

    public function addCost(Request $request, int $id)
    {
        $p = $this->projectFor($request, $id);
        $d = $request->validate(['milestone_id' => ['required', $this->stage($p)], 'description' => 'required|string|max:255', 'supplier' => 'nullable|string|max:255', 'amount' => 'required|numeric|min:0.01|max:99999999999', 'spent_on' => 'required|date|before_or_equal:today']);
        ProjectCost::create($d + ['project_id' => $p->id, 'created_by' => $request->user()->id]);

        return $this->show($request, $id);
    }

    public function removeCost(Request $request, int $id, int $link)
    {
        $row = ProjectCost::where('project_id', $this->projectFor($request, $id)->id)->findOrFail($link);
        abort_unless($request->user()->can('projects.manage') || $row->created_by === $request->user()->id, 403, 'You can only remove costs you recorded.');
        $row->delete();

        return $this->show($request, $id);
    }

    // ---- Decisions ---------------------------------------------------------------------

    public function ask(Request $request, int $id)
    {
        $p = $this->projectFor($request, $id);
        $d = $request->validate(['milestone_id' => ['nullable', $this->stage($p)], 'title' => 'required|string|max:255', 'details' => 'nullable|string|max:5000', 'answer_by' => 'nullable|date|after_or_equal:today',
            'options' => 'nullable|array|min:2|max:8', 'options.*' => 'required|string|max:255|distinct', 'deliverable_id' => ['nullable', Rule::exists('project_deliverables', 'id')->where('project_id', $p->id)]],
            ['options.min' => 'Give at least two options, or none for a simple approval.', 'options.*.distinct' => 'Each option must be different.']);
        $this->setup->ask($p, $d, $request->user());

        return $this->show($request, $id);
    }

    /** For an answer given by phone, in person or on paper. */
    public function answer(Request $request, int $id, int $link)
    {
        $p = $this->projectFor($request, $id);
        $d = $request->validate(self::answerRules() + ['channel' => 'required|in:in_person,phone,email,whatsapp,signed_form', 'client_contact_id' => ['required', Rule::exists('client_contacts', 'id')->where('client_id', $p->client_id)->whereNull('erased_at')]]);
        $this->setup->answer(ProjectDecision::where('project_id', $id)->findOrFail($link), $d, ClientContact::findOrFail($d['client_contact_id']), $d['channel'], $request->user());

        return $this->show($request, $id);
    }

    public static function answerRules(): array
    {
        return ['answer' => 'required|in:approved,changes_requested', 'choice' => 'nullable|string|max:255', 'note' => 'required_if:answer,changes_requested|nullable|string|max:1000'];
    }

    public function withdraw(Request $request, int $id, int $link)
    {
        $this->projectFor($request, $id);
        DB::transaction(function () use ($id, $link) {
            $row = ProjectDecision::where('project_id', $id)->lockForUpdate()->findOrFail($link);
            if ($row->status !== 'waiting') {
                $this->refuse('Only a decision that is still waiting can be withdrawn.');
            }
            $row->update(['status' => 'withdrawn']);
        });

        return $this->show($request, $id);
    }

    // ---- The owner's private page ---------------------------------------------------------

    public function invite(Request $request, int $id)
    {
        $p = $this->projectFor($request, $id);
        $d = $request->validate(['client_contact_id' => ['required', Rule::exists('client_contacts', 'id')->where('client_id', $p->client_id)->whereNull('erased_at')], 'email' => 'required|boolean']);
        $this->setup->invite($p, ClientContact::findOrFail($d['client_contact_id']), $d['email']);

        return $this->show($request, $id);
    }

    public function closeLink(Request $request, int $id, int $link)
    {
        $p = $this->projectFor($request, $id);
        $row = ProjectLink::where('project_id', $id)->with('contact')->findOrFail($link);
        $row->delete();
        ActivityLog::record('link_closed', $p, "{$row->contact->name} can no longer follow {$p->name} by private link");

        return $this->show($request, $id);
    }

    // ---- Payments -----------------------------------------------------------------------------

    public function savePayment(Request $request, int $id, ?int $link = null)
    {
        $p = $this->projectFor($request, $id);
        $row = $link ? ProjectPayment::where('project_id', $id)->with('invoice')->findOrFail($link) : null;
        $this->setup->savePayment($p, $row, $request->validate(['name' => 'required|string|max:200', 'amount' => 'required|numeric|min:1|max:999999999', 'milestone_id' => ['present', 'nullable', $this->stage($p)]]));

        return $this->show($request, $id);
    }

    public function removePayment(Request $request, int $id, int $link)
    {
        $this->projectFor($request, $id);
        $row = ProjectPayment::where('project_id', $id)->with('invoice')->findOrFail($link);
        if ($row->invoiced()) {
            $this->refuse('This payment has an invoice, so it stays on the plan.');
        }
        $row->delete();

        return $this->show($request, $id);
    }

    public function invoice(Request $request, int $id, int $link)
    {
        $this->projectFor($request, $id);
        $d = $request->validate(['invoice_date' => 'required|date', 'due_date' => 'required|date|after_or_equal:invoice_date', 'tax_rate' => 'required|numeric|between:0,100']);
        $this->setup->invoice(ProjectPayment::where('project_id', $id)->findOrFail($link), $d, $request->user());

        return $this->show($request, $id);
    }

    private function stage(Project $p)
    {
        return Rule::exists('project_milestones', 'id')->where('project_id', $p->id);
    }
}
