<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consultant;
use App\Models\ContentItem;
use App\Models\ContentQuota;
use App\Models\Document;
use App\Models\MarketingAccount;
use App\Models\MarketingLink;
use App\Models\MarketingResult;
use App\Models\User;
use App\Services\DocumentStore;
use App\Services\Marketing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Digital marketing for clients and for the company itself. */
class MarketingController extends Controller
{
    private const CONTENT = ['campaign', 'decider', 'contact', 'documents.latestVersion'];

    public function __construct(private Marketing $marketing) {}

    public function index(Request $request)
    {
        $q = MarketingAccount::visibleTo($request->user())->with('client', 'consultant', 'user', 'quotas')->withCount(['items as waiting' => fn ($i) => $i->where('status', 'waiting')])
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))->when($request->status, fn ($q, $v) => $q->where('status', $v));
        $page = $this->page($request, $this->search($q, $request->search, ['name', 'code'])->orderBy('status')->orderBy('name'));
        $monday = CarbonImmutable::today()->startOfWeek();
        $page->through(function ($a) use ($monday) {
            $d = $a->status === 'active' ? $this->marketing->delivery($a, $monday, $monday->addDays(6)) : collect();

            return $a->only('id', 'code', 'name', 'status', 'channels', 'client', 'consultant', 'user', 'waiting') + ['week' => ['promised' => $d->sum('promised'), 'published' => $d->sum('counted'), 'behind' => $d->sum('behind')]];
        });

        return $page;
    }

    public function options()
    {
        return ['clients' => Client::whereNotIn('status', Client::PROSPECT)->orderBy('name')->get(['id', 'name']), 'consultants' => Consultant::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'staff' => User::where('active', true)->whereHas('role.permissions', fn ($p) => $p->where('key', 'marketing.deliver'))->whereHas('role', fn ($r) => $r->where('key', '!=', 'consultant'))->orderBy('name')->get(['id', 'name'])];
    }

    public function show(Request $request, int $id)
    {
        $a = $this->find($request, $id)->load('client', 'consultant', 'user', 'quotas', 'campaigns', 'results.campaign');
        $manage = $request->user()->can('marketing.manage');
        $spent = $a->results->whereNotNull('campaign_id')->groupBy('campaign_id')->map(fn ($r) => (float) $r->sum('ad_spend'));

        return $a->toArray() + ['can_deliver' => $request->user()->can('marketing.deliver') && $a->status === 'active', 'can_manage' => $manage, 'spent' => $spent, 'waiting' => $a->items()->where('status', 'waiting')->count(),
            'spent_this_month' => (float) $a->results()->reorder()->where('ends_on', '>=', today()->startOfMonth()->toDateString())->sum('ad_spend'),
            // Only managers see who at the client has a link, and the address itself.
            'contacts' => $manage && $a->client_id ? ClientContact::where('client_id', $a->client_id)->whereNull('erased_at')->orderByDesc('is_primary')->orderBy('id')->get(['id', 'name', 'email']) : [],
            'links' => $manage ? $a->links()->with('contact:id,name,email')->get()->map(fn ($l) => $l->only('id', 'client_contact_id', 'contact', 'opened_at', 'email_status') + ['url' => $l->url()]) : []];
    }

    public function store(Request $request)
    {
        return DB::transaction(function () use ($request) {
            [$data, $quotas] = $this->input($request);
            $a = MarketingAccount::create($data + ['created_by' => $request->user()->id]);
            $this->saveQuotas($a, $quotas);

            return response()->json($a, 201);
        });
    }

    public function update(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $a = MarketingAccount::lockForUpdate()->findOrFail($id);
            [$data, $quotas] = $this->input($request);
            if ($a->client_id !== ($data['client_id'] ? (int) $data['client_id'] : null) && ($a->items()->exists() || $a->links()->exists())) {
                $this->refuse('This account already holds content. Set up a new account for another client.', 'client_id');
            }
            // Content already sent waits for whoever approved this account when it was sent.
            if ($a->client_approves !== (bool) $data['client_approves'] && $a->items()->where('status', 'waiting')->exists()) {
                $this->refuse('Some content is waiting for an answer. Settle that before changing who approves.', 'client_approves');
            }
            $a->update($data);
            $this->saveQuotas($a, $quotas);
        });

        return $this->show($request, $id);
    }

    /** Closes the account and the client's private page, or opens the account again. */
    public function status(Request $request, int $id)
    {
        $d = $request->validate(['status' => 'required|in:active,ended']);
        DB::transaction(function () use ($id, $d) {
            $a = MarketingAccount::lockForUpdate()->findOrFail($id);
            $a->update($d + ($d['status'] === 'ended' ? ['ends_on' => $a->ends_on?->isPast() ? $a->ends_on : today()] : ['ends_on' => null]));
            if ($d['status'] === 'ended') {
                $a->links()->delete();
            }
        });

        return $this->show($request, $id);
    }

    private function input(Request $request): array
    {
        $d = $request->validate([
            'name' => 'required|string|max:255', 'client_id' => ['nullable', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'consultant_id' => ['nullable', Rule::exists('consultants', 'id')->where('status', 'active')->whereNull('deleted_at')], 'user_id' => ['nullable', Rule::exists('users', 'id')->where('active', true)->whereNull('deleted_at')],
            'starts_on' => 'required|date', 'ends_on' => 'nullable|date|after_or_equal:starts_on', 'channels' => 'required|array|min:1', 'channels.*' => ['distinct', Rule::in(MarketingAccount::CHANNELS)],
            'client_approves' => 'required|boolean', 'monthly_ad_budget' => 'nullable|numeric|min:0|max:9999999999', 'brand' => 'nullable|string|max:5000', 'audience' => 'nullable|string|max:5000', 'strategy' => 'nullable|string|max:10000', 'mood_board_url' => 'nullable|url:http,https|max:1000',
            'quotas' => 'present|array|max:30', 'quotas.*.channel' => ['required', Rule::in(MarketingAccount::CHANNELS)], 'quotas.*.kind' => ['required', Rule::in(ContentItem::KINDS)], 'quotas.*.quantity' => 'required|integer|between:1,100', 'quotas.*.per' => ['required', Rule::in(ContentQuota::PER)],
        ], ['channels.required' => 'Choose at least one channel.', 'consultant_id.exists' => 'Choose an active consultant.']);
        if (($d['consultant_id'] ?? null) && ($d['user_id'] ?? null)) {
            $this->refuse('Choose a consultant or a member of staff, not both.', 'user_id');
        }
        if ($d['client_approves'] && ! ($d['client_id'] ?? null)) {
            $this->refuse('There is no client to approve the content of this account.', 'client_approves');
        }
        $quotas = collect($d['quotas'])->map(fn ($q) => collect($q)->only('channel', 'kind', 'quantity', 'per')->all());
        if ($quotas->unique(fn ($q) => "{$q['channel']}/{$q['kind']}")->count() < $quotas->count()) {
            $this->refuse('Each channel and kind of content can be promised once.', 'quotas');
        }

        return [collect($d)->except('quotas')->all() + ['client_id' => null, 'consultant_id' => null, 'user_id' => null], $quotas];
    }

    private function saveQuotas(MarketingAccount $a, $quotas): void
    {
        $keep = $quotas->map(fn ($q) => $a->quotas()->updateOrCreate(['channel' => $q['channel'], 'kind' => $q['kind']], $q)->id);
        $a->quotas()->whereNotIn('id', $keep)->get()->each->delete();
    }

    // ---- Content ----------------------------------------------------------------------

    /** One week or any period of up to two months: the plan, and promised against published. */
    public function content(Request $request, int $id)
    {
        $d = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        [$from, $to] = [CarbonImmutable::parse($d['from']), CarbonImmutable::parse($d['to'])];
        if ($from->diffInDays($to) > 62) {
            $this->refuse('Choose at most two months.', 'to');
        }
        $a = $this->find($request, $id)->load('quotas');

        return ['items' => $a->items()->with(self::CONTENT)->whereBetween('planned_at', [$from, $to->endOfDay()])->get()->map(fn ($i) => $this->item($a, $i, $request->user())), 'delivery' => $this->marketing->delivery($a, $from, $to)];
    }

    /** Everything waiting for an answer, whatever its date. */
    public function waiting(Request $request, int $id)
    {
        $a = $this->find($request, $id);

        return $a->items()->with(self::CONTENT)->where('status', 'waiting')->get()->map(fn ($i) => $this->item($a, $i, $request->user()));
    }

    public function saveItem(Request $request, int $id, ?int $link = null)
    {
        $a = $this->find($request, $id);
        $d = $request->validate(['channel' => ['required', Rule::in($a->channels)], 'kind' => ['required', Rule::in(ContentItem::KINDS)], 'topic' => ['nullable', Rule::in(ContentItem::TOPICS)], 'title' => 'required|string|max:255', 'caption' => 'nullable|string|max:5000', 'draft_url' => 'nullable|url:http,https|max:1000',
            'planned_at' => 'required|date', 'quantity' => 'required|integer|between:1,50', 'campaign_id' => ['nullable', Rule::exists('campaigns', 'id')->where('marketing_account_id', $a->id)], 'shows_people' => 'required|boolean', 'permission_note' => 'nullable|string|max:500'], ['channel.in' => 'Choose a channel of this account.']);
        $day = CarbonImmutable::parse($d['planned_at'])->startOfDay();
        if ($day->lt($a->starts_on) || ($a->ends_on && $day->gt($a->ends_on))) {
            $this->refuse('This day is outside the dates of the account.', 'planned_at');
        }
        $i = $this->marketing->save($a, $link ? $a->items()->findOrFail($link) : null, $d, $request->user());

        return response()->json($this->item($a, $i->load(self::CONTENT), $request->user()), $link ? 200 : 201);
    }

    public function removeItem(Request $request, int $id, int $link)
    {
        DB::transaction(function () use ($request, $id, $link) {
            $i = $this->find($request, $id)->items()->lockForUpdate()->findOrFail($link);
            if ($i->status !== 'draft' || $i->submitted_by) {
                $this->refuse('Content that was sent for approval stays on record. Mark it as skipped instead.');
            }
            $i->documents()->get()->each->delete();
            $i->delete();
        });

        return response()->noContent();
    }

    public function fill(Request $request, int $id)
    {
        $d = $request->validate(['week' => 'required|date_format:Y-m-d']);

        return ['added' => $this->marketing->fill($this->find($request, $id), CarbonImmutable::parse($d['week'])->startOfWeek(), $request->user())];
    }

    public function submit(Request $request, int $id)
    {
        $d = $request->validate(['ids' => 'required|array|max:100', 'ids.*' => 'integer']);

        return ['sent' => $this->marketing->submit($this->find($request, $id), $d['ids'], $request->user())];
    }

    public function decide(Request $request, int $id, int $link)
    {
        $a = $this->find($request, $id);
        $d = $request->validate(['decision' => 'required|in:approved,changes', 'note' => 'required_if:decision,changes|nullable|string|max:1000', 'client_contact_id' => ['nullable', Rule::exists('client_contacts', 'id')->where('client_id', $a->client_id ?? 0)->whereNull('erased_at')]], ['note.required_if' => 'Say what should change.']);
        $contact = $a->client_approves && ($d['client_contact_id'] ?? null) ? ClientContact::find($d['client_contact_id']) : null;
        $this->marketing->decide($i = $a->items()->findOrFail($link), $d['decision'], $d['note'] ?? null, $request->user(), $contact);

        return $this->item($a, $i->fresh(self::CONTENT), $request->user());
    }

    public function publish(Request $request, int $id, int $link)
    {
        $a = $this->find($request, $id);
        $i = $a->items()->findOrFail($link);
        $d = $request->validate(['published_at' => 'required|date|before_or_equal:now', 'published_quantity' => 'required|integer|between:1,50', 'url' => 'nullable|url:http,https|max:1000', 'file' => ['nullable', ...DocumentStore::fileRules()]]);
        unset($d['file']);
        $this->marketing->publish($i, $d, $request->file('file'), $request->user());

        return $this->item($a, $i->fresh(self::CONTENT), $request->user());
    }

    public function skip(Request $request, int $id, int $link)
    {
        $this->marketing->skip($this->find($request, $id)->items()->findOrFail($link), $request->validate(['reason' => 'required|string|max:500'])['reason']);

        return response()->noContent();
    }

    public function addFile(Request $request, int $id, int $link)
    {
        $a = $this->find($request, $id);
        $request->validate(['file' => ['required', ...DocumentStore::fileRules()]]);
        $this->marketing->attach($i = $a->items()->findOrFail($link), $request->file('file'), $request->user());

        return $this->item($a, $i->fresh(self::CONTENT), $request->user());
    }

    public function removeFile(Request $request, int $id, int $link, int $file)
    {
        $a = $this->find($request, $id);
        $this->marketing->detach($i = $a->items()->findOrFail($link), $file);

        return $this->item($a, $i->fresh(self::CONTENT), $request->user());
    }

    public function file(Request $request, int $id, int $link, int $file)
    {
        return self::download($this->find($request, $id)->items()->findOrFail($link), $file);
    }

    public static function download(ContentItem $i, int $file)
    {
        $v = Document::where(['owner_type' => 'content_item', 'owner_id' => $i->id])->with('latestVersion')->findOrFail($file)->latestVersion;
        abort_unless($v && Storage::disk('local')->exists($v->path), 404, 'This file is not available.');

        return Storage::disk('local')->download($v->path, $v->original_name, ['Content-Type' => $v->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function item(MarketingAccount $a, ContentItem $i, User $u): array
    {
        $manage = $u->can('marketing.manage');
        $out = $i->only('id', 'code', 'channel', 'kind', 'topic', 'title', 'caption', 'draft_url', 'planned_at', 'quantity', 'shows_people', 'permission_note', 'status', 'campaign_id', 'campaign', 'decision_note', 'decided_at', 'published_at', 'published_quantity', 'url', 'skip_reason', 'submitted_by');

        return $out + ['decided_by' => $i->contact?->name ?? $i->decider?->name, 'files' => $i->documents->map(fn ($d) => ['id' => $d->id, 'name' => $d->latestVersion?->original_name, 'proof' => str_starts_with($d->title, 'Proof')]),
            'can_decide' => $manage && $i->status === 'waiting' && ($a->client_approves || ! in_array($u->id, [$i->submitted_by, $i->created_by], true))];
    }

    // ---- Campaigns and results --------------------------------------------------------------

    public function saveCampaign(Request $request, int $id, ?int $link = null)
    {
        $a = $this->find($request, $id);
        $d = $request->validate(['name' => 'required|string|max:255', 'objective' => 'nullable|string|max:1000', 'audience' => 'nullable|string|max:1000', 'starts_on' => 'required|date', 'ends_on' => 'required|date|after_or_equal:starts_on', 'budget' => 'nullable|numeric|min:0|max:9999999999']);
        $link ? $a->campaigns()->findOrFail($link)->update($d) : $a->campaigns()->create($d);

        return $this->show($request, $id);
    }

    public function saveResult(Request $request, int $id, ?int $link = null)
    {
        $a = $this->find($request, $id);
        $d = $request->validate(['channel' => ['required', Rule::in($a->channels)], 'campaign_id' => ['nullable', Rule::exists('campaigns', 'id')->where('marketing_account_id', $a->id)], 'starts_on' => 'required|date', 'ends_on' => 'required|date|after_or_equal:starts_on|before_or_equal:today', 'review_score' => 'nullable|numeric|between:1,5',
            'ad_spend' => 'nullable|numeric|min:0|max:9999999999', 'ad_income' => 'nullable|numeric|min:0|max:99999999999', 'note' => 'nullable|string|max:1000'] + array_fill_keys(MarketingResult::COUNTS, 'nullable|integer|min:0|max:2000000000'), ['channel.in' => 'Choose a channel of this account.']);
        if (collect($d)->only([...MarketingResult::COUNTS, 'review_score', 'ad_spend', 'ad_income'])->whereNotNull()->isEmpty()) {
            $this->refuse('Fill in at least one figure.');
        }
        DB::transaction(function () use ($a, $d, $link, $request) {
            MarketingAccount::lockForUpdate()->findOrFail($a->id);
            // The same days twice would count twice in every total.
            if ($a->results()->where('channel', $d['channel'])->where('campaign_id', $d['campaign_id'] ?? null)->where('starts_on', '<=', $d['ends_on'])->where('ends_on', '>=', $d['starts_on'])->when($link, fn ($q) => $q->where('id', '!=', $link))->exists()) {
                $this->refuse('Results for some of these days are already recorded for this channel.', 'starts_on');
            }
            $link ? $a->results()->findOrFail($link)->update($d) : $a->results()->create($d + ['created_by' => $request->user()->id]);
        });

        return $this->show($request, $id);
    }

    public function removeResult(Request $request, int $id, int $link)
    {
        $this->find($request, $id)->results()->findOrFail($link)->delete();

        return $this->show($request, $id);
    }

    // ---- The client's private page ------------------------------------------------------------

    public function invite(Request $request, int $id)
    {
        $a = $this->find($request, $id);
        if ($a->status !== 'active') {
            $this->refuse('This account has ended.');
        }
        $d = $request->validate(['client_contact_id' => ['required', Rule::exists('client_contacts', 'id')->where('client_id', $a->client_id ?? 0)->whereNull('erased_at')], 'email' => 'required|boolean']);
        $link = MarketingLink::firstOrCreate(['marketing_account_id' => $a->id, 'client_contact_id' => $d['client_contact_id']], ['email_status' => 'not_emailed']);
        if ($d['email']) {
            $this->marketing->mail($link->load('contact'));
        }

        return $this->show($request, $id);
    }

    public function closeLink(Request $request, int $id, int $link)
    {
        $this->find($request, $id)->links()->findOrFail($link)->delete();

        return $this->show($request, $id);
    }

    private function find(Request $request, int $id): MarketingAccount
    {
        return MarketingAccount::visibleTo($request->user())->findOrFail($id);
    }
}
