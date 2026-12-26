<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Expense;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Services\DocumentStore;
use App\Services\Profit;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Company spending, and what is left after it. */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $q = Expense::with('client', 'project', 'creator', 'decider', 'documents.latestVersion')->when($request->status, fn ($q, $v) => $q->where('status', $v))->when($request->category, fn ($q, $v) => $q->where('category', $v));

        return $this->page($request, $this->search($q, $request->search, ['description', 'supplier', 'code', 'reference'])->latest('spent_on')->latest('id'));
    }

    public function store(Request $request, DocumentStore $store)
    {
        $d = $request->validate(['category' => ['required', Rule::in(Expense::CATEGORIES)], 'description' => 'required|string|max:255', 'supplier' => 'nullable|string|max:255', 'amount' => 'required|numeric|min:0.01|max:999999999',
            'spent_on' => 'required|date|before_or_equal:today', 'method' => 'nullable|in:mpesa,bank_transfer,cash,card,other', 'reference' => 'nullable|string|max:100', 'client_id' => 'nullable|exists:clients,id', 'project_id' => 'nullable|exists:projects,id',
            'file' => ['nullable', ...DocumentStore::fileRules()]]);
        if ($d['category'] === 'salaries' && PayrollRun::where('month', substr(Carbon::parse($d['spent_on'])->toDateString(), 0, 7))->where('status', '!=', 'cancelled')->exists()) {
            $this->refuse('Salaries for this month are already counted from payroll.', 'category');
        }
        if (! empty($d['project_id'])) {
            $client = Project::findOrFail($d['project_id'])->client_id;
            if (! empty($d['client_id']) && (int) $d['client_id'] !== $client) {
                $this->refuse('That project belongs to another client.', 'project_id');
            }
            $d['client_id'] = $client;
        }
        $e = $store->transaction(function () use ($request, $d, $store) {
            $e = Expense::create(collect($d)->except('file')->all() + ['created_by' => $request->user()->id]);
            if ($request->file('file')) {
                $doc = Document::create(['title' => "Receipt for {$e->code}", 'category' => 'finance_record', 'owner_type' => 'expense', 'owner_id' => $e->id, 'created_by' => $request->user()->id]);
                $store->addVersion($doc, $request->file('file'));
            }

            return $e;
        });

        return response()->json($e->fresh(), 201);
    }

    public function decide(Request $request, int $id)
    {
        $d = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'required_if:decision,rejected|nullable|string|max:500']);

        return DB::transaction(function () use ($request, $id, $d) {
            $e = Expense::lockForUpdate()->findOrFail($id);
            if ($e->status !== 'pending') {
                $this->refuse('This expense has already been decided.');
            }
            if ($e->created_by === $request->user()->id) {
                $this->refuse('Someone other than the person who recorded this expense must decide.');
            }
            $e->update(['status' => $d['decision'], 'decision_note' => $d['note'] ?? null, 'decided_by' => $request->user()->id, 'decided_at' => now()]);

            return $e;
        });
    }

    public function profit(Request $request, Profit $profit)
    {
        $d = $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'by' => ['nullable', Rule::in(Profit::BY)]]);
        $to = CarbonImmutable::parse($d['to'] ?? 'today');
        $from = CarbonImmutable::parse($d['from'] ?? $to->startOfYear());

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'by' => $d['by'] ?? 'client', 'summary' => $profit->summary($from, $to), 'months' => $profit->months($from, $to), 'rows' => $profit->breakdown($d['by'] ?? 'client', $from, $to)];
    }
}
