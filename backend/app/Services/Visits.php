<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Complaint;
use App\Models\Consultant;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitInvite;
use App\Notifications\VisitMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The delivery chain: plan, assign, client confirms, check in, deliver, report,
 * manager verifies, client approves, office validates, finance reconciles.
 */
class Visits
{
    /** Minutes after the end when a visit nobody checked in to counts as missed. */
    public const GRACE = 30;

    public function __construct(private Inbox $inbox) {}

    /** Everything this person may do to this visit now. Both the buttons and the server checks use it. */
    public function actions(User $u, Visit $v): array
    {
        $s = $v->status;
        $mine = $v->consultant->user_id === $u->id;
        $plan = $u->can('visits.plan');
        $verify = $u->can('visits.verify') && ! $mine; // nobody signs off their own work
        $notOver = now()->lte($v->ends_at->copy()->addMinutes(self::GRACE));

        return array_keys(array_filter([
            'edit' => $plan && in_array($s, ['draft', ...Visit::BOOKED], true),
            'publish' => $plan && $s === 'draft',
            'delete' => $plan && $s === 'draft',
            'answer' => $plan && in_array($s, Visit::BOOKED, true) && $notOver,
            'cancel' => $plan && in_array($s, [...Visit::BOOKED, 'missed', 'disputed'], true),
            'repeat' => $plan && $s !== 'draft',
            'check_in' => $mine && in_array($s, ['awaiting_client', 'confirmed'], true) && $notOver,
            'check_out' => $mine && $s === 'in_progress',
            'report' => $mine && in_array($s, ['report_due', 'returned'], true),
            'attendance' => $verify && in_array($s, ['awaiting_client', 'confirmed', 'missed', 'in_progress'], true) && $v->starts_at->isPast(),
            'verify' => $verify && $s === 'submitted',
            'return' => $verify && in_array($s, ['submitted', 'disputed'], true),
            'decide' => $plan && $s === 'verified',
            'validate' => $u->can('visits.validate') && ! $mine && $s === 'approved',
            'reconcile' => $u->can('finance.manage') && $s === 'validated',
        ]));
    }

    /** The planner while they still work here, otherwise everyone who plans. */
    public function office(Visit $v): Collection
    {
        $planner = $v->created_by ? User::where('active', true)->with('role.permissions')->find($v->created_by) : null;

        return $planner?->hasPermission('visits.plan') ? collect([$planner]) : $this->inbox->holders('visits.plan');
    }

    public function consultantUser(Visit $v): ?User
    {
        return $v->consultant->user_id ? User::where('active', true)->find($v->consultant->user_id) : null;
    }

    public function publish(Visit $v): void
    {
        $v->update(['status' => 'awaiting_client', 'published_at' => now()]);
        $this->inbox->tell([$this->consultantUser($v)], ActivityLog::record('planned', $v, "New visit: {$v->title} at {$v->client->name}, {$this->when($v)}"));
        $this->notify($v, 'planned');
    }

    /** A new time, consultant or place needs a new confirmation. */
    public function changed(Visit $v, ?User $previous = null): void
    {
        $v->update(['status' => 'awaiting_client', 'confirmed_at' => null, 'answered_at' => null, 'answer_contact_id' => null, 'answer_recorded_by' => null, 'answer_note' => null,
            'unconfirmed_alerted_at' => null, 'late_alerted_at' => null]);
        $this->inbox->tell([$this->consultantUser($v), $previous], ActivityLog::record('planned', $v, "Visit changed: {$v->title} at {$v->client->name} is now {$this->when($v)} with {$v->consultant->name}"));
        $this->notify($v, 'changed');
    }

    public function cancel(Visit $v, string $reason): void
    {
        $upcoming = in_array($v->status, Visit::BOOKED, true) && $v->starts_at->isFuture();
        $v->update(['status' => 'cancelled', 'cancel_reason' => $reason]);
        $this->inbox->tell([$this->consultantUser($v)], ActivityLog::record('cancelled', $v, "Visit cancelled: {$v->title} at {$v->client->name}, {$this->when($v)}"));
        if ($upcoming) {
            $this->notify($v, 'cancelled');
        }
    }

    public function reported(Visit $v): void
    {
        $this->inbox->tell($this->inbox->holders('visits.verify'), ActivityLog::record('reported', $v, "Report ready to check: {$v->consultant->name}, {$v->client->name}, {$this->when($v)}"));
    }

    public function verify(Visit $v, bool $accept, ?string $note, User $by): void
    {
        $v->update(['status' => $accept ? 'verified' : 'returned', 'review_note' => $note, 'verified_by' => $by->id, 'verified_at' => now()]);
        if ($accept) {
            $this->notify($v, 'approve');

            return;
        }
        $this->inbox->tell([$this->consultantUser($v)], ActivityLog::record('returned', $v, "Report sent back: {$v->title} at {$v->client->name}, {$this->when($v)}"));
    }

    /** @param string $answer confirmed, reschedule_requested or declined */
    public function answer(Visit $v, string $answer, ?string $note, ?ClientContact $who, ?User $recorder = null): void
    {
        $v->update(['status' => $answer, 'answered_at' => now(), 'confirmed_at' => $answer === 'confirmed' ? now() : null, 'answer_note' => $note,
            'answer_contact_id' => $who?->id, 'answer_recorded_by' => $recorder?->id]);
        $what = ['confirmed' => 'confirmed', 'reschedule_requested' => 'asked for another time for', 'declined' => 'declined'][$answer];
        $this->inbox->tell([...$this->office($v), $this->consultantUser($v)],
            ActivityLog::record('answered', $v, ($who?->name ?? $v->client->name)." ({$v->client->name}) $what {$v->title}, {$this->when($v)}"));
    }

