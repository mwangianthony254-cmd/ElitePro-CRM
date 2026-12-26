<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientFollowup;
use App\Models\LoyaltyBenefit;
use App\Models\LoyaltyEntry;
use App\Models\LoyaltySetting;
use App\Models\Referrer;
use App\Models\SupportPackage;
use App\Models\Training;
use App\Services\ClientCare;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Keeping clients: who needs a call, points and benefits. */
class ClientCareController extends Controller
{
    public function __construct(private ClientCare $care) {}

    public function attention()
    {
        return $this->care->attention();
    }

    public function followups(Request $request)
    {
        $q = ClientFollowup::with('client', 'assignee', 'package')->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', $request->user()->id));
        $request->status === 'done' ? $q->whereNotNull('done_at')->latest('done_at') : $q->whereNull('done_at')->orderBy('due_on')->orderBy('id');

        return $this->page($request, $q);
    }

    public function plan(Request $request)
    {
        $d = $request->validate(['client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at')], 'reason' => ['required', Rule::in(ClientFollowup::REASONS)], 'note' => 'nullable|string|max:1000', 'due_on' => 'required|date|after_or_equal:today', 'assigned_to' => ['required', Rule::exists('users', 'id')->where('active', true)]]);

        return response()->json(ClientFollowup::create($d + ['created_by' => $request->user()->id])->load('client', 'assignee'), 201);
    }

    public function finish(Request $request, int $id)
    {
        $this->care->finish(ClientFollowup::findOrFail($id), $request->validate(['outcome' => ['required', Rule::in(ClientFollowup::OUTCOMES)], 'type' => 'required|in:call,email,whatsapp,meeting', 'result' => 'required|string|max:3000', 'again_on' => 'nullable|date|after:today']), $request->user());

        return ClientFollowup::with('client', 'assignee')->findOrFail($id);
    }

    public function loyalty()
    {
        $top = LoyaltyEntry::join('clients', 'clients.id', '=', 'loyalty_entries.client_id')->groupBy('clients.id', 'clients.name')->selectRaw("clients.id, clients.name, sum(points)::int as balance, coalesce(sum(points) filter (where kind = 'earned'), 0)::int as earned, coalesce(-sum(points) filter (where kind = 'redeemed'), 0)::int as redeemed")->orderByDesc('balance')->orderBy('clients.name')->limit(200)->get();

        return ['settings' => LoyaltySetting::current()->only('points_on', 'kes_per_point', 'referral_rate', 'quiet_days'), 'benefits' => LoyaltyBenefit::orderByDesc('active')->orderBy('points')->get(), 'clients' => $top];
    }

    public function settings(Request $request)
    {
        LoyaltySetting::current()->update($request->validate(['points_on' => 'required|boolean', 'kes_per_point' => 'required|integer|between:1,1000000', 'referral_rate' => 'required|numeric|between:0,50', 'quiet_days' => 'required|integer|between:14,730']));

        return $this->loyalty();
    }

    public function benefit(Request $request, ?int $id = null)
    {
        $d = $request->validate(['name' => 'required|string|max:200', 'kind' => 'required|in:training,consultation,discount,other', 'points' => 'required|integer|between:1,10000000', 'description' => 'nullable|string|max:1000', 'active' => 'boolean']);
        $id ? LoyaltyBenefit::findOrFail($id)->update($d) : LoyaltyBenefit::create($d);

        return $this->loyalty();
    }

    /** Everything about keeping one client, for their profile. */
    public function client(Request $request, int $id)
    {
        $c = Client::visibleTo($request->user())->findOrFail($id);
        $r = Referrer::with(Referrer::PERSON)->where('client_id', $id)->first();

        return ['points_on' => LoyaltySetting::current()->points_on, 'balance' => $this->care->balance($id), 'entries' => LoyaltyEntry::with('creator')->where('client_id', $id)->latest('id')->limit(100)->get(), 'benefits' => LoyaltyBenefit::where('active', true)->orderBy('points')->get(),
            'referrer' => $r ? ReferralController::person($r) : null, 'referred' => $r ? $r->leads()->latest('id')->get(['id', 'code', 'business_name', 'stage', 'referred_at']) : [],
            'followups' => ClientFollowup::with('assignee')->where('client_id', $id)->orderByRaw('done_at is not null')->orderByDesc('done_at')->orderBy('due_on')->limit(50)->get(), 'packages' => SupportPackage::where('client_id', $id)->latest('ends_on')->get(['id', 'code', 'name', 'starts_on', 'ends_on', 'active']),
            'trainings' => Training::with('course:id,title')->withCount(['enrolments', 'enrolments as certified_count' => fn ($e) => $e->whereNotNull('certified_at')])->withMin('sessions as starts_at', 'starts_at')->where('client_id', $id)->latest('id')->get(['id', 'code', 'course_id', 'title', 'status']),
            'recommended' => $this->care->recommend($c)];
    }

    public function redeem(Request $request, int $id)
    {
        $d = $request->validate(['benefit_id' => 'required|exists:loyalty_benefits,id', 'note' => 'nullable|string|max:200']);
        $this->care->redeem(Client::findOrFail($id), LoyaltyBenefit::findOrFail($d['benefit_id']), $d['note'] ?? null, $request->user());

        return $this->client($request, $id);
    }

    public function adjust(Request $request, int $id)
    {
        $d = $request->validate(['points' => 'required|integer|not_in:0|between:-1000000,1000000', 'reason' => 'required|string|max:300']);
        $this->care->adjust(Client::findOrFail($id), $d['points'], $d['reason'], $request->user());

        return $this->client($request, $id);
    }
}
