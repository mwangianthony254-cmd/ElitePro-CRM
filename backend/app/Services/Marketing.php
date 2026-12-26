<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ClientContact;
use App\Models\ContentItem;
use App\Models\ContentQuota;
use App\Models\Document;
use App\Models\MarketingAccount;
use App\Models\MarketingLink;
use App\Models\User;
use App\Notifications\MarketingMail;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Content from idea to proof: what was promised, planned, approved and published. */
class Marketing
{
    /** Content that can still be worked on. */
    public const EDITABLE = ['draft', 'changes', 'waiting', 'approved'];

    public function __construct(private Inbox $inbox, private DocumentStore $store) {}

    // ---- Promised against published ------------------------------------------------

    /** Content counts on the day it was planned for, so a late post still settles its own day. Quotas must be loaded. */
    public function delivery(MarketingAccount $a, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $from = $from->max($a->starts_on->toImmutable())->startOfDay();
        $to = ($a->ends_on ? $to->min($a->ends_on->toImmutable()) : $to)->startOfDay();
        if ($to->lt($from) || $a->quotas->isEmpty()) {
            return collect();
        }
        // An account that ended is judged on the whole period, a running one up to yesterday.
        $until = $to->min(CarbonImmutable::yesterday());
        $days = (int) $from->diffInDays($to) + 1;
        $gone = $until->lt($from) ? 0 : (int) $from->diffInDays($until) + 1;
        $rows = DB::table('content_items')->where('marketing_account_id', $a->id)->where('status', '!=', 'skipped')->whereBetween('planned_at', [$from, $to->endOfDay()])
            ->selectRaw("channel, kind, planned_at::date as day, sum(quantity) as planned, coalesce(sum(published_quantity) filter (where status = 'published'), 0) as published")->groupByRaw('1, 2, 3')->get()->groupBy(fn ($r) => "{$r->channel}/{$r->kind}");

        return $a->quotas->map(function (ContentQuota $q) use ($rows, $days, $gone, $until) {
            $mine = $rows["{$q->channel}/{$q->kind}"] ?? collect();
            $each = ['day' => 1, 'week' => 7, 'month' => 365 / 12][$q->per];
            // Ten stories today do not make up for none yesterday.
            $credit = fn ($r) => $q->per === 'day' ? min($q->quantity, $r->published) : (int) $r->published;
            $due = (int) floor($q->quantity * $gone / $each + 1e-9);
            $done = (int) $mine->sum($credit);
            $before = (int) $mine->filter(fn ($r) => $r->day <= $until->toDateString())->sum($credit);

            return ['id' => $q->id, 'channel' => $q->channel, 'kind' => $q->kind, 'quantity' => $q->quantity, 'per' => $q->per, 'promised' => (int) round($q->quantity * $days / $each),
                'planned' => (int) $mine->sum('planned'), 'published' => (int) $mine->sum('published'), 'counted' => $done, 'due' => $due, 'behind' => max(0, $due - ($q->per === 'day' ? $before : $done))];
        });
    }

    /** Drafts for everything promised in one week that is not planned yet. */
    public function fill(MarketingAccount $a, CarbonImmutable $monday, User $by): int
    {
        return DB::transaction(function () use ($a, $monday, $by) {
            $a = $this->open($a->id)->load('quotas');
            $first = $monday->max($a->starts_on->toImmutable())->max(CarbonImmutable::today());
            $last = $a->ends_on ? $monday->addDays(6)->min($a->ends_on->toImmutable()) : $monday->addDays(6);
            $added = 0;
            foreach ($a->quotas as $q) {
                $planned = DB::table('content_items')->where(['marketing_account_id' => $a->id, 'channel' => $q->channel, 'kind' => $q->kind])->where('status', '!=', 'skipped')->whereBetween('planned_at', [$monday, $monday->addDays(6)->endOfDay()])->selectRaw('planned_at::date as day, sum(quantity) as n')->groupByRaw('1')->pluck('n', 'day');
                if ($q->per === 'day') {
                    for ($d = $first; $d->lte($last); $d = $d->addDay()) {
                        $added += $this->draft($a, $q, $d, $q->quantity - (int) ($planned[$d->toDateString()] ?? 0), $by);
                    }
                } elseif ($q->per === 'week' && $last->gte($first)) {
                    $need = $q->quantity - (int) $planned->sum();
                    $room = (int) $first->diffInDays($last) + 1;
                    for ($i = 0; $i < $need; $i++) {
                        $added += $this->draft($a, $q, $first->addDays((int) floor($i * $room / $need)), 1, $by);
                    }
                }
            }

            return $added;
        });
    }

