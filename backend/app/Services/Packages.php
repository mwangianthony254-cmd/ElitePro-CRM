<?php

namespace App\Services;

use App\Models\ProjectDeliverable;
use App\Models\SupportPackage;
use App\Models\Visit;
use Illuminate\Support\Collection;

/** Compares what a client bought with what has been booked, done and approved. */
class Packages
{
    /** Adds a "progress" list and a "behind" total to each package. Items must be loaded. */
    public function measure(Collection $packages): Collection
    {
        $visits = Visit::whereIn('package_item_id', $packages->flatMap->items->pluck('id'))->selectRaw('package_item_id, status, count(*) as n')
            ->groupBy('package_item_id', 'status')->get()->groupBy('package_item_id')->map(fn ($g) => $g->pluck('n', 'status'));
        $documents = ProjectDeliverable::whereIn('project_id', $packages->pluck('project_id')->filter())->selectRaw('project_id, status, count(*) as n')
            ->groupBy('project_id', 'status')->get()->groupBy('project_id')->map(fn ($g) => $g->pluck('n', 'status'));

        return $packages->each(function (SupportPackage $p) use ($visits, $documents) {
            $rows = $p->items->map(fn ($i) => $i->kind === 'document' ? $this->documents($i, $documents[$p->project_id] ?? collect()) : $this->visits($p, $i, $visits[$i->id] ?? collect()));
            $p->setAttribute('progress', $rows->all())->setAttribute('behind', $rows->sum('behind'));
        });
    }

    private function visits(SupportPackage $p, $item, Collection $by): array
    {
        $sum = fn (array $statuses) => (int) $by->only($statuses)->sum();
        $done = $sum(Visit::DONE);
        $booked = $sum(['draft', 'awaiting_client', 'confirmed', 'reschedule_requested', 'in_progress']);
        // Whole visits that should be finished by the end of yesterday at an even pace.
        $days = $p->starts_on->diffInDays($p->ends_on) + 1;
        $gone = max(0, min($days, $p->starts_on->diffInDays(today(), false)));
        $due = (int) floor($item->quantity * $gone / $days);

        return ['id' => $item->id, 'kind' => $item->kind, 'quantity' => $item->quantity, 'completed' => $done, 'approved' => $sum(Visit::CLIENT_APPROVED), 'booked' => $booked,
            'missed' => $sum(['missed']), 'outstanding' => max(0, $item->quantity - $done), 'unbooked' => max(0, $item->quantity - $done - $booked), 'behind' => max(0, $due - $done)];
    }

    /** Documents are the deliverables of the linked project. No pace is assumed for them. */
    private function documents($item, Collection $by): array
    {
        $approved = (int) ($by['approved'] ?? 0);
        $done = $approved + (int) ($by['submitted'] ?? 0);

        return ['id' => $item->id, 'kind' => 'document', 'quantity' => $item->quantity, 'completed' => $done, 'approved' => $approved, 'booked' => 0, 'missed' => 0,
            'outstanding' => max(0, $item->quantity - $done), 'unbooked' => 0, 'behind' => 0];
    }
}
