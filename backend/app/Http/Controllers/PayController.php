<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Consultant;
use App\Models\Earning;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\PayAgreement;
use App\Models\Payout;
use App\Models\Project;
use App\Models\TaxCategory;
use App\Models\User;
use App\Services\Inbox;
use App\Services\Pay;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Agreements, earnings and payments to consultants. */
class PayController extends Controller
{
    private const PAYOUT = ['consultant:id,name,code,user_id', 'preparer', 'approver', 'payer', 'taxCategory:id,name', 'remittance:id,code,reference,paid_on'];

    public function __construct(private Pay $pay) {}

    // ---- Overview and forms ----------------------------------------------------------

    /** Every consultant who is active or owed something, with what is owed and what stops a payment. */
    public function consultants()
    {
        $stages = Earning::whereNotNull('consultant_id')->selectRaw('consultant_id, '.Earning::stageSql().' as stage, sum(amount) as value')->groupByRaw('1, 2')->get()->groupBy('consultant_id');

        return Consultant::with('taxCategory')->where(fn ($q) => $q->where('status', 'active')->orWhereIn('id', $stages->keys()))->orderBy('name')->get()->map(fn ($c) => [
            'id' => $c->id, 'name' => $c->name, 'code' => $c->code, 'problem' => $this->pay->problem($c), 'tax_category' => $c->taxCategory?->name,
            'certificate_expires_on' => $c->tax_certificate_expires_on?->toDateString(), 'pay_method' => $c->pay_method,
        ] + collect(['earned', 'waiting', 'payable', 'scheduled', 'paid'])->mapWithKeys(fn ($s) => [$s => (float) ($stages->get($c->id)?->firstWhere('stage', $s)?->value ?? 0)])->all());
    }

    public function options()
    {
        return [
            'consultants' => Consultant::whereIn('status', ['active', 'approved'])->orderBy('name')->get(['id', 'name']),
            'staff' => User::where('active', true)->whereHas('role', fn ($r) => $r->where('key', '!=', 'consultant'))->orderBy('name')->get(['id', 'name']),
            'clients' => Client::orderBy('name')->get(['id', 'name']),
            'projects' => Project::orderBy('name')->get(['id', 'name', 'client_id']),
            'invoices' => Invoice::whereNull('voided_at')->latest('id')->get(['id', 'code', 'client_id']),
            'tax_categories' => TaxCategory::where('active', true)->orderBy('id')->get(['id', 'name']),
        ];
    }

    /** The parts of a consultant's file that finance needs, and nothing else. */
    public function profile(Consultant $consultant)
    {
        return $consultant->makeVisible(['kra_pin', 'tax_certificate_expires_on', 'pay_account'])->only('id', 'name', 'code', 'kra_pin', 'tax_residency', 'engagement_type', 'tax_category_id', 'tax_certificate_expires_on', 'pay_method', 'pay_account')
            + ['summary' => $this->pay->summary('consultant_id', $consultant->id)];
    }

    public function saveProfile(Request $request, Consultant $consultant, Inbox $inbox)
    {
        $d = $request->validate(['kra_pin' => ['nullable', 'regex:/^[A-Za-z]\d{9}[A-Za-z]$/'], 'tax_residency' => 'nullable|in:resident,eac,non_resident', 'engagement_type' => 'nullable|in:consultancy,training,management,technical',
            'tax_category_id' => ['nullable', Rule::exists('tax_categories', 'id')->where('active', true)], 'tax_certificate_expires_on' => 'nullable|date',
            'pay_method' => 'nullable|in:mpesa,bank_transfer', 'pay_account' => 'nullable|required_with:pay_method|string|max:255']);
        $moved = ($d['pay_account'] ?? null) !== $consultant->pay_account || ($d['pay_method'] ?? null) !== $consultant->pay_method;
        $consultant->update($d);
        if ($moved && $consultant->user_id) {
            // So that nobody can quietly send someone's money elsewhere.
            $inbox->tell([User::find($consultant->user_id), ...$inbox->holders('pay.approve')], ActivityLog::record('pay_details', $consultant, "Payment details changed for {$consultant->name}"));
        }

        return $this->profile($consultant->fresh());
    }