    /** Stories are one entry with a number; everything else is planned one by one. */
    private function draft(MarketingAccount $a, ContentQuota $q, CarbonImmutable $day, int $need, User $by): int
    {
        $entries = $need <= 0 ? 0 : ($q->kind === 'story' ? 1 : $need);
        for ($i = 0; $i < $entries; $i++) {
            $a->items()->create(['channel' => $q->channel, 'kind' => $q->kind, 'title' => $q->kind === 'story' ? 'Stories to plan' : 'To plan', 'planned_at' => $day->setTime(min(20, 10 + 3 * $i), 0), 'quantity' => $q->kind === 'story' ? $need : 1, 'created_by' => $by->id]);
        }

        return $entries;
    }

    // ---- One piece of content --------------------------------------------------------

    public function save(MarketingAccount $a, ?ContentItem $item, array $d, User $by): ContentItem
    {
        return DB::transaction(function () use ($a, $item, $d, $by) {
            $this->open($a->id);
            if (! $item) {
                return $a->items()->create($d + ['created_by' => $by->id]);
            }
            $item = ContentItem::lockForUpdate()->findOrFail($item->id);
            if (! in_array($item->status, self::EDITABLE, true)) {
                $this->stop('This content is '.$item->status.', so it can no longer be changed.');
            }
            $item->fill($d);
            // What was approved is what goes out. Only the time may move without a new answer.
            if (in_array($item->status, ['waiting', 'approved'], true) && $item->isDirty(['channel', 'kind', 'title', 'caption', 'draft_url', 'topic', 'quantity', 'shows_people', 'permission_note'])) {
                $item->fill(['status' => 'draft'] + self::UNDECIDED);
            }
            $item->save();

            return $item;
        });
    }

    /** A picture or design. New files need a new answer. */
    public function attach(ContentItem $item, UploadedFile $file, User $by): void
    {
        $this->store->transaction(function () use ($item, $file, $by) {
            $i = $this->change($item);
            $this->store->addVersion(Document::create(['title' => "File for {$i->code}", 'category' => 'other', 'owner_type' => 'content_item', 'owner_id' => $i->id, 'created_by' => $by->id]), $file);
        });
    }

    public function detach(ContentItem $item, int $document): void
    {
        DB::transaction(fn () => $this->change($item)->documents()->findOrFail($document)->delete());
    }

    private function change(ContentItem $item): ContentItem
    {
        $this->open($item->marketing_account_id);
        $i = ContentItem::lockForUpdate()->findOrFail($item->id);
        if (! in_array($i->status, self::EDITABLE, true)) {
            $this->stop('This content is '.$i->status.', so it can no longer be changed.');
        }
        if (in_array($i->status, ['waiting', 'approved'], true)) {
            $i->update(['status' => 'draft'] + self::UNDECIDED);
        }

        return $i;
    }

    private const UNDECIDED = ['decided_by' => null, 'client_contact_id' => null, 'decided_at' => null, 'decision_note' => null];

    /** Sends content to whoever approves it. */
    public function submit(MarketingAccount $a, array $ids, User $by): int
    {
        return DB::transaction(function () use ($a, $ids, $by) {
            $this->open($a->id);
            $items = ContentItem::lockForUpdate()->where('marketing_account_id', $a->id)->whereKey($ids)->whereIn('status', ['draft', 'changes'])->get();
            if ($items->isEmpty()) {
                $this->stop('Choose content that has not been sent yet.');
            }
            foreach ($items as $i) {
                if (! $i->caption && ! $i->draft_url && $i->documents()->doesntExist()) {
                    $this->stop("Write the caption, or add a file or link, for \"{$i->title}\" first.");
                }
                if (($i->shows_people || $i->topic === 'testimonial') && ! $i->permission_note) {
                    $this->stop("Say how the people in \"{$i->title}\" agreed to be shown.");
                }
                $i->update(['status' => 'waiting', 'submitted_by' => $by->id] + self::UNDECIDED);
            }
            $n = $items->count();
            $log = ActivityLog::record('submitted', $a, ($n === 1 ? "\"{$items[0]->title}\" is" : "$n pieces of content are")." waiting for approval in {$a->name}");
            // The client is asked by email. Managers are told when they approve, or when no client can be reached.
            $links = $a->client_approves ? $a->links()->with('contact')->get()->filter(fn ($l) => $l->contact->email) : collect();
            $links->each(fn ($l) => $this->mail($l));
            if ($links->isEmpty()) {
                $this->inbox->tell($this->inbox->holders('marketing.manage'), $log);
            }

            return $n;
        });
    }

    /** $contact is the person at the client who answered; empty when the company itself approves. */
    public function decide(ContentItem $item, string $decision, ?string $note, ?User $by, ?ClientContact $contact): void
    {
        DB::transaction(function () use ($item, $decision, $note, $by, $contact) {
            $i = ContentItem::lockForUpdate()->with('account')->findOrFail($item->id);
            if ($i->status !== 'waiting') {
                $this->stop('This content is not waiting for an answer.');
            }
            if ($i->account->client_approves && ! $contact) {
                $this->stop('The client approves this account. Choose who gave you the answer.', 'client_contact_id');
            }
            if (! $i->account->client_approves && in_array($by?->id, [$i->submitted_by, $i->created_by], true)) {
                $this->stop('Someone other than the person who prepared this content must approve it.');
            }
            $i->update(['status' => $decision, 'decision_note' => $note, 'decided_by' => $by?->id, 'client_contact_id' => $contact?->id, 'decided_at' => now()]);
            $text = $decision === 'approved' ? "\"{$i->title}\" is approved and can be published" : "\"{$i->title}\" needs changes";
            $this->inbox->tell($this->people($i->account), ActivityLog::record($decision, $i->account, $text));
        });
    }

