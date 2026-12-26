<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Engagement;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\User;
use App\Notifications\QuotationMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Quotations from draft to invoice: prepare, someone else approves, send a private link,
 * the client answers, then an engagement and invoices follow from what was accepted.
 */
class Quotations
{
    private const TEXT = ['client_contact_id', 'service_category_id', 'title', 'scope', 'terms', 'discount', 'tax_rate', 'deposit_percent'];

    public function __construct(private Inbox $inbox, private Onboarding $onboarding) {}

    /** Everything this person may do now. Both the buttons and the server checks use it. */
    public function actions(User $u, Quotation $q): array
    {
        $s = $q->status;
        $manage = $u->can('quotations.manage');
        $waiting = in_array($s, Quotation::WAITING, true);
        $open = ! $q->expired();
        $author = in_array($u->id, [$q->created_by, $q->prepared_by], true);
        $used = $q->engagement_id || $q->invoices()->whereNull('voided_at')->exists();

        return array_keys(array_filter([
            'edit' => $manage && in_array($s, ['draft', 'pending_approval', 'approved'], true),
            'submit' => $manage && $s === 'draft',
            'decide' => $u->can('quotations.approve') && $s === 'pending_approval' && ! $author, // nobody approves their own prices
            'send' => $manage && ($s === 'approved' || ($s === 'sent' && $open)),
            'answer' => $manage && $waiting && $open,
            'revise' => $manage && ($waiting || in_array($s, ['declined', 'withdrawn'], true)),
            'withdraw' => $manage && (in_array($s, Quotation::OPEN, true) || ($s === 'accepted' && ! $used)),
            'engagement' => $u->can('engagements.manage') && $s === 'accepted' && $q->client_id && ! $q->engagement_id,
            'invoice' => $u->can('finance.manage') && $s === 'accepted' && $q->client_id && $this->remaining($q) > 0,
        ]));
    }

