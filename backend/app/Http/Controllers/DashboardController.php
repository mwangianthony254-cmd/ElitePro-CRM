<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\Engagement;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Project;
use App\Models\ProjectDeliverable;
use App\Models\ProjectTask;
use App\Services\SalesTargets;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SalesTargets $targets)
    {
        $f = $request->validate([
            'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'service_category_id' => 'nullable|integer',
            'manager_id' => 'nullable|integer', 'department_id' => 'nullable|integer',
        ]);
        $user = $request->user();
        $to = CarbonImmutable::parse($f['to'] ?? 'today')->endOfDay();
        $from = CarbonImmutable::parse($f['from'] ?? $to->subMonths(11)->startOfMonth())->startOfDay();
        $period = [$from, $to];

        // Project filters also narrow money, which belongs to a project through its invoice.
        $project = fn ($q) => $q
            ->when($f['service_category_id'] ?? null, fn ($q, $v) => $q->where('service_category_id', $v))
            ->when($f['manager_id'] ?? null, fn ($q, $v) => $q->where('manager_id', $v))
            ->when($f['department_id'] ?? null, fn ($q, $v) => $q->whereIn('manager_id', fn ($s) => $s->select('id')->from('users')->where('department_id', $v)));
        $filtered = array_filter([$f['service_category_id'] ?? null, $f['manager_id'] ?? null, $f['department_id'] ?? null]);
        $projects = fn () => Project::query()->tap($project);
        $leads = fn () => Lead::query()->when($f['service_category_id'] ?? null, fn ($q, $v) => $q->where('service_category_id', $v));
        $clients = fn () => Client::whereNotIn('status', Client::PROSPECT)->when($filtered, fn ($q) => $q->whereHas('projects', $project));

        $months = collect();
        for ($m = $from->startOfMonth(); $m <= $to && $months->count() < 36; $m = $m->addMonth()) {
            $months->push($m->format('Y-m'));
        }
        $monthly = fn ($q, string $column, string $value = 'count(*)') => $q->whereBetween($column, $period)
            ->selectRaw("to_char($column, 'YYYY-MM') as month, $value as value")->groupBy('month')->pluck('value', 'month');

        $won = $leads()->where('stage', 'won')->whereBetween('closed_at', $period)->count();
        $lost = $leads()->where('stage', 'lost')->whereBetween('closed_at', $period)->count();
        $byStatus = $projects()->selectRaw('status, count(*) as value')->groupBy('status')->pluck('value', 'status');
        $rating = $projects()->whereNotNull('client_rating')->whereBetween('completed_at', $period);

        $out = [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'kpis' => [
                'total_clients' => $clients()->count(),
                'active_clients' => $clients()->where('status', 'active')->count(),
                'new_leads' => $leads()->whereBetween('created_at', $period)->count(),
                'active_projects' => ($byStatus['in_progress'] ?? 0) + ($byStatus['under_review'] ?? 0),
                'completed_projects' => $projects()->where('status', 'completed')->whereBetween('completed_at', $period)->count(),
                'pending_projects' => collect(['draft', 'pending_approval', 'approved', 'not_started'])->sum(fn ($s) => $byStatus[$s] ?? 0),
                'delayed_projects' => $projects()->whereIn('status', Project::OPEN)->whereDate('due_date', '<', today())->count(),
                'active_consultants' => Consultant::where('status', 'active')->count(),
                'pending_consultants' => Consultant::whereIn('status', ['applicant', 'approved'])->count(),
                'client_satisfaction' => ($avg = (clone $rating)->avg('client_rating')) ? round($avg, 1) : null,
                'ratings_count' => (clone $rating)->count(),
                'lead_conversion' => $won + $lost ? (int) round(100 * $won / ($won + $lost)) : null,
            ],
            'projects_by_status' => $byStatus,
            'projects_by_service' => $projects()->join('service_categories as s', 's.id', '=', 'projects.service_category_id')
                ->selectRaw('s.name, count(*) as value')->groupBy('s.name')->orderByDesc('value')->get()->map->only('name', 'value'),
            'workload' => Consultant::where('status', 'active')->withSum('activeAssignments as allocation', 'allocation')
                ->orderBy('name')->limit(20)->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'value' => (int) $c->allocation]),
        ];
        $newClients = $monthly($clients(), 'client_since');
        $newLeads = $monthly($leads(), 'created_at');
        $out['acquisition'] = $months->map(fn ($m) => ['month' => $m, 'clients' => (int) ($newClients[$m] ?? 0), 'leads' => (int) ($newLeads[$m] ?? 0)]);

        // Targets cover the whole company and year, so the filters above do not apply to them.
        $out['my_target'] = $targets->own($user, $to->year);

        if ($user->can('finance.view')) {
            $out['target'] = $targets->company($to->year);
            $payments = fn () => Payment::query()->when($filtered, fn ($q) => $q->whereHas('invoice.project', $project));
            $invoices = fn () => Invoice::whereNull('voided_at')->when($filtered, fn ($q) => $q->whereHas('project', $project));
            $due = fn ($q) => (float) $q->selectRaw('coalesce(sum(total - (select coalesce(sum(amount), 0) from payments where payments.invoice_id = invoices.id)), 0) as due')->value('due');
            $revenue = $monthly($payments(), 'paid_on', 'sum(amount)');
            $out['kpis'] += [
                'total_revenue' => (float) $payments()->whereBetween('paid_on', $period)->sum('amount'),
                'monthly_revenue' => (float) $payments()->whereBetween('paid_on', [today()->startOfMonth(), today()->endOfDay()])->sum('amount'),
                // The same days of last month, so a part month is compared fairly.
                'previous_monthly_revenue' => (float) $payments()->whereBetween('paid_on', [today()->subMonthNoOverflow()->startOfMonth(), today()->subMonthNoOverflow()->endOfDay()])->sum('amount'),
                'outstanding' => $due($invoices()),
                'overdue' => $due($invoices()->whereDate('due_date', '<', today())),
            ];
            $out['revenue'] = $months->map(fn ($m) => ['month' => $m, 'value' => (float) ($revenue[$m] ?? 0)]);
            $out['revenue_by_service'] = $payments()->whereBetween('paid_on', $period)
                ->join('invoices as i', 'i.id', '=', 'payments.invoice_id')->leftJoin('projects as p', 'p.id', '=', 'i.project_id')
                ->leftJoin('service_categories as s', 's.id', '=', 'p.service_category_id')
                ->selectRaw("coalesce(s.name, 'Not linked to a project') as name, sum(payments.amount) as value")->groupByRaw('1')->orderByDesc('value')
                ->get()->map(fn ($r) => ['name' => $r->name, 'value' => (float) $r->value]);
        }

        if ($user->can('leads.view')) {
            $created = $leads()->whereBetween('created_at', $period)->selectRaw('stage, count(*) as value')->groupBy('stage')->pluck('value', 'stage');
            $out['lead_outcomes'] = ['won' => (int) ($created['won'] ?? 0), 'lost' => (int) ($created['lost'] ?? 0), 'open' => (int) $created->except(['won', 'lost'])->sum()];
            $out['pipeline'] = Lead::pipeline($leads, $period);
        }

        $out['deadlines'] = ProjectTask::where('status', '!=', 'done')->whereNotNull('due_date')->whereDate('due_date', '<=', today()->addDays(14))
            ->whereHas('project', fn ($q) => $q->whereIn('status', Project::OPEN)->tap($project))
            ->with('project:id,code,name', 'assignee')->orderBy('due_date')->limit(8)->get();

        $out['approvals'] = [
            'engagements' => $user->can('engagements.approve') ? Engagement::where('status', 'pending_approval')->with('client:id,name')->limit(10)->get(['id', 'code', 'title', 'client_id']) : [],
            'deliverables' => $user->can('deliverables.approve') ? ProjectDeliverable::where('status', 'submitted')->with('project:id,name')->limit(10)->get(['id', 'title', 'project_id']) : [],
        ];
        $out['follow_ups'] = $user->can('leads.view') ? Lead::whereNotIn('stage', ['won', 'lost'])->whereDate('next_follow_up', '<=', today())
            ->with('assignee')->orderBy('next_follow_up')->limit(8)->get() : [];
        $out['expiring_documents'] = $user->can('documents.view') ? Document::visibleTo($user)->whereDate('expires_at', '<=', today()->addDays(30))->count() : 0;

        // Only show activity about records this person is allowed to open.
        $types = collect(['client' => 'clients.view', 'lead' => 'leads.view', 'project' => 'projects.view_all', 'project_deliverable' => 'projects.view_all',
            'engagement' => 'engagements.view', 'assessment' => 'assessments.view', 'consultant' => 'consultants.view', 'invoice' => 'finance.view', 'payment' => 'finance.view'])
            ->filter(fn ($permission) => $user->can($permission))->keys();
        $out['activity'] = ActivityLog::with('user')->whereIn('subject_type', $types)->latest()->latest('id')->limit(12)
            ->get(['id', 'user_id', 'action', 'subject_type', 'subject_id', 'description', 'created_at']);

        return $out;
    }
}
