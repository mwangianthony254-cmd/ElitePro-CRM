<?php

namespace App\Services;

use App\Models\Earning;
use App\Models\Invoice;
use App\Models\Payout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Income is money received from clients without VAT. Costs count when they are earned or spent,
 * even if not paid yet, so that profit is never shown too high.
 */
class Profit
{
    public const BY = ['client', 'project', 'service', 'county', 'tier', 'consultant'];

    private const SALES = ['acquisition', 'referral'];

    /** Commission is already counted when it is earned. */
    private const PAYROLL = 'gross + expenses_repaid + employer_cost - commission';

    private const NET = 'p.amount * i.subtotal / nullif(i.total, 0)';

    /** @var array<string, mixed> column => value */
    private array $only = [];

    /** The same sums for some clients or one service. Costs of the company as a whole, such as payroll, are then left out. */
    public function only(array $columns): static
    {
        $copy = clone $this;
        $copy->only = $columns;

        return $copy;
    }

    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [$from->toDateString(), $to->toDateString()];
        $received = (float) $this->income($days)->sum(DB::raw(self::NET));
        $gross = (float) $this->income($days)->sum('p.amount');
        $kinds = $this->costs($days)->selectRaw('e.kind, sum(e.amount) as value')->groupBy('e.kind')->pluck('value', 'kind')->map(fn ($v) => (float) $v);
        $sales = (float) $kinds->only(self::SALES)->sum();
        $delivery = (float) $kinds->sum() - $sales;
        $spent = $this->expenses($days)->selectRaw('x.category, sum(x.amount) as value, coalesce(sum(x.amount) filter (where x.client_id is not null), 0) as direct')->groupBy('x.category')->orderByRaw('2 desc')->get();
        $direct = (float) $spent->sum('direct');
        $expenses = (float) $spent->sum('value');
        $paidOut = Payout::where('status', 'paid')->whereBetween('paid_on', $days);
        $staff = (float) Earning::whereNotNull('user_id')->whereNull('payroll_run_id')->where('status', 'paid')->whereBetween('settled_on', $days)->sum('amount');
        $payroll = (float) $this->payroll($days)->sum(DB::raw(self::PAYROLL));
        // An advance left the company when it was given, so it counts with the pay it is taken from.
        $salaries = (float) DB::table('payslips as s')->join('payroll_runs as r', 'r.id', '=', 's.payroll_run_id')->where('r.status', 'paid')->whereBetween('r.paid_on', $days)->sum(DB::raw('s.net + s.advance'));
        $passedOn = (float) DB::table('payroll_remittances')->whereBetween('paid_on', $days)->sum('amount');
        $kra = (float) DB::table('tax_remittances')->whereBetween('paid_on', $days)->sum('amount');
        $out = (float) (clone $paidOut)->sum('net') + $staff + $kra + $expenses + $salaries + $passedOn;

