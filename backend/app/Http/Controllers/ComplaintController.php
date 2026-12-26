<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Complaint;
use App\Models\Consultant;
use App\Models\Visit;
use App\Services\Visits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ComplaintController extends Controller
{
    private const WITH = ['client', 'visit', 'consultant', 'contact', 'assignee', 'recorder'];

    public function index(Request $request)
    {
        $q = Complaint::with(self::WITH)->when($request->status === 'unresolved', fn ($q) => $q->where('status', '!=', 'resolved'))
            ->when($request->status && $request->status !== 'unresolved', fn ($q) => $q->where('status', $request->status))->when($request->kind, fn ($q, $v) => $q->where('kind', $v))
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v));

        return $this->page($request, $this->search($q, $request->search, ['code', 'details'])->orderByRaw("status = 'resolved'")->orderBy('due_at'));
    }

    public function show(int $id)
    {
        return Complaint::with(self::WITH)->findOrFail($id);
    }

    public function store(Request $request, Visits $visits)
    {
        $d = $request->validate(['client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at')], 'kind' => ['required', Rule::in(Complaint::KINDS)], 'severity' => 'required|in:low,medium,high',
            'details' => 'required|string|max:5000', 'visit_id' => ['nullable', Rule::exists('visits', 'id')->where('client_id', $request->client_id)], 'consultant_id' => 'nullable|exists:consultants,id', 'assigned_to' => 'nullable|exists:users,id']);
        if (! empty($d['visit_id'])) {
            $d['consultant_id'] ??= Visit::whereKey($d['visit_id'])->value('consultant_id');
        }
        $c = DB::transaction(function () use ($d, $request, $visits) {
            $c = Complaint::create($d + ['recorded_by' => $request->user()->id]);
            $visits->complaintAlert($c, Client::findOrFail($d['client_id']));

            return $c;
        });

        return response()->json($this->show($c->id), 201);
    }

    public function update(Request $request, int $id)
    {
        $c = Complaint::findOrFail($id);
        $d = $request->validate(['kind' => ['required', Rule::in(Complaint::KINDS)], 'severity' => 'required|in:low,medium,high', 'status' => 'required|in:open,in_progress,resolved', 'assigned_to' => 'nullable|exists:users,id',
            'corrective_action' => 'nullable|string|max:5000', 'resolution' => 'required_if:status,resolved|nullable|string|max:5000', 'follow_up_on' => 'nullable|date'], ['resolution.required_if' => 'Write how this was resolved.']);
        $c->update($d + ['resolved_at' => $d['status'] === 'resolved' ? ($c->resolved_at ?? now()) : null]);

        return $this->show($id);
    }

    /** How each active consultant has done over the last 90 days. */
    public function consultants()
    {
        $from = now()->subDays(90);
        $visits = Visit::where('starts_at', '>=', $from)->whereNotIn('status', ['draft', 'cancelled', 'declined'])
            ->get(['id', 'consultant_id', 'status', 'mode', 'starts_at', 'ends_at', 'checked_in_at', 'checked_out_at', 'confirmed_at', 'outside_site', 'check_in_distance', 'attendance_recorded_by', 'client_rating'])->groupBy('consultant_id');
        $complaints = Complaint::where('created_at', '>=', $from)->whereNotNull('consultant_id')->selectRaw('consultant_id, count(*) as n')->groupBy('consultant_id')->pluck('n', 'consultant_id');

        return Consultant::where('status', 'active')->orderBy('name')->get(['id', 'name', 'title'])->map(function ($c) use ($visits, $complaints) {
            $rows = $visits[$c->id] ?? collect();
            $rated = $rows->whereNotNull('client_rating');

            return ['id' => $c->id, 'name' => $c->name, 'title' => $c->title, 'visits' => $rows->whereIn('status', Visit::DONE)->count(), 'missed' => $rows->where('status', 'missed')->count(),
                'late' => $rows->filter(fn ($v) => in_array('late', $v->flags, true))->count(), 'rating' => $rated->count() ? round($rated->avg('client_rating'), 1) : null, 'ratings' => $rated->count(),
                'low_ratings' => $rated->where('client_rating', '<=', 2)->count(), 'complaints' => (int) ($complaints[$c->id] ?? 0)];
        });
    }
}