    public function save(?Quotation $q, array $d, User $by): Quotation
    {
        return DB::transaction(function () use ($q, $d, $by) {
            $items = collect($d['items'])->map(fn ($i) => ['description' => $i['description'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'amount' => round($i['quantity'] * $i['unit_price'], 2)]);
            $subtotal = round($items->sum('amount'), 2);
            $discount = round((float) ($d['discount'] ?? 0), 2);
            if ($discount >= $subtotal) {
                $this->stop($subtotal > 0 ? 'The discount must be less than the price.' : 'Enter a price for at least one item.', $subtotal > 0 ? 'discount' : 'items');
            }
            $tax = round(($subtotal - $discount) * $d['tax_rate'] / 100, 2);
            unset($d['items']);
            $facts = ['discount' => $discount, 'subtotal' => $subtotal, 'tax' => $tax, 'total' => round($subtotal - $discount + $tax, 2), 'prepared_by' => $by->id] + $d;
            if ($q) {
                // A change after approval needs a new approval.
                $q->update($facts + ['status' => 'draft', 'decided_by' => null, 'decided_at' => null, 'decision_note' => null]);
                $q->items()->delete();
            } else {
                $q = Quotation::create($facts + ['created_by' => $by->id]);
            }
            $q->items()->createMany($items->all());
            $this->moveLead($q, 'proposal_prepared');

            return $q;
        });
    }

    public function submit(Quotation $q): void
    {
        $this->inTime($q);
        $q->update(['status' => 'pending_approval', 'decision_note' => null]);
        $this->inbox->tell($this->inbox->holders('quotations.approve'), ActivityLog::record('submitted', $q, "Quotation {$q->code} for {$q->business()} needs approval"));
    }

    public function decide(Quotation $q, bool $approved, ?string $note, User $by): void
    {
        $q->update(['status' => $approved ? 'approved' : 'draft', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        $this->inbox->tell($this->owners($q), ActivityLog::record($approved ? 'approved' : 'returned', $q, "Quotation {$q->code} ".($approved ? 'approved' : 'sent back')));
    }

    /** Opens the private link and, if wanted, emails it. Sending again keeps the same link. */
    public function send(Quotation $q, bool $email): void
    {
        $this->inTime($q);
        $to = $q->recipient()['email'];
        if ($email && ! $to) {
            $this->stop('This person has no email address. Copy the link and send it another way.', 'email');
        }
        if (! $q->token) {
            $token = Str::random(43);
            $q->fill(['token' => $token, 'token_hash' => hash('sha256', $token)]);
        }
        $q->fill(['status' => 'sent', 'sent_at' => $q->sent_at ?? now(), 'email_status' => $email ? 'pending' : ($q->email_status ?? 'not_emailed')])->save();
        ActivityLog::record('sent', $q, "Quotation {$q->code} sent to {$q->business()}");
        $this->moveLead($q, 'proposal_sent');
        if ($email) {
            // After the answer to the person, so a slow mail server delays nobody.
            DB::afterCommit(fn () => app()->terminating(fn () => $this->deliver($q, $to)));
        }
    }

    private function deliver(Quotation $q, string $to): void
    {
        try {
            Notification::route('mail', $to)->notifyNow(new QuotationMail($q));
            $status = ProjectAlerts::emailReady() ? 'sent' : 'logged';
        } catch (Throwable $e) {
            report($e);
            $status = 'failed';
        }
        Quotation::whereKey($q->id)->toBase()->update(['email_status' => $status]);
    }

    /** @param string $answer accepted, changes_requested or declined */
    public function answer(Quotation $q, string $answer, ?string $name, ?string $note, string $channel, ?User $by = null): void
    {
        $q->update(['status' => $answer, 'answered_at' => now(), 'answered_by' => $name, 'answer_note' => $note, 'answer_channel' => $channel, 'answer_recorded_by' => $by?->id, 'opened_at' => $q->opened_at ?? ($by ? null : now())]);
        $what = ['accepted' => 'accepted', 'changes_requested' => 'asked for changes to', 'declined' => 'declined'][$answer];
        $people = $this->owners($q);
        if ($answer === 'accepted') {
            $people = $people->merge($this->inbox->holders('finance.manage'));
            if ($q->client) {
                $this->onboarding->complete($q->client, 'proposal');
            }
        }
        if ($answer !== 'declined') {
            $this->moveLead($q, 'negotiation');
        }
        $this->inbox->tell($people, ActivityLog::record($answer, $q, "{$q->business()} $what quotation {$q->code}"));
    }

    /** A copy to change. The old one closes at once, so the client cannot accept a price that is being revised. */
    public function revise(Quotation $q, User $by): Quotation
    {
        return DB::transaction(function () use ($q, $by) {
            $version = $q->version + 1;
            $base = preg_replace('/-V\d+$/', '', $q->code);
            if (Quotation::where('code', "$base-V$version")->exists()) {
                $this->stop('There is already a newer version of this quotation.');
            }
            $new = Quotation::create($q->only('lead_id', 'client_id', 'subtotal', 'tax', 'total', ...self::TEXT) + ['code' => "$base-V$version", 'version' => $version, 'replaces_id' => $q->id,
                'valid_until' => $q->valid_until->max(today()->addDays(14))->toDateString(), 'created_by' => $by->id, 'prepared_by' => $by->id]);
            $new->items()->createMany($q->items()->get()->map->only('description', 'quantity', 'unit_price', 'amount')->all());
            $q->update(['status' => 'replaced']);

            return $new;
        });
    }

    public function withdraw(Quotation $q, string $reason): void
    {
        $q->update(['status' => 'withdrawn', 'withdrawn_reason' => $reason]);
    }

    /** The price was approved inside and accepted outside, so the engagement needs no second approval. */
    public function engagement(Quotation $q, User $by): Engagement
    {
        $e = Engagement::create(['client_id' => $q->client_id, 'lead_id' => $q->lead_id, 'service_category_id' => $q->service_category_id, 'title' => $q->title, 'scope' => $q->scope, 'contract_value' => $q->net(), 'status' => 'approved',
            'created_by' => $by->id, 'decided_by' => $q->decided_by, 'decided_at' => $q->decided_at, 'decision_note' => "From accepted quotation {$q->code}"]);
        $q->update(['engagement_id' => $e->id]);
        $this->onboarding->complete($e->client, 'proposal');

        return $e;
    }

    // ---- Invoices ---------------------------------------------------------------

    /** What has not been invoiced yet, before VAT. */
    public function remaining(Quotation $q): float
    {
        return round($q->net() - (float) $q->invoices()->whereNull('voided_at')->sum('subtotal'), 2);
    }

    public function invoice(Quotation $q, float $percent, string $date, string $due, User $by): Invoice
    {
        $amount = round($q->net() * $percent / 100, 2);
        if ($amount <= 0) {
            $this->stop('This percentage is too small to invoice.', 'percent');
        }
        $whole = $amount >= $q->net() && $this->remaining($q) >= $q->net();
        $share = rtrim(rtrim(number_format($percent, 2), '0'), '.');
        $discount = $q->discount > 0 ? [['description' => 'Discount', 'quantity' => 1, 'unit_price' => -$q->discount, 'amount' => -$q->discount]] : [];

        return $this->charge($q, $amount, "$share% of quotation {$q->code}: {$q->title}", $date, $due, $by, 'percent', $whole ? [...$q->items->map->only('description', 'quantity', 'unit_price', 'amount')->all(), ...$discount] : null);
    }

    /** Invoices part of an accepted quotation. All of them together never pass its price. */
    public function charge(Quotation $q, float $amount, string $text, string $date, string $due, User $by, string $field = 'form', ?array $items = null): Invoice
    {
        $left = $this->remaining($q);
        if ($left <= 0 || $amount > $left + 1) {
            $this->stop('Only KES '.number_format(max(0, $left), 2).' before VAT is left to invoice, which is '.rtrim(rtrim(number_format(max(0, 100 * $left / $q->net()), 2), '0'), '.').'% of the quotation.', $field);
        }
        // The last invoice takes what is left, so that they add up to the quotation exactly.
        $last = abs($left - $amount) <= 1;
        $subtotal = $last ? $left : $amount;
        $tax = $last ? round($q->tax - (float) $q->invoices()->whereNull('voided_at')->sum('tax'), 2) : round($subtotal * $q->tax_rate / 100, 2);
        $invoice = Invoice::create(['client_id' => $q->client_id, 'project_id' => $q->engagement?->project?->id, 'quotation_id' => $q->id, 'invoice_date' => $date, 'due_date' => $due,
            'description' => Str::limit($text, 490), 'subtotal' => $subtotal, 'tax' => $tax, 'total' => round($subtotal + $tax, 2), 'created_by' => $by->id]);
        $invoice->items()->createMany($items ?? [['description' => Str::limit($text, 250), 'quantity' => 1, 'unit_price' => $subtotal, 'amount' => $subtotal]]);

        return $invoice;
    }
    // ---- Reminders ---------------------------------------------------------------

    /** Tells the owner once when a quotation is about to run out with no answer. */
    public function remind(): int
    {
        $rows = Quotation::with('lead', 'client')->whereIn('status', Quotation::WAITING)->where('valid_until', '<=', today()->addDays(3)->toDateString())
            ->whereNotIn('id', ActivityLog::where('subject_type', 'quotation')->where('action', 'expiring')->select('subject_id'))->get();
        $rows->each(fn ($q) => $this->inbox->tell($this->owners($q), ActivityLog::record('expiring', $q, "Quotation {$q->code} for {$q->business()} ".($q->expired() ? 'ran out on ' : 'runs out on ').$q->valid_until->format('j F').' with no final answer')));

        return $rows->count();
    }

    /** Whoever prepared it and whoever looks after the client, or everyone who prepares quotations. */
    private function owners(Quotation $q): Collection
    {
        $ids = array_filter([$q->created_by, $q->prepared_by, $q->client?->account_manager_id ?? $q->lead?->assigned_to]);
        $people = User::where('active', true)->with('role.permissions')->whereIn('id', $ids)->get()->filter(fn ($u) => $u->hasPermission('quotations.view'));

        return $people->isNotEmpty() ? $people : $this->inbox->holders('quotations.manage');
    }

    /** Only ever forwards. */
    private function moveLead(Quotation $q, string $stage): void
    {
        $lead = $q->lead;
        if ($lead && ! in_array($lead->stage, ['won', 'lost'], true) && array_search($lead->stage, Lead::STAGES, true) < array_search($stage, Lead::STAGES, true)) {
            $lead->update(['stage' => $stage]);
        }
    }

    private function inTime(Quotation $q): void
    {
        if ($q->valid_until->lt(today())) {
            $this->stop('The "valid until" date has passed. Edit the quotation and choose a later date first.');
        }
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
