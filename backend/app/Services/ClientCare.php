<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientFollowup;
use App\Models\LoyaltyBenefit;
use App\Models\LoyaltyEntry;
use App\Models\LoyaltySetting;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Points, and the clients who need attention before they leave. */
class ClientCare
{
    /** Packages count as ending this many days ahead, and as lapsed for twice as long afterwards. */
    private const ENDING = 30;

    /** The last sign of life of a client: money, work or a conversation. */
    private const LAST = "(select max(d) from (
        select max(p.paid_on)::timestamp d from payments p join invoices i on i.id = p.invoice_id where i.client_id = clients.id
        union all select max(i.invoice_date)::timestamp from invoices i where i.client_id = clients.id and i.voided_at is null
        union all select max(v.starts_at)::timestamp from visits v where v.client_id = clients.id and v.status not in ('cancelled', 'declined', 'draft', 'missed')
        union all select max(n.created_at)::timestamp from interactions n where n.subject_type = 'client' and n.subject_id = clients.id
        union all select max(p.completed_at)::timestamp from projects p where p.client_id = clients.id and p.deleted_at is null
        union all select clients.client_since::timestamp) as s)";

    public function __construct(private Inbox $inbox, private Referrals $referrals) {}

    // ---- Points -------------------------------------------------------------------

    /** Every payment earns points on the part that is not VAT, while the programme is on. */
    public function fromPayment(Payment $p): void
    {
        $i = $p->invoice()->firstOrFail();
        $s = LoyaltySetting::current();
        $net = $i->total > 0 ? $p->amount * $i->subtotal / $i->total : 0;
        $points = (int) floor(round($net, 2) / $s->kes_per_point);
        if ($s->points_on && $points > 0) {
            LoyaltyEntry::create(['client_id' => $i->client_id, 'kind' => 'earned', 'points' => $points, 'description' => "Payment on {$i->code}", 'payment_id' => $p->id, 'created_by' => auth()->id()]);
        }
        $this->referrals->ready($i->client_id);
    }

    public function balance(int $client): int
    {
        return (int) LoyaltyEntry::where('client_id', $client)->sum('points');
    }

    public function redeem(Client $c, LoyaltyBenefit $b, ?string $note, User $by): void
    {
        if (! LoyaltySetting::current()->points_on) {
            $this->stop('The points programme is turned off.');
        }
        if (! $b->active) {
            $this->stop('This benefit is no longer offered.');
        }
        $this->change($c, -$b->points, ['kind' => 'redeemed', 'description' => $b->name.($note ? ": $note" : ''), 'loyalty_benefit_id' => $b->id, 'created_by' => $by->id]);
    }

    public function adjust(Client $c, int $points, string $why, User $by): void
    {
        $this->change($c, $points, ['kind' => 'adjusted', 'description' => $why, 'created_by' => $by->id]);
    }

    private function change(Client $c, int $points, array $entry): void
    {
        DB::transaction(function () use ($c, $points, $entry) {
            Client::lockForUpdate()->findOrFail($c->id);
            $left = $this->balance($c->id);
            if ($left + $points < 0) {
                $this->stop("{$c->name} has $left points, which is not enough.");
            }
            LoyaltyEntry::create($entry + ['client_id' => $c->id, 'points' => $points]);
        });
    }

    // ---- Who needs attention ----------------------------------------------------------

    /** Reasons to contact a client, most urgent first. A reason dealt with in the last 30 days is left out. */
    public function attention(): Collection
    {
        $days = LoyaltySetting::current()->quiet_days;
        $handled = ClientFollowup::where('done_at', '>', now()->subDays(30))->get(['client_id', 'reason'])->map(fn ($f) => "{$f->client_id}/{$f->reason}")->flip();
        $open = ClientFollowup::whereNull('done_at')->with('assignee')->orderBy('due_on')->get()->groupBy('client_id');
        $found = collect();
        foreach (DB::table('complaints')->whereIn('status', ['open', 'in_progress'])->orderBy('created_at')->get(['client_id', 'created_at'])->unique('client_id') as $x) {
            $found->push(['client_id' => $x->client_id, 'reason' => 'complaint', 'since' => $x->created_at]);
        }
        foreach (DB::table('visits')->where('client_rating', '<=', 2)->where('starts_at', '>', now()->subDays(90))->orderByDesc('starts_at')->get(['client_id', 'client_rating', 'starts_at'])->unique('client_id') as $x) {
            $found->push(['client_id' => $x->client_id, 'reason' => 'low_rating', 'since' => $x->starts_at, 'rating' => $x->client_rating]);
        }
        foreach ($this->ending() as $x) {
            $found->push(['client_id' => $x->client_id, 'reason' => 'renewal', 'since' => $x->ends_on, 'package' => $x->name]);
        }
        $quiet = Client::whereIn('status', ['onboarding', 'active', 'inactive', 'completed'])->whereDoesntHave('projects', fn ($p) => $p->whereIn('status', \App\Models\Project::OPEN))
            ->whereNotExists(fn ($q) => $q->from('support_packages')->whereColumn('client_id', 'clients.id')->where('active', true)->where('ends_on', '>=', today()->toDateString()))
            ->whereNotExists(fn ($q) => $q->from('visits')->whereColumn('client_id', 'clients.id')->where('starts_at', '>', now())->whereNotIn('status', ['cancelled', 'declined']))
            ->select('id')->selectRaw(self::LAST.' as last_seen')->whereRaw(self::LAST.' < ?', [today()->subDays($days)])->orderBy('last_seen')->get();
        foreach ($quiet as $x) {
            $found->push(['client_id' => $x->id, 'reason' => 'quiet', 'since' => $x->last_seen]);
        }
        $clients = Client::with('accountManager')->whereNotIn('status', [...Client::PROSPECT, 'suspended'])->findMany($found->pluck('client_id')->unique())->keyBy('id');

        return $found->filter(fn ($x) => isset($clients[$x['client_id']]) && ! $handled->has("{$x['client_id']}/{$x['reason']}"))->map(fn ($x) => $x + ['client' => $clients[$x['client_id']]->only('id', 'name', 'code'), 'manager' => $clients[$x['client_id']]->accountManager?->only('id', 'name'),
            'followup' => ($f = $open[$x['client_id']][0] ?? null) ? ['id' => $f->id, 'due_on' => $f->due_on->toDateString(), 'assignee' => $f->assignee?->name] : null])->values();
    }

    /** Packages about to end, or just ended, with nothing after them. */
    private function ending(): Collection
    {
        return DB::table('support_packages as s')->where('s.active', true)->whereBetween('s.ends_on', [today()->subDays(2 * self::ENDING)->toDateString(), today()->addDays(self::ENDING)->toDateString()])
            ->whereNotExists(fn ($q) => $q->from('support_packages as n')->whereColumn('n.client_id', 's.client_id')->where('n.active', true)->whereColumn('n.ends_on', '>', 's.ends_on'))->orderBy('s.ends_on')->get(['s.id', 's.client_id', 's.name', 's.ends_on']);
    }

    /** Services that similar businesses took and this one did not. */
    public function recommend(Client $c): Collection
    {
        $has = $c->services()->pluck('service_categories.id')->merge($c->engagements()->reorder()->pluck('service_category_id'))->unique();

        return DB::table('engagements as e')->join('clients as c', 'c.id', '=', 'e.client_id')->join('service_categories as s', 's.id', '=', 'e.service_category_id')->where('c.category', $c->category)->where('c.id', '!=', $c->id)->whereNull('c.deleted_at')->whereNull('e.deleted_at')->whereIn('e.status', ['approved', 'converted'])
            ->where('s.active', true)->whereNotIn('s.id', $has)->groupBy('s.id', 's.name')->selectRaw('s.id, s.name, count(distinct c.id) as clients')->orderByDesc('clients')->orderBy('s.name')->limit(3)->get();
    }

    // ---- Follow-ups ----------------------------------------------------------------------

    public function finish(ClientFollowup $f, array $d, User $by): void
    {
        DB::transaction(function () use ($f, $d, $by) {
            $f = ClientFollowup::lockForUpdate()->findOrFail($f->id);
            if ($f->done_at) {
                $this->stop('This follow-up is already done.');
            }
            $f->update(['done_at' => now(), 'done_by' => $by->id, 'outcome' => $d['outcome'], 'result' => $d['result']]);
            // The profile keeps every conversation in one place.
            $f->client()->first()->interactions()->create(['type' => $d['type'], 'body' => $d['result'], 'user_id' => $by->id]);
            if ($d['again_on'] ?? null) {
                ClientFollowup::create(['client_id' => $f->client_id, 'reason' => $f->reason, 'note' => $f->note, 'due_on' => $d['again_on'], 'assigned_to' => $f->assigned_to, 'created_by' => $by->id]);
            }
        });
    }

    /** Makes a follow-up for each package that is ending and reminds people of the ones due. */
    public function remind(): int
    {
        $sent = 0;
        foreach ($this->ending() as $p) {
            if (ClientFollowup::where('support_package_id', $p->id)->exists()) {
                continue;
            }
            $c = Client::with('accountManager')->find($p->client_id);
            if (! $c || in_array($c->status, [...Client::PROSPECT, 'suspended'], true)) {
                continue;
            }
            $manager = $c->account_manager_id ? User::where('active', true)->whereKey($c->account_manager_id)->first() : null;
            if (! $manager?->can('loyalty.view')) {
                $manager = $this->inbox->holders('loyalty.manage')->first();
            }
            ClientFollowup::create(['client_id' => $c->id, 'reason' => 'renewal', 'note' => "\"{$p->name}\" ends on ".date('j F Y', strtotime($p->ends_on)).'.', 'due_on' => today(), 'assigned_to' => $manager?->id, 'support_package_id' => $p->id]);
        }
        foreach (ClientFollowup::with('client')->whereNull('done_at')->where('due_on', '<=', today()->toDateString())->get() as $f) {
            if (ActivityLog::where(['subject_type' => 'client_followup', 'subject_id' => $f->id, 'action' => 'followup_due'])->exists()) {
                continue;
            }
            $to = $f->assigned_to ? User::where('active', true)->whereKey($f->assigned_to)->get() : collect();
            $this->inbox->tell($to->isNotEmpty() ? $to : $this->inbox->holders('loyalty.manage'), ActivityLog::record('followup_due', $f, "Time to contact {$f->client->name}".($f->reason === 'renewal' ? ' about renewing' : '')));
            $sent++;
        }

        return $sent;
    }

    private function stop(string $message): never
    {
        throw ValidationException::withMessages(['form' => $message]);
    }
}