    public function decide(Visit $v, array $d, ?ClientContact $who, ?User $recorder = null): void
    {
        $rejected = $d['decision'] === 'rejected';
        $v->update(['status' => $rejected ? 'disputed' : 'approved', 'client_decision' => $d['decision'], 'decided_at' => now(), 'decision_contact_id' => $who?->id,
            'decision_recorded_by' => $recorder?->id, 'client_rating' => $d['rating'] ?? null, 'client_comment' => $d['comment'] ?? null]);
        $what = ['approved' => 'approved', 'partial' => 'approved only part of', 'rejected' => 'did not accept'][$d['decision']];
        $log = ActivityLog::record('decided', $v, "{$v->client->name} $what {$v->title}".(isset($d['rating']) ? ", rated {$d['rating']} out of 5" : ''));
        $this->inbox->tell([...$this->inbox->holders('visits.validate'), $this->consultantUser($v)], $log);
        if ($rejected) {
            $this->complain($v, ['kind' => 'incomplete_work', 'severity' => 'high', 'details' => $d['comment'] ?? 'The client did not accept the work.'], $who, $recorder);
        }
        if (($d['rating'] ?? 5) <= 2) {
            $low = Visit::where('consultant_id', $v->consultant_id)->where('client_rating', '<=', 2)->where('decided_at', '>=', now()->subDays(90))->count();
            $this->inbox->tell($this->inbox->holders('visits.verify'), ActivityLog::record('low_rating', $v, "Low rating for {$v->consultant->name}: {$d['rating']} out of 5 from {$v->client->name}. "
                .($low > 1 ? "$low low ratings in 90 days, so review their performance." : 'First low rating in 90 days.')));
        }
    }

    public function complain(Visit $v, array $data, ?ClientContact $who, ?User $recorder = null): Complaint
    {
        $c = Complaint::create($data + ['client_id' => $v->client_id, 'visit_id' => $v->id, 'consultant_id' => $v->consultant_id, 'client_contact_id' => $who?->id, 'recorded_by' => $recorder?->id]);
        $this->complaintAlert($c, $v->client);

        return $c;
    }

    public function complaintAlert(Complaint $c, Client $client): void
    {
        $this->inbox->tell($this->inbox->holders('complaints.manage'), ActivityLog::record('complaint', $c, "Complaint from {$client->name}: ".str_replace('_', ' ', $c->kind)));
    }

    /** Metres between a phone and the business. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $h = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return (int) round(2 * 6371000 * asin(min(1, sqrt($h))));
    }

    /** One person's visits in one month. */
    public function performance(Consultant $c, \DateTimeInterface $month): array
    {
        $from = now()->parse($month)->startOfMonth();
        $rows = Visit::where('consultant_id', $c->id)->whereBetween('starts_at', [$from, $from->copy()->endOfMonth()])
            ->whereNotIn('status', ['draft', 'cancelled', 'declined'])->get();
        $done = $rows->whereIn('status', Visit::DONE);
        $approved = $done->whereIn('status', Visit::CLIENT_APPROVED);
        $rated = $rows->whereNotNull('client_rating');

        return ['month' => $from->format('Y-m'), 'assigned' => $rows->count(), 'completed' => $done->count(), 'client_approved' => $approved->count(), 'pending_approval' => $done->count() - $approved->count(),
            'outstanding' => $rows->count() - $done->count(), 'missed' => $rows->where('status', 'missed')->count(), 'late' => $rows->filter(fn ($v) => in_array('late', $v->flags, true))->count(),
            'hours' => round($rows->sum('minutes') / 60, 1), 'rating' => $rated->count() ? round($rated->avg('client_rating'), 1) : null, 'ratings' => $rated->count(),
            'fees_validated' => (float) $rows->whereIn('status', ['validated', 'reconciled'])->sum('approved_fee'),
            'fees_waiting' => (float) $done->whereNotIn('status', ['validated', 'reconciled'])->sum('consultant_fee')];
    }

    // ---- Email ----------------------------------------------------------------

    /** Every contact of the business has a private link. "approve" goes to the client only. */
    public function notify(Visit $v, string $kind): void
    {
        foreach (ClientContact::where('client_id', $v->client_id)->whereNull('erased_at')->get() as $contact) {
            $invite = VisitInvite::firstOrCreate(['visit_id' => $v->id, 'client_contact_id' => $contact->id]);
            $invite->update(['email_status' => $contact->email ? 'pending' : 'no_email']);
            if ($contact->email) {
                $this->later(fn () => $this->send($contact->email, new VisitMail($kind, $v, $contact->name, $invite->url(), true), $invite));
            }
        }
        if ($kind !== 'approve' && $v->consultant->email && $this->consultantUser($v)) {
            $this->later(fn () => $this->send($v->consultant->email, new VisitMail($kind, $v, $v->consultant->name, rtrim(config('app.frontend_url'), '/')."/visits/{$v->id}", false)));
        }
    }

    /** Sends once the change is saved and the person has their answer, so a slow mail server delays nobody. */
    private function later(callable $work): void
    {
        DB::afterCommit(fn () => app()->terminating($work));
    }

    private function send(string $to, VisitMail $mail, ?VisitInvite $invite = null): void
    {
        try {
            Notification::route('mail', $to)->notifyNow($mail);
            $invite?->update(['email_status' => ProjectAlerts::emailReady() ? 'sent' : 'logged']);
        } catch (Throwable $e) {
            report($e);
            $invite?->update(['email_status' => 'failed']);
        }
    }

    public function when(Visit $v): string
    {
        return $v->starts_at->format('D j M, H:i');
    }
}
