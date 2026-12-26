<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Quotation;
use App\Services\Quotations;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QuotationController extends Controller
{
    private const WITH = ['client:id,code,name', 'lead:id,code,business_name,contact_name,email', 'contact:id,name,email', 'serviceCategory:id,name', 'creator'];

    public function __construct(private Quotations $quotations) {}

    public function index(Request $request)
    {
        $today = today()->toDateString();
        $q = Quotation::with(self::WITH)
            ->when($request->status === 'expired', fn ($q) => $q->whereIn('status', Quotation::WAITING)->where('valid_until', '<', $today))
            ->when($request->status && $request->status !== 'expired', fn ($q) => $q->where('status', $request->status)->when(in_array($request->status, Quotation::WAITING, true), fn ($w) => $w->where('valid_until', '>=', $today)))
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->search, fn ($q, $v) => $q->where(fn ($w) => $w->where('code', 'ilike', "%$v%")->orWhere('title', 'ilike', "%$v%")
                ->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', "%$v%"))->orWhereHas('lead', fn ($l) => $l->where('business_name', 'ilike', "%$v%"))));

        return $this->page($request, $q->latest('id'));
    }

    /** Figures above the list. Answers count for the last 12 months. */
    public function summary()
    {
        $sent = fn () => Quotation::whereIn('status', Quotation::WAITING)->where('valid_until', '>=', today()->toDateString());
        $answered = fn (string $s) => Quotation::where('status', $s)->where('answered_at', '>=', now()->subYear());
        [$yes, $no] = [$answered('accepted')->count(), $answered('declined')->count()];

        return ['waiting' => $sent()->count(), 'waiting_value' => (float) $sent()->sum(DB::raw('subtotal - discount')), 'to_approve' => Quotation::where('status', 'pending_approval')->count(),
            'accepted' => $yes, 'accepted_value' => (float) $answered('accepted')->sum(DB::raw('subtotal - discount')), 'rate' => $yes + $no ? (int) round(100 * $yes / ($yes + $no)) : null];
    }

    /** Who a quotation can be for, and the terms used last time. */
    public function options()
    {
        return ['clients' => Client::with(['contacts' => fn ($q) => $q->whereNull('erased_at')->orderByDesc('is_primary')->select('id', 'client_id', 'name', 'email')])->orderBy('name')->get(['id', 'name']),
            'leads' => Lead::whereNull('client_id')->whereNull('erased_at')->where('stage', '!=', 'lost')->orderBy('business_name')->get(['id', 'business_name', 'contact_name', 'service_category_id', 'enquiry']),
            'terms' => Quotation::whereNotNull('terms')->latest('id')->value('terms')];
    }

    public function show(Request $request, int $id)
    {
        $q = Quotation::with([...self::WITH, 'items', 'preparer', 'decider', 'recorder', 'engagement:id,code,title,status', 'engagement.project:id,engagement_id,name', 'replaces:id,code', 'replacement', 'invoices' => fn ($i) => $i->withSum('payments as paid', 'amount')])->findOrFail($id);
        $u = $request->user();
        if (! $u->can('finance.view')) {
            $q->invoices->each->makeHidden('paid');
        }

        return $q->makeHidden('replacement')->toArray() + ['net' => $q->net(), 'recipient' => $q->recipient(), 'business' => $q->business(), 'remaining' => $this->quotations->remaining($q), 'actions' => $this->quotations->actions($u, $q),
            'replaced_by' => $q->replacement?->only('id', 'code'), 'url' => $u->can('quotations.manage') && in_array($q->status, [...Quotation::WAITING, 'accepted'], true) ? $q->url() : null];
    }

    public function store(Request $request)
    {
        $d = $this->rules($request);

        return response()->json($this->show($request, $this->quotations->save(null, $d, $request->user())->id), 201);
    }

    public function update(Request $request, int $id)
    {
        $d = $this->rules($request, Quotation::findOrFail($id));

        return $this->act($request, $id, 'edit', fn ($q) => $this->quotations->save($q, $d, $request->user()));
    }

    public function submit(Request $request, int $id)
    {
        return $this->act($request, $id, 'submit', fn ($q) => $this->quotations->submit($q));
    }

    public function decide(Request $request, int $id)
    {
        $d = $request->validate(['decision' => 'required|in:approved,returned', 'note' => 'required_if:decision,returned|nullable|string|max:1000']);

        return $this->act($request, $id, 'decide', fn ($q) => $this->quotations->decide($q, $d['decision'] === 'approved', $d['note'] ?? null, $request->user()));
    }

    public function send(Request $request, int $id)
    {
        $d = $request->validate(['email' => 'required|boolean']);

        return $this->act($request, $id, 'send', fn ($q) => $this->quotations->send($q, $d['email']));
    }

    /** For an answer given by phone, in person or on paper. */
    public function answer(Request $request, int $id)
    {
        $d = $request->validate(['answer' => 'required|in:accepted,changes_requested,declined', 'channel' => 'required|in:in_person,phone,email,whatsapp,signed_form', 'name' => 'required|string|max:255', 'note' => 'required_unless:answer,accepted|nullable|string|max:1000']);

        return $this->act($request, $id, 'answer', fn ($q) => $this->quotations->answer($q, $d['answer'], $d['name'], $d['note'] ?? null, $d['channel'], $request->user()));
    }

    public function revise(Request $request, int $id)
    {
        $new = null;
        $this->act($request, $id, 'revise', function ($q) use ($request, &$new) {
            $new = $this->quotations->revise($q, $request->user());
        });

        return response()->json($this->show($request, $new->id), 201);
    }

    public function withdraw(Request $request, int $id)
    {
        $d = $request->validate(['reason' => 'required|string|max:500']);

        return $this->act($request, $id, 'withdraw', fn ($q) => $this->quotations->withdraw($q, $d['reason']));
    }

    public function engagement(Request $request, int $id)
    {
        return $this->act($request, $id, 'engagement', fn ($q) => $this->quotations->engagement($q, $request->user()));
    }

    public function invoice(Request $request, int $id)
    {
        $d = $request->validate(['percent' => 'required|numeric|gt:0|max:100', 'invoice_date' => 'required|date', 'due_date' => 'required|date|after_or_equal:invoice_date']);

        return $this->act($request, $id, 'invoice', fn ($q) => $this->quotations->invoice($q, (float) $d['percent'], $d['invoice_date'], $d['due_date'], $request->user()));
    }

    public function pdf(int $id)
    {
        $q = Quotation::findOrFail($id);
        ActivityLog::record('exported', $q, "Quotation {$q->code} downloaded");

        return self::document($q);
    }

    public static function document(Quotation $q)
    {
        $q->load('items', 'client', 'lead', 'contact', 'serviceCategory');

        return Pdf::loadView('pdf.quotation', ['q' => $q, 'company' => config('sak.company')])->setPaper('a4')->download("quotation-{$q->code}.pdf");
    }

    private function rules(Request $request, ?Quotation $q = null): array
    {
        $client = $q ? $q->client_id : $request->input('client_id');

        return $request->validate(($q ? [] : [
            'client_id' => ['nullable', 'required_without:lead_id', 'prohibits:lead_id', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'lead_id' => ['nullable', Rule::exists('leads', 'id')->whereNull('deleted_at')->whereNull('erased_at')->whereNull('client_id')->whereNot('stage', 'lost')],
        ]) + [
            'client_contact_id' => ['nullable', Rule::requiredIf((bool) $client), Rule::exists('client_contacts', 'id')->where('client_id', $client ?? 0)->whereNull('erased_at')],
            'service_category_id' => 'required|exists:service_categories,id', 'title' => 'required|string|max:255', 'scope' => 'nullable|string|max:10000', 'terms' => 'nullable|string|max:5000',
            'valid_until' => 'required|date|after_or_equal:today|before:'.today()->addYear()->toDateString(), 'tax_rate' => 'required|numeric|between:0,100', 'discount' => 'nullable|numeric|min:0|max:999999999', 'deposit_percent' => 'nullable|numeric|gt:0|max:100',
            'items' => 'required|array|min:1|max:100', 'items.*.description' => 'required|string|max:255', 'items.*.quantity' => 'required|numeric|min:0.01|max:99999', 'items.*.unit_price' => 'required|numeric|min:0|max:999999999',
        ], ['client_contact_id.required' => 'Choose who at the business it is for. Add a contact on the client page if there is none.', 'client_id.required_without' => 'Choose a client or an enquiry.']);
    }

    private function act(Request $request, int $id, string $action, callable $work)
    {
        DB::transaction(function () use ($request, $id, $action, $work) {
            $q = Quotation::lockForUpdate()->findOrFail($id);
            if (! in_array($action, $this->quotations->actions($request->user(), $q), true)) {
                $this->refuse($action === 'decide' && $q->status === 'pending_approval' ? 'Someone other than the person who prepared this quotation must approve it.' : 'This step is not open now. Refresh the page to see where the quotation stands.');
            }
            $work($q);
        });

        return $this->show($request, $id);
    }
}
