<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRate;
use App\Models\PayrollRemittance;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\Inbox;
use App\Services\Payroll;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Employees, their monthly pay, and what is owed to KRA, NSSF and SHA. */
class PayrollController extends Controller
{
    private const PRIVATE = ['national_id', 'kra_pin', 'nssf_no', 'shif_no', 'pay_account'];

    public function __construct(private Payroll $payroll) {}

    // ---- Staff -------------------------------------------------------------------------

    public function employees()
    {
        $month = now()->format('Y-m');

        return Employee::whereNull('erased_at')->with(['user', 'items' => fn ($q) => $q->where(fn ($w) => $w->whereNull('to_month')->orWhere('to_month', '>=', $month))])->orderByRaw('ends_on is not null and ends_on < current_date')->orderBy('name')->get()
            ->map(fn ($e) => $e->toArray() + ['missing' => $e->missing(), 'left' => (bool) $e->ends_on?->lt(today())]);
    }

    /** Staff accounts that are not on payroll yet. */
    public function accounts()
    {
        return User::where('active', true)->whereHas('role', fn ($q) => $q->where('key', '!=', 'consultant'))->whereDoesntHave('consultant')->whereNotIn('id', Employee::whereNotNull('user_id')->select('user_id'))->orderBy('name')->get(['id', 'name', 'email', 'phone']);
    }

    public function employee(int $id)
    {
        return Employee::whereNull('erased_at')->findOrFail($id)->makeVisible(self::PRIVATE);
    }

    public function saveEmployee(Request $request, Inbox $inbox, ?int $id = null)
    {
        $e = $id ? Employee::whereNull('erased_at')->findOrFail($id) : new Employee;
        $d = $request->validate([
            'user_id' => $id ? 'prohibited' : ['nullable', Rule::in($this->accounts()->pluck('id')), 'unique:employees,user_id'], 'name' => 'required_without:user_id|string|max:255', 'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:30', 'job_title' => 'nullable|string|max:255',
            'starts_on' => 'nullable|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on', 'basic_salary' => 'required|numeric|min:0|max:99999999', 'resident' => 'boolean', 'insurance_premium' => 'nullable|numeric|min:0|max:9999999', 'mortgage_interest' => 'nullable|numeric|min:0|max:9999999',
            'national_id' => 'nullable|string|max:50', 'kra_pin' => ['nullable', 'regex:/^[A-Za-z]\d{9}[A-Za-z]$/'], 'nssf_no' => 'nullable|string|max:50', 'shif_no' => 'nullable|string|max:50', 'pay_method' => 'nullable|in:mpesa,bank_transfer,cash', 'pay_account' => 'nullable|string|max:255',
        ], ['kra_pin.regex' => 'A KRA PIN is a letter, nine digits and a letter.']);
        if (! empty($d['user_id'])) {
            $d = User::findOrFail($d['user_id'])->only('name', 'email', 'phone') + $d;
        }
        $d['insurance_premium'] ??= 0;
        $d['mortgage_interest'] ??= 0;
        $moved = $e->exists && (($d['pay_account'] ?? null) !== $e->pay_account || ($d['pay_method'] ?? null) !== $e->pay_method);
        $raised = $e->exists && (float) $d['basic_salary'] !== $e->basic_salary;
        DB::transaction(function () use ($e, $d, $moved, $raised, $inbox) {
            $e->fill($d)->save();
            // So that nobody can quietly change a salary or send someone's pay elsewhere.
            if ($moved) {
                $inbox->tell([$e->user_id ? User::where('active', true)->find($e->user_id) : null, ...$inbox->holders('pay.approve')], ActivityLog::record('pay_details', $e, "Payment details changed for {$e->name}"));
            }
            if ($raised) {
                $inbox->tell($inbox->holders('pay.approve'), ActivityLog::record('salary', $e, "Salary changed for {$e->name}"));
            }
        });

        return response()->json($this->employee($e->id), $id ? 200 : 201);
    }

