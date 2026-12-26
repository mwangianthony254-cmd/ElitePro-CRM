<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Earning;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PayrollItem;
use App\Models\PayrollRate;
use App\Models\PayrollRemittance;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Monthly salaries for employees. Works out and records them. It never moves money or files a return. */
class Payroll
{
    public function __construct(private Inbox $inbox) {}

    // ---- Working out one person's pay -----------------------------------------------

    /**
     * @param array<string, mixed> $r the rates
     * @param list<array{kind: string, name: string, amount: float}> $items pay and deductions; "salary" and "commission" are added by slip()
     */
    public function work(array $r, Employee $e, array $items): array
    {
        $sum = fn (string ...$kinds) => round(array_sum(array_map(fn ($i) => in_array($i['kind'], $kinds, true) ? $i['amount'] : 0, $items)), 2);
        $part = fn (float $of, float $rate) => round($of * $rate / 100, 2);

        $regular = round($sum('salary', 'allowance') - $sum('unpaid'), 2);
        $commission = $sum('commission');
        $gross = round($regular + $sum('extra') + $commission, 2);
        $nssf = round($part(min($gross, $r['nssf_lower']), $r['nssf_rate']) + $part(max(0, min($gross, $r['nssf_upper']) - $r['nssf_lower']), $r['nssf_rate']), 2);
        $shif = $gross > 0 ? max($r['shif_minimum'], $part($gross, $r['shif_rate'])) : 0.0;
        $housing = $part(max(0, $r['housing_on_extras'] ? $gross : $regular), $r['housing_rate']);
        $pension = $sum('pension');
        $mortgage = min($r['mortgage_cap'], $e->mortgage_interest);
        $taxable = max(0, round($gross - min($r['pension_cap'], $nssf + $pension) - $shif - $housing - $mortgage, 2));

        $tax = 0;
        $left = $taxable;
        foreach ($r['bands'] as $band) {
            $in = $band['size'] === null ? $left : min($left, $band['size']);
            $tax += $in * $band['rate'] / 100;
            $left -= $in;
        }
        $tax = round($tax, 2);
        $relief = $e->resident ? $r['personal_relief'] : 0.0;
        $insurance = min($r['insurance_relief_cap'], $part($e->insurance_premium, $r['insurance_relief_rate']));
        $paye = max(0, round($tax - $relief - $insurance, 2));
        $repaid = $sum('reimbursement', 'commission_untaxed');
        [$advance, $third] = [$sum('advance'), $sum('third_party')];

        return ['gross' => $gross, 'commission' => round($commission + $sum('commission_untaxed'), 2), 'expenses_repaid' => $repaid, 'nssf' => $nssf, 'nssf_employer' => $nssf, 'shif' => $shif, 'housing' => $housing, 'housing_employer' => $housing,
            'nita' => $gross > 0 ? $r['nita_levy'] : 0.0, 'pension' => $pension, 'mortgage' => $mortgage, 'taxable' => $taxable, 'tax' => $tax, 'relief' => $relief, 'insurance_relief' => $insurance, 'paye' => $paye,
            'advance' => $advance, 'third_party' => $third, 'net' => round($gross + $repaid - $nssf - $shif - $housing - $paye - $pension - $advance - $third, 2)];
    }

    /** Salary for the days employed, then this month's items and approved commission. */
    private function items(Employee $e, Carbon $month, Collection $earnings): array
    {
        $from = $month->copy()->startOfMonth();
        $days = $month->daysInMonth;
        $first = $e->starts_on?->gt($from) ? $e->starts_on->day : 1;
        $last = $e->ends_on?->lt($month->copy()->endOfMonth()->startOfDay()) ? $e->ends_on->day : $days;
        $share = ($last - $first + 1) / $days;
        $note = $share < 1 ? ' ('.($last - $first + 1)." of $days days)" : '';
        $items = [['kind' => 'salary', 'name' => 'Basic salary'.$note, 'amount' => round($e->basic_salary * $share, 2)]];
        foreach ($e->items as $i) {
            $partly = $i->kind === 'allowance';
            $items[] = ['kind' => $i->kind, 'name' => $i->name.($partly ? $note : ''), 'amount' => $partly ? round($i->amount * $share, 2) : $i->amount];
        }
        foreach ($earnings as $x) {
            $items[] = ['kind' => $x->taxable ? 'commission' : 'commission_untaxed', 'name' => $x->description, 'amount' => $x->amount];
        }

        return $items;
    }

    // ---- A month's payroll -------------------------------------------------------------

