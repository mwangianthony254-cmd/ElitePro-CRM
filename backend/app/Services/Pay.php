<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Consultant;
use App\Models\Earning;
use App\Models\PayAgreement;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * From finished work to a recorded payment: earned, approved by finance, payable, in a payment, paid.
 * The system works out and records payments. It never moves money.
 */
class Pay
{
    public function __construct(private Inbox $inbox) {}

    // ---- Earning ---------------------------------------------------------------

    /** The agreement for the exact service comes before a general one. */
    public function agreement(string $kind, string $payee, int $id, CarbonInterface $on, ?int $service = null): ?PayAgreement
    {
        return PayAgreement::inForce($on->toDateString())->where('kind', $kind)->where($payee, $id)
            ->where(fn ($q) => $q->whereNull('service_category_id')->when($service, fn ($w) => $w->orWhere('service_category_id', $service)))
            ->orderByRaw('service_category_id is null')->latest('id')->first();
    }

    /** Fills in a visit's fee from the value of the work, unless the planner typed one. */
    public function planFee(array $data, ?Visit $v = null): array
    {
        $kept = $v?->pay_agreement_id && isset($data['consultant_fee']) && (float) $data['consultant_fee'] === $v->consultant_fee;
        $data['pay_agreement_id'] = null;
        if (($data['work_value'] ?? null) && (! isset($data['consultant_fee']) || $kept)) {
            $a = $this->agreement('delivery', 'consultant_id', (int) $data['consultant_id'], $data['starts_at'], isset($data['service_category_id']) ? (int) $data['service_category_id'] : null);
            if ($a) {
                $data['consultant_fee'] = round($data['work_value'] * $a->rate / 100, 2);
                $data['pay_agreement_id'] = $a->id;
            }
        }

        return $data;
    }

    /** Validated work is the only way a visit earns anything. */
    public function fromVisit(Visit $v): ?Earning
    {
        if (! $v->approved_fee) {
            return null;
        }
        $a = $v->pay_agreement_id ? PayAgreement::find($v->pay_agreement_id) : null;
        $whole = $a && $v->approved_fee === $v->consultant_fee;

        return Earning::create(['consultant_id' => $v->consultant_id, 'kind' => 'delivery', 'description' => $v->title, 'amount' => $v->approved_fee, 'base' => $whole ? $v->work_value : null, 'rate' => $whole ? $a->rate : null,
            'earned_on' => $v->starts_at->toDateString(), 'client_id' => $v->client_id, 'project_id' => $v->project_id, 'visit_id' => $v->id, 'pay_agreement_id' => $a?->id,
            'awaits_client' => $a?->payable_when === 'client_paid', 'created_by' => auth()->id()]);
    }

    /** An acquisition commission on the part of a client payment that is not VAT, for the client's account manager. */
    public function fromPayment(Payment $p): ?Earning
    {
        $invoice = $p->invoice()->with('client', 'project:id,service_category_id')->first();
        $manager = $invoice->client->account_manager_id;
        $a = $manager ? $this->agreement('acquisition', 'user_id', $manager, Carbon::parse($p->paid_on), $invoice->project?->service_category_id) : null;
        if (! $a || ! $invoice->total) {
            return null;
        }
        $base = round($p->amount * $invoice->subtotal / $invoice->total, 2);
        $amount = round($base * $a->rate / 100, 2);

        return $amount > 0 ? Earning::create(['user_id' => $manager, 'kind' => 'acquisition', 'description' => "Payment on {$invoice->code}", 'amount' => $amount, 'base' => $base, 'rate' => $a->rate, 'earned_on' => $p->paid_on,
            'client_id' => $invoice->client_id, 'project_id' => $invoice->project_id, 'invoice_id' => $invoice->id, 'payment_id' => $p->id, 'pay_agreement_id' => $a->id, 'created_by' => auth()->id()]) : null;
    }

    /** Adds a month's retainers and allowances. Running it again adds only what is missing. */
    public function monthly(Carbon $month): int
    {
        $from = $month->copy()->startOfMonth();
        $to = $from->copy()->endOfMonth();
        $period = $from->format('Y-m');

        return DB::transaction(function () use ($from, $to, $period) {
            $added = 0;
            foreach (PayAgreement::inForce($from->toDateString(), $to->toDateString())->whereIn('kind', PayAgreement::MONTHLY)->lockForUpdate()->get() as $a) {
                if (Earning::where(['pay_agreement_id' => $a->id, 'period' => $period])->exists()) {
                    continue;
                }
                Earning::create($a->only('consultant_id', 'user_id', 'kind', 'amount') + ['description' => ucfirst($a->kind).' for '.$from->format('F Y'), 'earned_on' => $to->toDateString(), 'pay_agreement_id' => $a->id,
                    'period' => $period, 'created_by' => auth()->id()]);
                $added++;
            }

            return $added;
        });
    }