    public function saveItem(Request $request, int $id)
    {
        $e = Employee::whereNull('erased_at')->findOrFail($id);
        $d = $request->validate(['kind' => ['required', Rule::in(PayrollItem::KINDS)], 'name' => 'required|string|max:100', 'amount' => 'required|numeric|min:0.01|max:99999999', 'from_month' => 'required|date_format:Y-m', 'to_month' => 'nullable|date_format:Y-m|after_or_equal:from_month']);

        // Otherwise it would never reach a payslip, and nobody would notice.
        if (PayrollRun::whereIn('status', ['approved', 'paid'])->where('month', '>=', $d['from_month'])->exists()) {
            $this->refuse('Payroll for this month is already approved. Start from the next month.', 'from_month');
        }

        return response()->json($e->items()->create($d + ['created_by' => $request->user()->id]), 201);
    }

    /** Months already paid keep their own copy, so only later ones change. */
    public function endItem(Request $request, int $item)
    {
        $i = PayrollItem::findOrFail($item);
        $d = $request->validate(['to_month' => 'nullable|date_format:Y-m']);
        ! empty($d['to_month']) && $d['to_month'] >= $i->from_month ? $i->update($d) : $i->delete();

        return response()->noContent();
    }

    // ---- Rates ----------------------------------------------------------------------------

    public function rates()
    {
        return PayrollRate::with('confirmer')->orderByDesc('starts_month')->get();
    }

    public function saveRate(Request $request, ?int $id = null)
    {
        $d = $request->validate(['starts_month' => ['required', 'date_format:Y-m', Rule::unique('payroll_rates')->ignore($id)], 'bands' => 'required|array|between:1,10', 'bands.*.size' => 'nullable|numeric|gt:0|max:999999999', 'bands.*.rate' => 'required|numeric|between:0,100',
            'housing_on_extras' => 'required|boolean', 'remit_day' => 'required|integer|between:1,28', 'nssf_upper' => 'required|numeric|max:99999999|gte:nssf_lower'] + array_fill_keys(PayrollRate::NUMBERS, 'required|numeric|min:0|max:9999999')
            , ['starts_month.unique' => 'There is already a set of rates that starts in this month.']);
        $bands = array_map(fn ($b) => ['size' => isset($b['size']) ? (float) $b['size'] : null, 'rate' => (float) $b['rate']], array_values($d['bands']));
        foreach ($bands as $i => $b) {
            if (($b['size'] === null) !== ($i === count($bands) - 1)) {
                $this->refuse('Give every tax band a size except the last one, which covers everything above.', 'bands');
            }
        }
        $r = $id ? PayrollRate::findOrFail($id) : new PayrollRate;
        $r->fill(['bands' => $bands] + $d)->fill(['confirmed_by' => null, 'confirmed_at' => null])->save();

        return response()->json($r->fresh(), $id ? 200 : 201);
    }

    public function confirmRate(Request $request, int $id)
    {
        $r = PayrollRate::findOrFail($id);
        $r->update(['confirmed_by' => $request->user()->id, 'confirmed_at' => now()]);

        return $r;
    }

    // ---- Monthly payroll -----------------------------------------------------------------------

    public function runs(Request $request)
    {
        $page = $this->page($request, PayrollRun::with('preparer', 'approver', 'remittances')->withCount('payslips')->latest('month')->latest('id'));
        $page->through(fn ($r) => $r->makeHidden('rates')->toArray() + ['owed' => in_array($r->status, ['approved', 'paid'], true) ? round($this->payroll->due($r)->except($r->remittances->pluck('kind')->all())->sum(), 2) : 0]);

        return $page;
    }

