<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Complaint;
use App\Models\SupportPackage;
use App\Models\Visit;

/** Looks for things going wrong and tells people while they can still act. Run every five minutes. */
class VisitWatch
{
    public function __construct(private Visits $visits, private Packages $packages, private Inbox $inbox) {}

    /** @return array<string, int> how many of each were found */
    public function run(): array
    {
        $with = fn ($q) => $q->with('client:id,name', 'consultant')->get();
        $found = ['unconfirmed' => 0, 'late' => 0, 'missed' => 0, 'reports' => 0, 'packages' => 0, 'complaints' => 0];

        foreach ($with(Visit::where('status', 'awaiting_client')->whereNull('unconfirmed_alerted_at')->whereBetween('starts_at', [now(), now()->addDay()])) as $v) {
            $v->update(['unconfirmed_alerted_at' => now()]);
            $this->inbox->tell($this->visits->office($v), ActivityLog::record('unconfirmed', $v, "Not confirmed yet: {$v->client->name}, {$v->title}, {$this->visits->when($v)}"));
            $found['unconfirmed']++;
        }
        $expected = ['awaiting_client', 'confirmed'];
        foreach ($with(Visit::whereIn('status', $expected)->where('ends_at', '<', now()->subMinutes(Visits::GRACE))) as $v) {
            $v->update(['status' => 'missed']);
            $this->tellBoth($v, 'missed', "Missed visit: {$v->consultant->name} did not check in at {$v->client->name}, {$this->visits->when($v)}");
            $found['missed']++;
        }
        foreach ($with(Visit::whereIn('status', $expected)->whereNull('late_alerted_at')->where('starts_at', '<=', now()->subMinutes(Visit::LATE_AFTER))) as $v) {
            $v->update(['late_alerted_at' => now()]);
            $this->tellBoth($v, 'late', "{$v->consultant->name} has not checked in at {$v->client->name}. The visit was due to start at {$v->starts_at->format('H:i')}");
            $found['late']++;
        }
        foreach ($with(Visit::whereIn('status', ['in_progress', 'report_due', 'returned'])->whereNull('report_alerted_at')->where('report_due_at', '<', now())) as $v) {
            $v->update(['report_alerted_at' => now()]);
            $this->tellBoth($v, 'report_late', "Report overdue: {$v->consultant->name}, {$v->client->name}, {$this->visits->when($v)}");
            $found['reports']++;
        }

        $running = SupportPackage::where('active', true)->whereDate('ends_on', '>=', today()->subDay())->with('items', 'client')
            ->where(fn ($q) => $q->whereNull('behind_alerted_on')->orWhereDate('behind_alerted_on', '<=', today()->subWeek()))->get();
        foreach ($this->packages->measure($running)->filter(fn ($p) => $p->behind > 0) as $p) {
            $behind = $p->behind;
            SupportPackage::whereKey($p->id)->update(['behind_alerted_on' => today()]);
            $this->inbox->tell($this->inbox->holders('visits.plan'), ActivityLog::record('behind', $p, "{$p->client->name} is $behind visit(s) behind on \"{$p->name}\""));
            $found['packages']++;
        }
        foreach (Complaint::where('status', '!=', 'resolved')->whereNull('escalated_at')->where('due_at', '<', now())->with('client')->get() as $c) {
            $c->update(['escalated_at' => now()]);
            $this->inbox->tell($this->inbox->role('management'), ActivityLog::record('escalated', $c, "Complaint {$c->code} from {$c->client->name} was not resolved in time"));
            $found['complaints']++;
        }

        return $found;
    }

    private function tellBoth(Visit $v, string $action, string $text): void
    {
        $this->inbox->tell([...$this->visits->office($v), $this->visits->consultantUser($v)], ActivityLog::record($action, $v, $text));
    }
}