        return [
            'income' => round($received, 2), 'vat_received' => round($gross - $received, 2), 'invoiced' => (float) Invoice::whereNull('voided_at')->whereBetween('invoice_date', $days)->sum('subtotal'),
            'delivery' => $delivery, 'sales' => $sales, 'direct_expenses' => $direct, 'gross_profit' => round($received - $delivery - $direct, 2),
            'overheads' => round($expenses - $direct, 2), 'net_profit' => round($received - $delivery - $sales - $expenses - $payroll, 2), 'payroll' => $payroll,
            'expenses' => $spent->map(fn ($r) => ['name' => $r->category, 'value' => (float) $r->value]),
            'cash_in' => $gross, 'cash_out' => round($out, 2), 'cash_flow' => round($gross - $out, 2),
            // Where things stand today, whatever the dates above.
            'receivables' => (float) Invoice::whereNull('voided_at')->selectRaw('coalesce(sum(total - (select coalesce(sum(amount), 0) from payments where payments.invoice_id = invoices.id)), 0) as due')->value('due'),
            'payables' => (float) Earning::whereIn('status', ['earned', 'approved'])->where(fn ($q) => $q->whereNull('payroll_run_id')->orWhereNotIn('payroll_run_id', DB::table('payroll_runs')->where('status', 'approved')->select('id')))->sum('amount')
                + (float) DB::table('payroll_runs')->where('status', 'approved')->sum('net'),
            'payroll_owed' => round((float) DB::table('payslips as s')->join('payroll_runs as r', 'r.id', '=', 's.payroll_run_id')->whereIn('r.status', ['approved', 'paid'])->sum(DB::raw('s.paye + s.nssf + s.nssf_employer + s.shif + s.housing + s.housing_employer + s.nita + s.pension + s.third_party'))
                - (float) DB::table('payroll_remittances')->sum('amount'), 2),
            'tax_owed' => (float) Payout::where('status', 'paid')->whereNull('tax_remittance_id')->sum('tax'),
        ];
    }

    /** Income, costs and profit for each month in the period, up to three years. */
    public function months(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [$from->toDateString(), $to->toDateString()];
        $sum = fn ($q, string $date, string $value) => $q->selectRaw("to_char($date, 'YYYY-MM') as month, sum($value) as value")->groupByRaw('1')->pluck('value', 'month');
        $income = $sum($this->income($days), 'p.paid_on', self::NET);
        $pay = $sum($this->costs($days), 'e.earned_on', 'e.amount');
        $spent = $sum($this->expenses($days), 'x.spent_on', 'x.amount');
        $salaries = $sum($this->payroll($days), 'cost_on', self::PAYROLL);
        $rows = [];
        for ($m = $from->startOfMonth(); $m <= $to && count($rows) < 36; $m = $m->addMonth()) {
            $k = $m->format('Y-m');
            $cost = (float) ($pay[$k] ?? 0) + (float) ($spent[$k] ?? 0) + (float) ($salaries[$k] ?? 0);
            $rows[] = ['month' => $k, 'income' => round((float) ($income[$k] ?? 0), 2), 'costs' => round($cost, 2), 'profit' => round((float) ($income[$k] ?? 0) - $cost, 2)];
        }

        return $rows;
    }

    /** Which clients, projects, services, counties, tiers or consultants bring in more than they cost. */
    public function breakdown(string $by, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [$from->toDateString(), $to->toDateString()];
        if ($by === 'consultant') {
            return $this->consultants($days);
        }
        [$id, $name, $none] = [
            'client' => ['c.id', 'c.name', 'Not linked to a client'], 'project' => ['pr.id', 'pr.name', 'Not linked to a project'], 'service' => ['s.id', 's.name', 'Not linked to a service'],
            'county' => ['c.county', 'c.county', 'No county'], 'tier' => ['t.id', 't.name', 'No tier'],
        ][$by];
        $group = fn ($q, string $select) => $q->selectRaw("$id as id, $name as name, $select")->groupByRaw("$id, $name")->get();
        $rows = [];
        $add = function ($found, array $keys) use (&$rows, $none) {
            foreach ($found as $r) {
                $k = (string) $r->id;
                $rows[$k] ??= ['id' => $r->id, 'name' => $r->name ?? $none, 'income' => 0.0, 'delivery' => 0.0, 'sales' => 0.0, 'expenses' => 0.0];
                foreach ($keys as $key) {
                    $rows[$k][$key] += (float) $r->$key;
                }
            }
        };
        $sales = "'".implode("','", self::SALES)."'";
        $add($group($this->income($days), 'sum('.self::NET.') as income'), ['income']);
        $add($group($this->costs($days), "coalesce(sum(e.amount) filter (where e.kind not in ($sales)), 0) as delivery, coalesce(sum(e.amount) filter (where e.kind in ($sales)), 0) as sales"), ['delivery', 'sales']);
        $add($group($this->expenses($days), 'sum(x.amount) as expenses'), ['expenses']);
        if ($payroll = (float) $this->payroll($days)->sum(DB::raw(self::PAYROLL))) {
            $add([(object) ['id' => null, 'name' => null, 'expenses' => $payroll]], ['expenses']);
        }

        return $this->finish($rows);
    }

    /** Clients pay the company, not a person, so a consultant's income is the value of their validated work. */
    private function consultants(array $days): array
    {
        $rows = [];
        foreach (DB::table('earnings as e')->join('consultants as k', 'k.id', '=', 'e.consultant_id')->leftJoin('visits as v', 'v.id', '=', 'e.visit_id')->where('e.status', '!=', 'rejected')->whereBetween('e.earned_on', $days)
            ->selectRaw('k.id, k.name, coalesce(sum(v.work_value), 0) as income, sum(e.amount) as delivery, count(v.id) filter (where v.work_value is null) as unvalued')->groupBy('k.id', 'k.name')->get() as $r) {
            $rows[$r->id] = ['id' => $r->id, 'name' => $r->name, 'income' => (float) $r->income, 'delivery' => (float) $r->delivery, 'sales' => 0.0, 'expenses' => 0.0, 'unvalued' => (int) $r->unvalued];
        }

        return $this->finish($rows);
    }

    private function finish(array $rows): array
    {
        return collect($rows)->map(function ($r) {
            $profit = round($r['income'] - $r['delivery'] - $r['sales'] - $r['expenses'], 2);

            return ['income' => round($r['income'], 2), 'profit' => $profit, 'margin' => $r['income'] > 0 ? (int) round(100 * $profit / $r['income']) : null] + $r;
        })->sortByDesc('income')->values()->all();
    }

    private function income(array $days)
    {
        return $this->names(DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id'), 'i')->whereBetween('p.paid_on', $days);
    }

    private function costs(array $days)
    {
        return $this->names(DB::table('earnings as e'), 'e')->where('e.status', '!=', 'rejected')->whereBetween('e.earned_on', $days);
    }

    private function expenses(array $days)
    {
        return $this->names(DB::table('expenses as x'), 'x')->where('x.status', 'approved')->whereBetween('x.spent_on', $days);
    }

    private function payroll(array $days)
    {
        return DB::table('payroll_runs')->whereIn('status', ['approved', 'paid'])->whereBetween('cost_on', $days)->when($this->only, fn ($q) => $q->whereRaw('false'));
    }

    private function names($q, string $from)
    {
        return $q->leftJoin('clients as c', 'c.id', '=', "$from.client_id")->leftJoin('projects as pr', 'pr.id', '=', "$from.project_id")
            ->leftJoin('service_categories as s', 's.id', '=', 'pr.service_category_id')->leftJoin('business_tiers as t', 't.id', '=', 'c.tier_id')->where($this->only);
    }
}