    public function run(Request $request, int $id)
    {
        $r = PayrollRun::with('preparer', 'approver', 'payer', 'remittances.recorder', 'payslips.employee')->findOrFail($id);
        // The month before, so that the approver sees every change at once.
        $before = PayrollRun::where('month', '<', $r->month)->whereIn('status', ['approved', 'paid'])->orderByDesc('month')->with('payslips')->first();
        $was = $before?->payslips->keyBy('employee_id') ?? collect();
        $done = $r->remittances->keyBy('kind');
        $showAccount = $request->user()->can('payroll.manage') && $r->status === 'approved';

        return $r->makeHidden('payslips')->toArray() + [
            'compared_with' => $before?->month,
            'slips' => $r->payslips->map(fn ($s) => $this->slip($s) + ['before' => $was->get($s->employee_id)?->gross, 'missing' => $s->employee->erased_at ? [] : $s->employee->missing()] + ($showAccount ? ['pay_method' => $s->payee['pay_method'], 'pay_account' => $s->payee['pay_account']] : []))->sortBy('name')->values(),
            'left' => $before ? $before->payslips->whereNotIn('employee_id', $r->payslips->pluck('employee_id'))->map(fn ($s) => $s->payee['name'])->values() : [],
            'due' => $this->payroll->due($r)->map(fn ($amount, $kind) => ['kind' => $kind, 'name' => PayrollRemittance::KINDS[$kind], 'amount' => $amount, 'paid' => $done->get($kind)])->values(),
            'notes' => $r->status === 'prepared' ? $this->payroll->notes($r) : [], 'includes_me' => $r->payslips->contains(fn ($s) => $s->employee->user_id === $request->user()->id),
        ];
    }

    public function prepare(Request $request)
    {
        $d = $request->validate(['month' => ['required', 'date_format:Y-m', 'after_or_equal:'.now()->startOfMonth()->subMonths(2)->format('Y-m'), 'before_or_equal:'.now()->format('Y-m')], 'pay_on' => 'required|date']);
        $month = Carbon::parse($d['month'].'-01');
        $on = Carbon::parse($d['pay_on']);
        if ($on->lt($month) || $on->gt($month->copy()->addMonthsNoOverflow(3))) {
            $this->refuse('Choose a payment date in this month or soon after it.', 'pay_on');
        }

        return response()->json($this->run($request, $this->payroll->prepare($month, $on, $request->user())->id), 201);
    }

    public function approve(Request $request, int $id)
    {
        return $this->act($request, $id, fn ($r) => $this->payroll->approve($r, $request->user()));
    }

    public function cancel(Request $request, int $id)
    {
        $d = $request->validate(['reason' => 'required|string|max:500']);

        return $this->act($request, $id, fn ($r) => $this->payroll->cancel($r, $d['reason']));
    }

    public function record(Request $request, int $id)
    {
        $d = $request->validate(['paid_on' => 'required|date|before_or_equal:today', 'reference' => 'required|string|max:255']);

        return $this->act($request, $id, fn ($r) => $this->payroll->record($r, $d, $request->user()));
    }

    public function remit(Request $request, int $id)
    {
        $d = $request->validate(['kinds' => 'required|array|min:1', 'kinds.*' => [Rule::in(array_keys(PayrollRemittance::KINDS))], 'paid_on' => 'required|date|before_or_equal:today', 'reference' => 'required|string|max:255']);

        return $this->act($request, $id, fn ($r) => $this->payroll->remit($r, $d, $request->user()));
    }