    /** Records what is already online. The system does not post anything itself. */
    public function publish(ContentItem $item, array $d, ?UploadedFile $file, User $by): void
    {
        $this->store->transaction(function () use ($item, $d, $file, $by) {
            $i = ContentItem::lockForUpdate()->findOrFail($item->id);
            if ($i->status !== 'approved') {
                $this->stop($i->status === 'published' ? 'This content is already recorded as published.' : 'Only approved content can be published.');
            }
            if (! ($d['url'] ?? null) && ! $file) {
                $this->stop('Add the link, or a screenshot as proof.', 'url');
            }
            if ($file) {
                $doc = Document::create(['title' => "Proof for {$i->code}", 'category' => 'other', 'owner_type' => 'content_item', 'owner_id' => $i->id, 'created_by' => $by->id]);
                $this->store->addVersion($doc, $file);
            }
            $i->update($d + ['status' => 'published', 'published_by' => $by->id]);
        });
    }

    public function skip(ContentItem $item, string $reason): void
    {
        DB::transaction(function () use ($item, $reason) {
            $i = ContentItem::lockForUpdate()->findOrFail($item->id);
            if (! in_array($i->status, self::EDITABLE, true)) {
                $this->stop('This content is already '.$i->status.'.');
            }
            $i->update(['status' => 'skipped', 'skip_reason' => $reason]);
        });
    }

    // ---- People, links and reminders ---------------------------------------------------

    /** Whoever does the work, or the managers when nobody can sign in. */
    public function people(MarketingAccount $a): Collection
    {
        $id = $a->user_id ?? $a->consultant()->first()?->user_id;
        $found = $id ? User::where('active', true)->whereKey($id)->get() : collect();

        return $found->isNotEmpty() ? $found : $this->inbox->holders('marketing.manage');
    }

    /** Sends after the person has their answer, so a slow mail server delays nobody. */
    public function mail(MarketingLink $link): void
    {
        if (! $link->contact->email) {
            $this->stop('There is no email address. Copy the link and send it another way.');
        }
        $save = fn (string $status) => MarketingLink::whereKey($link->id)->toBase()->update(['email_status' => $status]);
        $save('pending');
        DB::afterCommit(fn () => app()->terminating(function () use ($link, $save) {
            try {
                $link->load('contact', 'account');
                Notification::route('mail', $link->contact->email)->notifyNow(new MarketingMail($link, $link->account->client_approves ? $link->account->items()->where('status', 'waiting')->count() : 0));
                $save(ProjectAlerts::emailReady() ? 'sent' : 'logged');
            } catch (Throwable $x) {
                report($x);
                $save('failed');
            }
        }));
    }

    /** Each morning: what should have been published yesterday and was not. Once a day for each account. */
    public function remind(): int
    {
        $sent = 0;
        $day = CarbonImmutable::yesterday();
        foreach (MarketingAccount::with('quotas')->where('status', 'active')->where('starts_on', '<=', $day->toDateString())->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $day->toDateString()))->get() as $a) {
            if (ActivityLog::where(['subject_type' => 'marketing_account', 'subject_id' => $a->id, 'action' => 'content_due'])->where('created_at', '>=', today())->exists()) {
                continue;
            }
            // Daily promises come from the plan of that day; an unplanned day counts in full.
            $short = $this->delivery($a, $day, $day)->where('per', 'day')->sum('behind');
            $late = (int) ContentItem::where('marketing_account_id', $a->id)->whereIn('status', self::EDITABLE)->whereBetween('planned_at', [$day, $day->endOfDay()])->whereNotIn(DB::raw("channel || '/' || kind"), $a->quotas->where('per', 'day')->map(fn ($q) => "{$q->channel}/{$q->kind}"))->sum('quantity');
            if ($n = $short + $late) {
                $this->inbox->tell($this->people($a)->merge($this->inbox->holders('marketing.manage')), ActivityLog::record('content_due', $a, ($n === 1 ? '1 piece' : "$n pieces")." of content for {$a->name} ".($n === 1 ? 'was' : 'were')." not published yesterday"));
                $sent++;
            }
        }

        return $sent;
    }

    private function open(int $id): MarketingAccount
    {
        $a = MarketingAccount::lockForUpdate()->findOrFail($id);
        if ($a->status !== 'active') {
            $this->stop('This account has ended, so it can no longer be changed.');
        }

        return $a;
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
