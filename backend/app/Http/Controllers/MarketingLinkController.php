<?php

namespace App\Http\Controllers;

use App\Models\MarketingLink;
use App\Services\Marketing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** What a client sees from their private link: the plan, content to approve, what was published and the results. */
class MarketingLinkController extends Controller
{
    private const SHOWN = ['waiting', 'approved', 'published'];

    public function __construct(private Marketing $marketing) {}

    public function show(string $token)
    {
        $l = $this->find($token);
        if (! $l->opened_at && ! $this->isStaff()) {
            MarketingLink::whereKey($l->id)->toBase()->update(['opened_at' => now()]);
        }
        $a = $l->account->load('client', 'quotas');
        $today = CarbonImmutable::today();
        // Content for approval is shown whatever its date; the rest covers the last and the next two weeks.
        $items = $a->items()->with('documents.latestVersion')->whereIn('status', self::SHOWN)->where(fn ($q) => $q->where('status', 'waiting')->orWhereBetween('planned_at', [$today->subWeeks(2), $today->addWeeks(2)->endOfDay()]))->get();

        return ['name' => $l->contact->name, 'business' => $a->client?->name, 'title' => $a->name, 'client_approves' => $a->client_approves, 'staff' => $this->isStaff(),
            'items' => $items->map(fn ($i) => $i->only('id', 'channel', 'kind', 'topic', 'title', 'caption', 'draft_url', 'planned_at', 'quantity', 'status', 'published_at', 'published_quantity', 'url') + ['files' => $i->documents->map(fn ($d) => ['id' => $d->id, 'name' => $d->latestVersion?->original_name])]),
            'delivery' => $this->marketing->delivery($a, $today->startOfMonth(), $today)->map(fn ($d) => collect($d)->only('id', 'channel', 'kind', 'quantity', 'per', 'published', 'due', 'behind')),
            'results' => $a->results()->limit(12)->get()->map(fn ($r) => collect($r->toArray())->only('id', 'channel', 'starts_on', 'ends_on', 'reach', 'engagement', 'followers', 'website_visits', 'leads', 'bookings', 'reviews', 'review_score', 'ad_spend'))];
    }

    public function decide(Request $request, string $token, int $id)
    {
        $l = $this->find($token);
        $this->clientOnly('Record the answer on the account page instead.');
        if (! $l->account->client_approves) {
            $this->refuse('This content is approved by our team.');
        }
        $d = $request->validate(['decision' => 'required|in:approved,changes', 'note' => 'required_if:decision,changes|nullable|string|max:1000'], ['note.required_if' => 'Tell us what should change.']);
        $this->marketing->decide($l->account->items()->findOrFail($id), $d['decision'], $d['note'] ?? null, null, $l->contact);

        return $this->show($token);
    }

    public function file(string $token, int $id, int $file)
    {
        return MarketingController::download($this->find($token)->account->items()->whereIn('status', self::SHOWN)->findOrFail($id), $file);
    }

    private function find(string $token): MarketingLink
    {
        $l = MarketingLink::with('contact', 'account')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($l && $l->account->status === 'active' && ! $l->contact->erased_at, 404, 'This link no longer works. Ask Salons Assured for a new one.');

        return $l;
    }
}