    public function decide(Earning $e, bool $approve, ?string $note, User $by): void
    {
        if ($e->status !== 'earned') {
            $this->stop('This has already been decided.');
        }
        if ($by->id === $e->user_id) {
            $this->stop('Someone else must decide on your own earnings.');
        }
        $e->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        if ($approve && $e->visit_id) {
            Visit::whereKey($e->visit_id)->where('status', 'validated')->first()?->update(['status' => 'reconciled', 'reconciled_by' => $by->id, 'reconciled_at' => now()]);
        }
        $to = $e->user_id ? User::where('active', true)->find($e->user_id) : $this->account($e->consultant);
        if (! $approve) {
            $this->inbox->tell([$to], ActivityLog::record('declined', $e, "Earning not approved: {$e->description}, KES ".number_format($e->amount).($note ? ". $note" : '')));
        }
    }

    // ---- Paying a consultant -------------------------------------------------------

    /** What stops this person from being paid, or null. */
    public function problem(Consultant $c): ?string
    {
        return match (true) {
            ! $c->tax_category_id => "Choose a tax category for {$c->name} first.",
            ! $c->taxCategory->confirmed_at => "The tax category \"{$c->taxCategory->name}\" has not been confirmed yet. Confirm its rate under Tax first.",
            ! $c->kra_pin => "Add {$c->name}'s KRA PIN first.",
            default => null,
        };
    }

    /**
     * Withholding tax for a payment on a given day. Small months are exempt; once a month goes over
     * the limit, the tax also covers the earlier payments of that month that were left untaxed.
     *
     * @return array{gross: float, taxable: float, tax_base: float, tax_rate: float, tax: float, net: float}
     */
    public function quote(Consultant $c, Collection $earnings, CarbonInterface $on): array
    {
        $cat = $c->taxCategory;
        $gross = round($earnings->sum('amount'), 2);
        $taxable = max(0, round($earnings->where('taxable', true)->sum('amount'), 2));
        $earlier = Payout::where('consultant_id', $c->id)->where('status', '!=', 'cancelled')->whereBetween('pay_on', [$on->copy()->startOfMonth()->toDateString(), $on->copy()->endOfMonth()->toDateString()])->get();
        $month = round($earlier->sum('taxable') + $taxable, 2);
        $exempt = $cat->monthly_exemption !== null && $month <= $cat->monthly_exemption;
        $base = $exempt || ! $taxable ? 0.0 : round($taxable + max(0, $earlier->sum('taxable') - $earlier->sum('tax_base')), 2);
        $tax = round($base * $cat->rate / 100, 2);

        return ['gross' => $gross, 'taxable' => $taxable, 'tax_base' => $base, 'tax_rate' => $cat->rate, 'tax' => $tax, 'net' => round($gross - $tax, 2)];
    }

    /** @param list<int>|null $ids only these earnings, or everything payable */
    public function prepare(int $consultant, Carbon $on, ?array $ids, User $by): Payout
    {
        return DB::transaction(function () use ($consultant, $on, $ids, $by) {
            // One payment at a time for each person, so that a month's tax adds up.
            $c = Consultant::with('taxCategory')->lockForUpdate()->findOrFail($consultant);
            if ($problem = $this->problem($c)) {
                $this->stop($problem, 'consultant_id');
            }
            $earnings = Earning::where('consultant_id', $c->id)->stage('payable')->when($ids !== null, fn ($q) => $q->whereKey($ids))->lockForUpdate()->get();
            if ($earnings->isEmpty() || ($ids !== null && $earnings->count() !== count(array_unique($ids)))) {
                $this->stop($ids === null ? 'Nothing is payable to this consultant.' : 'Some of these are no longer payable. Refresh the page and choose again.');
            }
            $q = $this->quote($c, $earnings, $on);
            if ($q['net'] <= 0) {
                $this->stop('After tax and adjustments there is nothing left to pay.');
            }
            $p = Payout::create($q + ['consultant_id' => $c->id, 'pay_on' => $on->toDateString(), 'tax_category_id' => $c->tax_category_id, 'payee_name' => $c->name, 'payee_pin' => $c->kra_pin, 'prepared_by' => $by->id]);
            Earning::whereKey($earnings->modelKeys())->update(['payout_id' => $p->id]);
            $this->inbox->tell($this->inbox->holders('pay.approve'), ActivityLog::record('prepared', $p, "Payment to approve: {$c->name}, KES ".number_format($p->net, 2)));

            return $p;
        });
    }

