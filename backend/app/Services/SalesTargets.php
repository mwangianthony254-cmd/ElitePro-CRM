<?php

namespace App\Services;

use App\Models\SalesTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Compares yearly targets with payments received. A payment counts for whoever
 * is the client's account manager now, in the year the money was received.
 */
class SalesTargets
{
    public function company(int $year): array
    {
        $target = SalesTarget::where('year', $year)->whereNull('user_id')->first();
        $received = $this->payments($year)->selectRaw('extract(month from p.paid_on)::int as month, sum(p.amount) as value')->groupBy('month')->pluck('value', 'month');

        return $this->progress($year, $target, (float) $received->sum()) + [
            'months' => collect(range(1, 12))->map(fn ($m) => ['month' => sprintf('%d-%02d', $year, $m), 'value' => (float) ($received[$m] ?? 0)]),
        ];
    }

    /** Everyone with a target, and anyone else whose clients paid during the year. */
    public function staff(int $year): array
    {
        $targets = SalesTarget::where('year', $year)->whereNotNull('user_id')->get()->keyBy('user_id');
        $received = $this->payments($year)->selectRaw('coalesce(c.account_manager_id, 0) as user_id, sum(p.amount) as value')
            ->groupByRaw('coalesce(c.account_manager_id, 0)')->pluck('value', 'user_id');
        $names = User::withTrashed()->whereIn('id', $targets->keys()->merge($received->keys()))->pluck('name', 'id');

        return $targets->keys()->merge($received->keys())->unique()
            ->map(fn ($id) => ['user_id' => $id ?: null, 'name' => $id ? $names[$id] : 'No account manager']
                + $this->progress($year, $targets[$id] ?? null, (float) ($received[$id] ?? 0)))
            ->sortByDesc('achieved')->values()->all();
    }

    public function own(User $user, int $year): ?array
    {
        $target = SalesTarget::where('year', $year)->where('user_id', $user->id)->first();

        return $target ? $this->progress($year, $target, (float) $this->payments($year)->where('c.account_manager_id', $user->id)->sum('p.amount')) : null;
    }

    private function payments(int $year)
    {
        return DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')->join('clients as c', 'c.id', '=', 'i.client_id')
            ->whereBetween('p.paid_on', ["$year-01-01", "$year-12-31"]);
    }

    private function progress(int $year, ?SalesTarget $target, float $achieved): array
    {
        $out = ['year' => $year, 'id' => $target?->id, 'target' => $target?->amount, 'achieved' => round($achieved, 2)];
        if (! $target) {
            return $out;
        }
        $now = today();
        $elapsed = $year < $now->year ? 1 : ($year > $now->year ? 0 : $now->dayOfYear / $now->daysInYear);
        $monthsLeft = $year < $now->year ? 0 : ($year > $now->year ? 12 : 13 - $now->month);
        $remaining = max(0, round($target->amount - $achieved, 2));

        return $out + [
            // Rounded down, so 100% only appears once the target is met.
            'percent' => (int) floor(100 * $achieved / $target->amount),
            'remaining' => $remaining,
            'expected' => round($target->amount * $elapsed, 2), // where an even pace would be today
            'on_pace' => $achieved >= $target->amount * $elapsed,
            'per_month' => $monthsLeft ? round($remaining / $monthsLeft, 2) : null,
        ];
    }
}