    /** Works out everyone's pay for a month. Preparing the same month again replaces a run that is not approved yet. */
    public function prepare(Carbon $month, Carbon $payOn, User $by): PayrollRun
    {
        return DB::transaction(function () use ($month, $payOn, $by) {
            DB::statement('select pg_advisory_xact_lock(7001)'); // one payroll at a time
            $key = $month->format('Y-m');
            $rate = PayrollRate::for($key);
            if (! $rate?->confirmed_at) {
                $this->stop($rate ? 'The payroll rates for this month have not been confirmed yet. Check them with your accountant, then confirm them under Rates.' : 'There are no payroll rates for this month.', 'month');
            }
            $run = PayrollRun::where('month', $key)->where('status', '!=', 'cancelled')->lockForUpdate()->first();
            if ($run && $run->status !== 'prepared') {
                $this->stop("{$run->code} already covers this month.", 'month');
            }
            if ($run) {
                Earning::where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
                Payslip::where('payroll_run_id', $run->id)->delete();
            }
            $rates = $rate->only('starts_month', 'bands', 'housing_on_extras', 'remit_day', ...PayrollRate::NUMBERS);
            $end = $month->copy()->endOfMonth();
            $due = $month->copy()->startOfMonth()->addMonth();
            $due->day(min($rate->remit_day, $due->daysInMonth));
            $facts = ['pay_on' => $payOn->toDateString(), 'cost_on' => ($payOn->isSameMonth($month) ? $payOn : $end)->toDateString(), 'due_on' => $due->toDateString(), 'rates' => $rates, 'prepared_by' => $by->id];
            $run ? $run->update($facts) : $run = PayrollRun::create($facts + ['month' => $key]);

            $people = Employee::employed($month->copy()->startOfMonth()->toDateString(), $end->toDateString())->with(['items' => fn ($q) => $q->in($key)])->orderBy('name')->lockForUpdate()->get();
            $owed = Earning::whereIn('user_id', $people->pluck('user_id')->filter())->stage('payable')->where('earned_on', '<=', $end->toDateString())->orderBy('earned_on')->orderBy('id')->lockForUpdate()->get()->groupBy('user_id');
            $slips = collect();
            foreach ($people as $e) {
                $mine = $e->user_id ? $owed->get($e->user_id, collect()) : collect();
                $items = $this->items($e, $month, $mine);
                $s = $this->work($rates, $e, $items);
                if ($s['gross'] < 0) {
                    $this->stop("{$e->name}'s unpaid days or corrections come to more than their pay.");
                }
                if ($s['gross'] == 0 && $s['expenses_repaid'] == 0) {
                    continue;
                }
                // Employment Act, section 19(3): all deductions together may not pass two thirds of a person's wages.
                if (round($s['gross'] + $s['expenses_repaid'] - $s['net'], 2) > round($s['gross'] * 2 / 3, 2)) {
                    $this->stop("{$e->name}'s deductions come to more than two thirds of their pay, which the Employment Act does not allow. Spread the advance or loan over more months.");
                }
                $slips->push(Payslip::create($s + ['payroll_run_id' => $run->id, 'employee_id' => $e->id, 'lines' => $items,
                    'payee' => ['name' => $e->name, 'job_title' => $e->job_title, 'code' => $e->code, 'kra_pin' => $e->kra_pin, 'national_id' => $e->national_id, 'nssf_no' => $e->nssf_no, 'shif_no' => $e->shif_no, 'pay_method' => $e->pay_method, 'pay_account' => $e->pay_account]]));
                Earning::whereKey($mine->pluck('id')->all())->update(['payroll_run_id' => $run->id]);
            }
            if ($slips->isEmpty()) {
                $this->stop('Nobody has pay for this month. Add staff first.');
            }
            $run->update(['gross' => round($slips->sum('gross'), 2), 'commission' => round($slips->sum('commission'), 2), 'expenses_repaid' => round($slips->sum('expenses_repaid'), 2), 'net' => round($slips->sum('net'), 2),
                'employer_cost' => round($slips->sum('nssf_employer') + $slips->sum('housing_employer') + $slips->sum('nita'), 2)]);
            $this->inbox->tell($this->inbox->holders('pay.approve'), ActivityLog::record('prepared', $run, 'Payroll to approve: '.$month->format('F Y')));

            return $run;
        });
    }

