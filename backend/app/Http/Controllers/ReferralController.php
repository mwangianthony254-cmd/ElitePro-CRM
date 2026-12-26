<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Referrer;
use App\Services\Referrals;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** People who send us business, and what they are owed for it. */
class ReferralController extends Controller
{
    public function __construct(private Referrals $referrals) {}

    public function index(Request $request)
    {
        $q = $this->referrals->query()->when($request->referrer_id, fn ($q, $v) => $q->where('leads.referrer_id', $v))->when($request->reward, fn ($q, $v) => $q->whereRaw(Referrals::stage().' = ?', [$v]));
        $page = $this->page($request, $this->search($q, $request->search, ['leads.business_name', 'leads.code'])->latest('leads.referred_at')->latest('leads.id'));

        return $page->through(fn ($l) => $this->row($l));
    }

    private function row(Lead $l): array
    {
        return $l->only('id', 'code', 'business_name', 'referral_rate', 'referred_at', 'client_id', 'stage', 'contract_value', 'client_paid', 'reward_stage', 'closed_at') + ['referrer' => ['id' => $l->referrer->id, 'name' => $l->referrer->who(), 'type' => $l->referrer->type], 'service' => $l->serviceCategory?->name,
            'amount' => $l->reward ? $l->reward->amount : ($l->contract_value !== null ? round($l->contract_value * $l->referral_rate / 100, 2) : null), 'reward' => $l->reward?->only('code', 'status', 'note', 'paid_on', 'decided_at', 'earning_id')];
    }

    public function summary()
    {
        $rows = $this->referrals->query()->get();
        $owed = $rows->whereIn('reward_stage', ['ready', 'approved']);

        return ['referrals' => $rows->count(), 'won' => $rows->where('stage', 'won')->count(), 'value' => (float) $rows->sum('contract_value'), 'to_approve' => $rows->where('reward_stage', 'ready')->count(),
            'owed' => round($owed->sum(fn ($l) => $this->row($l)['amount']), 2), 'paid' => round($rows->where('reward_stage', 'paid')->sum(fn ($l) => $l->reward->amount), 2)];
    }

    public function referrers(Request $request)
    {
        $q = Referrer::with(Referrer::PERSON)->withCount(['leads', 'leads as won_count' => fn ($l) => $l->where('stage', 'won')])->withSum(['rewards as earned' => fn ($w) => $w->where('status', '!=', 'refused')], 'amount')
            ->when($request->type, fn ($q, $v) => $q->where('type', $v))->when($request->search, function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('code', 'ilike', $like)->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', $like))->orWhereHas('consultant', fn ($c) => $c->where('name', 'ilike', $like))->orWhereHas('user', fn ($c) => $c->where('name', 'ilike', $like)));
            });

        return $this->page($request, $q->orderByDesc('active')->latest('id'))->through(fn ($r) => self::person($r) + $r->only('leads_count', 'won_count', 'phone', 'email', 'notes', 'erased_at') + ['earned' => (float) $r->earned]);
    }

    public static function person(Referrer $r): array
    {
        return $r->only('id', 'code', 'type', 'rate', 'active', 'client_id', 'consultant_id', 'user_id') + ['name' => $r->who(), 'url' => $r->url()];
    }

    /** People to choose from when recording a referral. */
    public function options()
    {
        return Referrer::with(Referrer::PERSON)->where('active', true)->whereNull('erased_at')->get()->map(fn ($r) => ['id' => $r->id, 'name' => $r->who(), 'type' => $r->type])->sortBy('name')->values();
    }

    public function store(Request $request)
    {
        $type = $request->validate(['type' => ['required', Rule::in(Referrer::TYPES)]])['type'];
        $key = Referrer::LINKED[$type] ?? null;
        $who = match ($type) {
            'client' => ['client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at'), 'unique:referrers']],
            'consultant' => ['consultant_id' => ['required', Rule::exists('consultants', 'id')->where('status', 'active'), 'unique:referrers']],
            'staff' => ['user_id' => ['required', Rule::exists('users', 'id')->where('active', true)->where(fn ($q) => $q->whereNotExists(fn ($c) => $c->from('consultants')->whereColumn('consultants.user_id', 'users.id'))), 'unique:referrers']],
            default => ['name' => 'required|string|max:255', 'phone' => 'required|string|max:30', 'email' => 'nullable|email|max:255'],
        };
        $d = $request->validate($who + $this->rules($request), [($key ?? 'x').'.unique' => 'This person already has a referral link.', 'user_id.exists' => 'Choose an active member of staff. Consultants have their own type.']);

        return response()->json(self::person(Referrer::create($d + ['type' => $type, 'created_by' => $request->user()->id])->load(Referrer::PERSON)), 201);
    }

    public function update(Request $request, int $id)
    {
        $r = Referrer::findOrFail($id);
        $r->update($request->validate(($r->name ? ['name' => 'required|string|max:255', 'phone' => 'required|string|max:30', 'email' => 'nullable|email|max:255'] : []) + $this->rules($request) + ['active' => 'required|boolean']));

        return self::person($r->load(Referrer::PERSON));
    }

    /** A rate other than the standard one is money, so management sets it. */
    private function rules(Request $request): array
    {
        return ['notes' => 'nullable|string|max:2000'] + ($request->user()->can('loyalty.approve') ? ['rate' => 'nullable|numeric|between:0,50'] : []);
    }

    public function link(Request $request, int $id)
    {
        $d = $request->validate(['referrer_id' => 'required|exists:referrers,id']);
        $this->referrals->link(Lead::findOrFail($id), Referrer::findOrFail($d['referrer_id']), $request->user());

        return ['ok' => true];
    }

    public function decide(Request $request, int $id)
    {
        $d = $request->validate(['decision' => 'required|in:approved,refused', 'note' => 'required_if:decision,refused|nullable|string|max:500']);
        $this->referrals->decide($id, $d['decision'], $d['note'] ?? null, $request->user());

        return $this->row($this->referrals->query()->findOrFail($id));
    }

    public function pay(Request $request, int $id)
    {
        $this->referrals->pay($id, $request->validate(['paid_on' => 'required|date|before_or_equal:today', 'method' => 'required|in:mpesa,bank_transfer,cash,card,other', 'reference' => 'nullable|required_unless:method,cash|string|max:100']), $request->user());

        return $this->row($this->referrals->query()->findOrFail($id));
    }
}