    public function approve(Payout $p, User $by): void
    {
        $this->expect($p, ['prepared']);
        if ($p->prepared_by === $by->id) {
            $this->stop('Someone other than the person who prepared this payment must approve it.');
        }
        if ($p->consultant->user_id === $by->id) {
            $this->stop('You cannot approve a payment to yourself.');
        }
        $p->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        $this->inbox->tell($this->inbox->holders('finance.manage'), ActivityLog::record('approved', $p, "Payment approved: {$p->payee_name}, KES ".number_format($p->net, 2)));
    }

    /** Frees the earnings. A later payment in the same month may have relied on this one for its tax. */
    public function cancel(Payout $p, string $reason): void
    {
        $this->expect($p, ['prepared', 'approved']);
        $later = Payout::where('consultant_id', $p->consultant_id)->where('id', '>', $p->id)->where('status', '!=', 'cancelled')
            ->whereBetween('pay_on', [$p->pay_on->copy()->startOfMonth()->toDateString(), $p->pay_on->copy()->endOfMonth()->toDateString()])->first();
        if ($later) {
            $this->stop("The tax on {$later->code} was worked out after this payment. Cancel {$later->code} first.");
        }
        Earning::where('payout_id', $p->id)->update(['payout_id' => null]);
        $p->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
    }

    public function record(Payout $p, array $d, User $by): void
    {
        $this->expect($p, ['approved']);
        $on = Carbon::parse($d['paid_on']);
        if (! $on->isSameMonth($p->pay_on)) {
            $this->stop('The tax was worked out for '.$p->pay_on->format('F Y').'. Cancel this payment and prepare it again for the month it was paid in.', 'paid_on');
        }
        $p->update($d + ['status' => 'paid', 'paid_by' => $by->id, 'tax_due_on' => $p->tax > 0 ? self::workingDays($on, $p->taxCategory->remit_days)->toDateString() : null]);
        Earning::where('payout_id', $p->id)->update(['status' => 'paid', 'settled_on' => $on->toDateString()]);
        $this->inbox->tell([$this->account($p->consultant)], ActivityLog::record('paid', $p, "You have been paid KES ".number_format($p->net, 2)." ({$p->code})"));
    }

    /** Counts Monday to Friday. Public holidays are not known here, so the true date can be later, never earlier. */
    public static function workingDays(Carbon $from, int $days): Carbon
    {
        return $from->copy()->addWeekdays($days);
    }

    /** One person's money: what is coming, what is owed and what was paid. */
    public function summary(string $payee, int $id, ?Carbon $month = null): array
    {
        $in = fn ($q, string $column) => $month ? $q->whereBetween($column, [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()]) : $q;
        $by = $in(Earning::where($payee, $id), 'earned_on')->selectRaw(Earning::stageSql().' as stage, sum(amount) as value')->groupByRaw('1')->pluck('value', 'stage')->map(fn ($v) => (float) $v);
        $projected = $payee === 'consultant_id' ? (float) Visit::where('consultant_id', $id)->whereNotIn('status', ['draft', 'cancelled', 'declined', 'missed', 'disputed', 'validated', 'reconciled'])
            ->when($month, fn ($q) => $q->whereBetween('starts_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]))->sum('consultant_fee') : 0.0;
        $paid = $payee === 'consultant_id' ? $in(Payout::where('consultant_id', $id)->where('status', 'paid'), 'paid_on')->selectRaw('coalesce(sum(gross), 0) as gross, coalesce(sum(tax), 0) as tax, coalesce(sum(net), 0) as net')->first() : null;
        $get = fn ($k) => $by[$k] ?? 0.0;

        return ['projected' => $projected, 'earned' => $get('earned'), 'waiting' => $get('waiting'), 'payable' => $get('payable'), 'scheduled' => $get('scheduled'), 'paid' => $get('paid'),
            'outstanding' => round($get('earned') + $get('waiting') + $get('payable') + $get('scheduled'), 2), 'paid_gross' => (float) ($paid->gross ?? $get('paid')), 'tax_withheld' => (float) ($paid->tax ?? 0), 'paid_net' => (float) ($paid->net ?? $get('paid'))];
    }

    private function account(Consultant $c): ?User
    {
        return $c->user_id ? User::where('active', true)->find($c->user_id) : null;
    }

    private function expect(Payout $p, array $states): void
    {
        if (! in_array($p->status, $states, true)) {
            $this->stop('This step is not open at this stage. Refresh the page to see where the payment stands.');
        }
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