    /** One line for each person, for the accountant and for filling in the PAYE, NSSF and SHA returns. */
    public function export(int $id)
    {
        $r = PayrollRun::with('payslips')->findOrFail($id);
        ActivityLog::record('exported', $r, "Payroll {$r->code} downloaded");
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Payslip', 'Name', 'National ID', 'KRA PIN', 'NSSF number', 'SHA number', 'Gross pay', 'NSSF employee', 'NSSF employer', 'Pension', 'SHIF', 'Housing Levy employee', 'Housing Levy employer', 'Mortgage interest', 'Taxable pay', 'Tax before relief', 'Personal relief', 'Insurance relief', 'PAYE', 'NITA levy',
            'Repaid expenses, not taxed', 'Advances', 'SACCO, loans and court orders', 'Net pay', 'Paid by', 'Account'], escape: '');
        $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : $v;
        foreach ($r->payslips as $s) {
            $p = array_map($safe, $s->payee);
            fputcsv($out, [$s->code, $p['name'], $p['national_id'], $p['kra_pin'], $p['nssf_no'], $p['shif_no'], $s->gross, $s->nssf, $s->nssf_employer, $s->pension, $s->shif, $s->housing, $s->housing_employer, $s->mortgage, $s->taxable, $s->tax, $s->relief, $s->insurance_relief, $s->paye, $s->nita,
                $s->expenses_repaid, $s->advance, $s->third_party, $s->net, $p['pay_method'], $p['pay_account']], escape: '');
        }
        rewind($out);

        return response("\u{FEFF}".stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"payroll-{$r->month}.csv\""]);
    }

    // ---- Payslips. Everyone else only ever gets their own. ----------------------------------------

    public function own(Request $request)
    {
        $e = Employee::where('user_id', $request->user()->id)->whereNull('erased_at')->first();

        return ['employee' => $e ? ['job_title' => $e->job_title, 'pay_method' => $e->pay_method, 'account_ends' => $e->pay_account ? mb_substr($e->pay_account, -4) : null, 'missing' => $e->missing()] : null,
            'payslips' => $e ? $this->visible($request)->with('run')->get()->sortByDesc(fn ($s) => $s->run->month)->take(36)->map(fn ($s) => $this->slip($s))->values() : []];
    }

    public function payslip(Request $request, int $id)
    {
        return $this->slip($this->visible($request)->with('run')->findOrFail($id));
    }

    public function payslipPdf(Request $request, int $id)
    {
        $s = $this->visible($request)->with('run')->findOrFail($id);
        ActivityLog::record('exported', $s, "Payslip {$s->code} downloaded");

        return Pdf::loadView('pdf.payslip', ['s' => $s, 'p' => $s->payee, 'r' => $s->run, 'month' => Carbon::parse($s->run->month.'-01')->format('F Y')])->setPaper('a4')->download("payslip-{$s->run->month}-{$s->code}.pdf");
    }

    /** The figures KRA's P9 form asks for. */
    public function year(Request $request)
    {
        $d = $request->validate(['year' => 'required|integer|between:2020,2100', 'employee_id' => 'nullable|integer']);
        $e = isset($d['employee_id']) && $request->user()->can('payroll.view') ? Employee::findOrFail($d['employee_id']) : (Employee::where('user_id', $request->user()->id)->first() ?? abort(404));
        $slips = Payslip::where('employee_id', $e->id)->whereHas('run', fn ($q) => $q->whereIn('status', ['approved', 'paid'])->where('month', 'like', $d['year'].'-%'))->with('run')->get()->sortBy(fn ($s) => $s->run->month)->values();
        ActivityLog::record('exported', $e, "Yearly tax summary for {$d['year']} downloaded for {$e->name}");

        return Pdf::loadView('pdf.payroll-year', ['year' => $d['year'], 'slips' => $slips, 'p' => $slips->last()?->payee ?? ['name' => $e->name, 'kra_pin' => $e->kra_pin]])->setPaper('a4', 'landscape')->download("tax-summary-{$e->code}-{$d['year']}.pdf");
    }

    private function visible(Request $request)
    {
        $u = $request->user();

        return Payslip::query()->when(! $u->can('payroll.view') || $request->is('api/my-payslips'), fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('user_id', $u->id))->whereHas('run', fn ($r) => $r->whereIn('status', ['approved', 'paid'])));
    }

    private function slip(Payslip $s): array
    {
        return $s->only('id', 'code', 'employee_id', 'lines', ...Payslip::AMOUNTS) + ['name' => $s->payee['name'], 'job_title' => $s->payee['job_title']]
            + ($s->relationLoaded('run') ? ['month' => $s->run->month, 'status' => $s->run->status, 'pay_on' => $s->run->pay_on->toDateString(), 'paid_on' => $s->run->paid_on?->toDateString()] : []);
    }

    private function act(Request $request, int $id, \Closure $work)
    {
        DB::transaction(fn () => $work(PayrollRun::lockForUpdate()->findOrFail($id)));

        return $this->run($request, $id);
    }
}