    // ---- Agreements --------------------------------------------------------------------

    public function agreements(Request $request)
    {
        return $this->page($request, PayAgreement::with('consultant', 'user', 'serviceCategory', 'creator', 'decider')->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v))
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))->orderByRaw("status = 'pending' desc")->latest('id'));
    }

    public function storeAgreement(Request $request)
    {
        $d = $request->validate([
            'consultant_id' => 'nullable|required_without:user_id|prohibits:user_id|exists:consultants,id', 'user_id' => 'nullable|exists:users,id', 'kind' => ['required', Rule::in([...PayAgreement::COMMISSIONS, ...PayAgreement::MONTHLY])],
            'rate' => ['nullable', 'numeric', 'gt:0', 'max:100', Rule::requiredIf(in_array($request->kind, PayAgreement::COMMISSIONS, true))], 'amount' => ['nullable', 'numeric', 'gt:0', 'max:99999999', Rule::requiredIf(in_array($request->kind, PayAgreement::MONTHLY, true))],
            'payable_when' => 'nullable|in:approved,client_paid', 'service_category_id' => 'nullable|exists:service_categories,id', 'starts_on' => 'required|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on', 'notes' => 'nullable|string|max:2000',
        ]);
        $consultant = ! empty($d['consultant_id']);
        if ($d['kind'] === 'delivery' && ! $consultant) {
            $this->refuse('A delivery commission is for a consultant.', 'kind');
        }
        if ($d['kind'] === 'acquisition' && $consultant) {
            $this->refuse('An acquisition commission is for the staff member who manages the client. Add a consultant\'s introduction as a single earning.', 'kind');
        }
        $commission = in_array($d['kind'], PayAgreement::COMMISSIONS, true);
        $d = array_merge($d, $commission ? ['amount' => null] : ['rate' => null, 'service_category_id' => null], ['payable_when' => $d['kind'] === 'delivery' ? $d['payable_when'] ?? 'approved' : 'approved']);
        [$payee, $id] = $consultant ? ['consultant_id', $d['consultant_id']] : ['user_id', $d['user_id']];
        $clash = PayAgreement::where($payee, $id)->where('kind', $d['kind'])->where('status', '!=', 'rejected')->where('service_category_id', $d['service_category_id'] ?? null)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $d['starts_on']))->when($d['ends_on'] ?? null, fn ($q, $v) => $q->whereDate('starts_on', '<=', $v))->first();
        if ($clash) {
            $this->refuse("{$clash->code} already covers these dates. End it before this one starts.", 'starts_on');
        }

        return response()->json(PayAgreement::create($d + ['created_by' => $request->user()->id])->fresh(), 201);
    }

    public function decideAgreement(Request $request, PayAgreement $agreement)
    {
        $d = $request->validate(['decision' => 'required|in:approved,rejected']);
        if ($agreement->status !== 'pending') {
            $this->refuse('This agreement has already been decided.');
        }
        if (in_array($request->user()->id, [$agreement->created_by, $agreement->user_id, $agreement->consultant?->user_id], true)) {
            $this->refuse('Someone other than the person who wrote this agreement, or who is paid by it, must decide.');
        }
        $agreement->update(['status' => $d['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now()]);

        return $agreement;
    }

    public function endAgreement(Request $request, PayAgreement $agreement)
    {
        $d = $request->validate(['ends_on' => 'required|date|after_or_equal:'.$agreement->starts_on->toDateString()]);
        if ($agreement->ends_on && $agreement->ends_on->lt(Carbon::parse($d['ends_on']))) {
            $this->refuse('An agreement can only be shortened. Write a new one to continue it.', 'ends_on');
        }
        $agreement->update($d);

        return $agreement;
    }

    // ---- Earnings ------------------------------------------------------------------------

    public function earnings(Request $request)
    {
        $q = Earning::withStage()->with('consultant', 'user', 'client', 'project', 'invoice', 'payout', 'visit:id,code,title,status', 'decider')
            ->when($request->stage, fn ($q, $v) => $q->stage($v))->when($request->kind, fn ($q, $v) => $q->where('kind', $v))->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v))
            ->when(trim((string) $request->search), function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('description', 'ilike', $like)->orWhere('earnings.code', 'ilike', $like)->orWhereHas('consultant', fn ($c) => $c->where('name', 'ilike', $like))->orWhereHas('user', fn ($c) => $c->where('name', 'ilike', $like)));
            });

        return $this->page($request, $q->latest('earned_on')->latest('earnings.id'));
    }

    /** Anything that does not come from a visit, a client payment or a monthly agreement. */
    public function storeEarning(Request $request)
    {
        $d = $request->validate([
            'consultant_id' => 'nullable|required_without:user_id|prohibits:user_id|exists:consultants,id', 'user_id' => 'nullable|exists:users,id', 'kind' => ['required', Rule::in(array_diff(Earning::KINDS, ['delivery', 'retainer']))],
            'description' => 'required|string|max:255', 'amount' => ['required', 'numeric', 'between:-99999999,99999999', 'not_in:0', $request->kind === 'adjustment' ? 'numeric' : 'min:0.01'], 'earned_on' => 'required|date|before_or_equal:today',
            'client_id' => 'nullable|exists:clients,id', 'project_id' => ['nullable', Rule::exists('projects', 'id')->where('client_id', $request->client_id)],
        ]);

        return response()->json(Earning::create($d + ['taxable' => $d['kind'] !== 'reimbursement', 'created_by' => $request->user()->id])->fresh(), 201);
    }

    public function monthly(Request $request)
    {
        $d = $request->validate(['month' => 'required|date_format:Y-m|before_or_equal:'.now()->format('Y-m')]);

        return ['added' => $this->pay->monthly(Carbon::parse($d['month'].'-01'))];
    }

    public function decideEarnings(Request $request)
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'decision' => 'required|in:approve,reject', 'note' => 'required_if:decision,reject|nullable|string|max:500']);

        return DB::transaction(function () use ($request, $d) {
            $rows = Earning::whereKey($d['ids'])->with('consultant')->orderBy('id')->lockForUpdate()->get();
            abort_if($rows->count() !== count(array_unique($d['ids'])), 404);
            // Finance cannot both invent an earning and approve it. Those from visits were already validated by operations.
            foreach ($rows as $e) {
                if ($d['decision'] === 'approve' && ! $e->visit_id && ! $e->payment_id && ! $e->period && $e->created_by === $request->user()->id) {
                    $this->refuse("Someone else must approve {$e->code}, because you added it.");
                }
                $this->pay->decide($e, $d['decision'] === 'approve', $d['note'] ?? null, $request->user());
            }

            return ['decided' => $rows->count()];
        });
    }

    /** Says which invoice the client must pay before this is payable. */
    public function linkInvoice(Request $request, Earning $earning)
    {
        $d = $request->validate(['invoice_id' => ['required', Rule::exists('invoices', 'id')->where('client_id', $earning->client_id)->whereNull('voided_at')]], ['invoice_id.exists' => 'Choose an invoice of the same client.']);
        if (! $earning->awaits_client || $earning->payout_id || ! in_array($earning->status, ['earned', 'approved'], true)) {
            $this->refuse('This earning does not wait for an invoice.');
        }
        $earning->update($d);

        return $earning;
    }

    /** Staff are employees, so their commission is taxed and paid with their salary, not here. */
    public function payroll(Request $request)
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'reference' => 'required|string|max:100', 'settled_on' => 'required|date|before_or_equal:today']);

        return DB::transaction(function () use ($d) {
            $rows = Earning::whereKey($d['ids'])->whereNotNull('user_id')->stage('payable')->lockForUpdate()->get();
            if ($rows->count() !== count(array_unique($d['ids']))) {
                $this->refuse('Only approved staff earnings can be marked as paid with a salary.');
            }
            if ($name = Employee::whereIn('user_id', $rows->pluck('user_id'))->value('name')) {
                $this->refuse("{$name} is on payroll here. Their commission is added when payroll is prepared.");
            }
            $rows->each(fn ($e) => $e->update(['status' => 'paid', 'settled_on' => $d['settled_on'], 'payroll_reference' => $d['reference']]));

            return ['settled' => $rows->count()];
        });
    }

    // ---- Payments ----------------------------------------------------------------------------

    public function payouts(Request $request)
    {
        return $this->page($request, Payout::with(self::PAYOUT)->when($request->status, fn ($q, $v) => $q->where('status', $v))->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v))->latest('id'));
    }

    public function payout(Request $request, int $id)
    {
        $user = $request->user();
        $own = $user->consultant?->id;
        $p = Payout::with([...self::PAYOUT, 'earnings.client', 'documents.latestVersion'])->when(! $user->can('finance.view'), fn ($q) => $q->where('consultant_id', $own ?? 0)->where('status', 'paid'))->findOrFail($id);
        if ($user->can('finance.manage') && $p->status === 'approved') {
            $p->setAttribute('send_to', Consultant::withTrashed()->findOrFail($p->consultant_id)->only('pay_method', 'pay_account'));
        }

        return $p;
    }

    /** Shows the tax before anything is saved. */
    public function quote(Request $request)
    {
        $d = $this->payoutRules($request);
        $c = Consultant::with('taxCategory')->findOrFail($d['consultant_id']);
        $rows = Earning::where('consultant_id', $c->id)->stage('payable')->with('client')->orderBy('earned_on')->get();
        $chosen = isset($d['ids']) ? $rows->whereIn('id', $d['ids']) : $rows;

        return ['problem' => $problem = $this->pay->problem($c), 'earnings' => $rows, 'certificate_expired' => ! $c->tax_certificate_expires_on || $c->tax_certificate_expires_on->isPast()]
            + ($problem || $chosen->isEmpty() ? [] : $this->pay->quote($c, $chosen, Carbon::parse($d['pay_on'])));
    }

    public function storePayout(Request $request)
    {
        $d = $this->payoutRules($request);
        $p = $this->pay->prepare((int) $d['consultant_id'], Carbon::parse($d['pay_on']), $d['ids'] ?? null, $request->user());

        return response()->json($this->payout($request, $p->id), 201);
    }

    public function approvePayout(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($p) => $this->pay->approve($p, $request->user()));
    }

    public function cancelPayout(Request $request, int $id)
    {
        $d = $request->validate(['reason' => 'required|string|max:500']);

        return $this->act($request, $id, fn ($p) => $this->pay->cancel($p, $d['reason']));
    }

    public function recordPayout(Request $request, int $id)
    {
        $d = $request->validate(['paid_on' => 'required|date|before_or_equal:today', 'method' => 'required|in:mpesa,bank_transfer,cash,other', 'reference' => 'required|string|max:100|unique:payouts,reference']);

        return $this->act($request, $id, fn ($p) => $this->pay->record($p, $d, $request->user()));
    }

    public function payoutPdf(Request $request, int $id)
    {
        $p = $this->payout($request, $id);
        ActivityLog::record('exported', $p, "Payment statement {$p->code} downloaded");

        return Pdf::loadView('pdf.statement', ['title' => "Payment statement {$p->code}", 'name' => $p->payee_name, 'pin' => $p->payee_pin, 'payouts' => collect([$p]), 'summary' => null])->setPaper('a4')->download("payment-{$p->code}.pdf");
    }

    // ---- A person's own earnings ----------------------------------------------------------------

    public function own(Request $request)
    {
        $d = $request->validate(['month' => 'nullable|date_format:Y-m']);
        [$payee, $id] = $this->me($request);
        $month = Carbon::parse(($d['month'] ?? now()->format('Y-m')).'-01');
        $days = [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        $c = $payee === 'consultant_id' ? $request->user()->consultant : null;

        return [
            'month' => $month->format('Y-m'), 'summary' => $this->pay->summary($payee, $id, $month), 'total' => $this->pay->summary($payee, $id), 'consultant' => (bool) $c,
            'earnings' => Earning::withStage()->where($payee, $id)->whereBetween('earned_on', $days)->with('client', 'payout')->latest('earned_on')->latest('earnings.id')->get()->makeHidden(['created_by', 'decided_by']),
            'payouts' => $c ? Payout::where('consultant_id', $id)->where('status', 'paid')->latest('paid_on')->limit(24)->with('documents.latestVersion', 'remittance:id,paid_on')->get(['id', 'code', 'status', 'paid_on', 'gross', 'tax', 'net', 'reference', 'method', 'certificate_no', 'tax_remittance_id']) : [],
            'agreements' => PayAgreement::where($payee, $id)->where('status', 'approved')->with('serviceCategory')->latest('starts_on')->get(['id', 'code', 'kind', 'rate', 'amount', 'payable_when', 'service_category_id', 'starts_on', 'ends_on']),
            'details' => $c ? ['pay_method' => $c->pay_method, 'account_ends' => $c->pay_account ? mb_substr($c->pay_account, -4) : null, 'kra_pin' => (bool) $c->kra_pin, 'certificate_expires_on' => $c->tax_certificate_expires_on?->toDateString()] : null,
        ];
    }

    /** Everything paid to one consultant in a year. Consultants only ever get their own. */
    public function statement(Request $request)
    {
        $d = $request->validate(['year' => 'required|integer|between:2020,2100', 'consultant_id' => 'nullable|integer']);
        $c = isset($d['consultant_id']) && $request->user()->can('finance.view') ? Consultant::findOrFail($d['consultant_id']) : ($request->user()->consultant ?? abort(404));
        $payouts = Payout::where('consultant_id', $c->id)->where('status', 'paid')->whereYear('paid_on', $d['year'])->with('earnings.client', 'remittance:id,code,reference,paid_on')->orderBy('paid_on')->orderBy('id')->get();
        ActivityLog::record('exported', $c, "Pay statement for {$d['year']} downloaded for {$c->name}");

        return Pdf::loadView('pdf.statement', ['title' => "Pay statement for {$d['year']}", 'name' => $c->name, 'pin' => $c->kra_pin, 'payouts' => $payouts, 'summary' => $this->pay->summary('consultant_id', $c->id)])
            ->setPaper('a4')->download("statement-{$c->code}-{$d['year']}.pdf");
    }

    private function me(Request $request): array
    {
        return ($c = $request->user()->consultant) ? ['consultant_id', $c->id] : ['user_id', $request->user()->id];
    }

    private function payoutRules(Request $request): array
    {
        return $request->validate(['consultant_id' => 'required|integer', 'pay_on' => 'required|date|after_or_equal:'.now()->subMonthNoOverflow()->startOfMonth()->toDateString().'|before_or_equal:'.now()->addMonthsNoOverflow(2)->toDateString(),
            'ids' => 'nullable|array|max:200', 'ids.*' => 'integer']);
    }

    private function act(Request $request, int $id, \Closure $work)
    {
        DB::transaction(function () use ($id, $work) {
            // The same lock as prepare(), so that a month's tax cannot change underneath this.
            Consultant::withTrashed()->lockForUpdate()->findOrFail(Payout::findOrFail($id)->consultant_id);
            $work(Payout::with('consultant', 'taxCategory')->lockForUpdate()->findOrFail($id));
        });

        return $this->payout($request, $id);
    }
}