    public function approve(PayrollRun $run, User $by): void
    {
        $this->expect($run, ['prepared']);
        if ($run->prepared_by === $by->id) {
            $this->stop('Someone other than the person who prepared this payroll must approve it.');
        }
        $run->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        $name = Carbon::parse($run->month.'-01')->format('F Y');
        $this->inbox->tell($this->inbox->holders('payroll.manage'), ActivityLog::record('approved', $run, "Payroll approved: $name"));
        foreach ($run->payslips()->with('employee.user')->get() as $s) {
            if ($s->employee->user?->active) {
                $this->inbox->tell([$s->employee->user], ActivityLog::record('ready', $s, "Your payslip for $name is ready"));
            }
        }
    }

    public function cancel(PayrollRun $run, string $reason): void
    {
        $this->expect($run, ['prepared', 'approved']);
        if ($run->remittances()->exists()) {
            $this->stop('Some of these deductions have already been paid over, so this payroll cannot be cancelled. Correct mistakes in next month\'s payroll.');
        }
        Earning::where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
        $run->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
    }

    public function record(PayrollRun $run, array $d, User $by): void
    {
        $this->expect($run, ['approved']);
        $run->update($d + ['status' => 'paid', 'paid_by' => $by->id]);
        Earning::where('payroll_run_id', $run->id)->update(['status' => 'paid', 'settled_on' => $d['paid_on'], 'payroll_reference' => $run->code]);
    }

    // ---- What is owed to each authority ----------------------------------------------------

    /** @return Collection<string, float> what each authority should get for a run, with the employer's share */
    public function due(PayrollRun $run): Collection
    {
        $t = Payslip::where('payroll_run_id', $run->id)->selectRaw('coalesce(sum(paye), 0) as paye, coalesce(sum(nssf + nssf_employer), 0) as nssf, coalesce(sum(shif), 0) as shif, coalesce(sum(housing + housing_employer), 0) as housing,
            coalesce(sum(nita), 0) as nita, coalesce(sum(pension), 0) as pension, coalesce(sum(third_party), 0) as third_party')->toBase()->first();

        return collect((array) $t)->map(fn ($v) => (float) $v)->filter();
    }

    public function remit(PayrollRun $run, array $d, User $by): void
    {
        $this->expect($run, ['approved', 'paid']);
        $due = $this->due($run);
        foreach (array_unique($d['kinds']) as $kind) {
            if (! $due->has($kind) || $run->remittances()->where('kind', $kind)->exists()) {
                $this->stop(PayrollRemittance::KINDS[$kind].' is not owed for this month, or was already recorded. Refresh the page.');
            }
            PayrollRemittance::create(['payroll_run_id' => $run->id, 'kind' => $kind, 'amount' => $due[$kind], 'paid_on' => $d['paid_on'], 'reference' => $d['reference'], 'recorded_by' => $by->id]);
        }
        ActivityLog::record('remitted', $run, collect($d['kinds'])->map(fn ($k) => PayrollRemittance::KINDS[$k])->join(', ')." recorded as paid for {$run->code}");
    }

    /** Things the approver should look at. None of them stop the payroll. */
    public function notes(PayrollRun $run): array
    {
        $from = Carbon::parse($run->month.'-01');
        $notes = [];
        if (Expense::where('category', 'salaries')->where('status', '!=', 'rejected')->whereBetween('spent_on', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])->exists()) {
            $notes[] = 'Salaries are also recorded under Expenses for this month. Profit would count them twice.';
        }
        $users = User::where('active', true)->whereHas('role', fn ($q) => $q->where('key', '!=', 'consultant'))->whereNotIn('id', Employee::whereNotNull('user_id')->select('user_id'))->orderBy('name')->pluck('name');
        if ($users->isNotEmpty()) {
            $notes[] = 'Staff with an account who are not on payroll: '.$users->join(', ').'.';
        }

        return $notes;
    }

    /** Reminds finance once a month, a few days before the deductions are due. */
    public function remind(): int
    {
        $late = PayrollRun::whereIn('status', ['approved', 'paid'])->where('due_on', '<=', today()->addDays(5)->toDateString())->get()->filter(fn ($r) => $this->due($r)->keys()->diff($r->remittances()->pluck('kind'))->isNotEmpty());
        $late->each(fn ($r) => $this->inbox->tell($this->inbox->holders('payroll.manage'), ActivityLog::record('due', $r, 'Payroll deductions for '.Carbon::parse($r->month.'-01')->format('F Y').' are due by '.$r->due_on->format('j F'))));

        return $late->count();
    }

    private function expect(PayrollRun $run, array $states): void
    {
        if (! in_array($run->status, $states, true)) {
            $this->stop('This step is not open at this stage. Refresh the page to see where the payroll stands.');
        }
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
