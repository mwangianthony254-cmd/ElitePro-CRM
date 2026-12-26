<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Consultation;
use App\Models\Engagement;
use App\Models\Lead;
use App\Models\Quotation;
use App\Models\Referrer;
use App\Services\Onboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    private const WITH = ['assignee', 'serviceCategory:id,name', 'client:id,code,name', 'business:id,code,name,status'];

    public function index(Request $request)
    {
        $q = Lead::with(self::WITH)
            ->when($request->stage, fn ($q, $v) => $q->where('stage', $v))
            ->when($request->source, fn ($q, $v) => $q->where('source', $v))
            ->when($request->assigned_to, fn ($q, $v) => $q->where('assigned_to', $v))
            ->when($request->boolean('follow_up_due'), fn ($q) => $q->whereNotIn('stage', ['won', 'lost'])
                ->whereDate('next_follow_up', '<=', today()));

        return $this->page($request, $this->search($q, $request->search, ['business_name', 'contact_name', 'code', 'email', 'phone'])->latest('id'));
    }

    /** Figures for the pipeline page. Won and lost leads count when closed in the last 12 months. */
    public function overview()
    {
        $period = [today()->subYear(), now()];
        $open = fn () => Lead::whereNotIn('stage', ['won', 'lost']);
        $closed = fn ($stage) => Lead::where('stage', $stage)->whereBetween('closed_at', $period);
        $won = $closed('won')->count();
        $total = $won + $closed('lost')->count();
        $brief = ['id', 'business_name', 'contact_name', 'estimated_value', 'stage', 'next_follow_up'];

        return [
            'kpis' => [
                'open' => $open()->count(), 'value' => (float) $open()->sum('estimated_value'),
                'win_rate' => $total ? (int) round(100 * $won / $total) : null, 'closed' => $total,
                'average_won' => ($avg = $closed('won')->avg('estimated_value')) ? (float) $avg : null,
                'follow_ups_due' => $open()->whereDate('next_follow_up', '<=', today())->count(),
            ],
            'pipeline' => Lead::pipeline(fn () => Lead::query(), $period),
            'owners' => Lead::leftJoin('users as u', 'u.id', '=', 'leads.assigned_to')
                ->selectRaw("leads.assigned_to as id, coalesce(u.name, 'Nobody') as name,
                    count(*) filter (where stage not in ('won', 'lost')) as open,
                    coalesce(sum(estimated_value) filter (where stage not in ('won', 'lost')), 0)::float as value,
                    count(*) filter (where stage = 'won' and closed_at between ? and ?) as won,
                    count(*) filter (where stage = 'lost' and closed_at between ? and ?) as lost", [...$period, ...$period])
                ->groupBy('leads.assigned_to', 'u.name')->orderByDesc('value')->limit(8)->get()
                ->filter(fn ($o) => $o->open + $o->won + $o->lost > 0)->values(),
            'quiet' => $open()->select($brief)->selectRaw(Lead::LAST_ACTIVITY.' as last_activity')
                ->whereRaw(Lead::LAST_ACTIVITY.' < ?', [today()->subDays(6)])->orderBy('last_activity')->limit(6)->get()->each->countIdleDays(),
            'follow_ups' => $open()->whereDate('next_follow_up', '<=', today()->addDays(7))->orderBy('next_follow_up')->limit(6)->get($brief),
            'activity' => ActivityLog::with('user')->where('subject_type', 'lead')->latest()->latest('id')->limit(7)
                ->get(['id', 'user_id', 'action', 'subject_id', 'description', 'created_at']),
        ];
    }

    public function show(Lead $lead)
    {
        if (request()->user()->can('quotations.view')) {
            $lead->load('quotations');
        }

        $r = $lead->referrer_id ? Referrer::with(Referrer::PERSON)->find($lead->referrer_id) : null;
        $lead->setAttribute('referred_by', $r ? ['name' => $r->who(), 'type' => $r->type] : null);

        return $lead->load([...self::WITH, 'interactions.user', 'consultations.host']);
    }

    public function store(Request $request)
    {
        $lead = Lead::create($this->rules($request) + ['assigned_to' => $request->user()->id]);

        return response()->json($lead->refresh()->load(self::WITH), 201);
    }

    public function update(Request $request, Lead $lead)
    {
        $lead->update($this->rules($request));

        return $lead->load(self::WITH);
    }

    public function stage(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'stage' => ['required', Rule::in(Lead::STAGES)],
            'lost_reason' => 'required_if:stage,lost|nullable|string|max:255',
        ]);
        if ($lead->stage === 'won') {
            $this->refuse('This lead is already a client.', 'stage');
        }
        if ($data['stage'] === 'won') {
            $this->refuse('Convert the lead to a client to mark it as won.', 'stage');
        }
        $lost = $data['stage'] === 'lost';
        $lead->update(['stage' => $data['stage'], 'lost_reason' => $lost ? $data['lost_reason'] : null, 'closed_at' => $lost ? now() : null]);

        return $lead->load(self::WITH);
    }

    public function interaction(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'type' => 'required|in:note,call,email,whatsapp,meeting',
            'body' => 'required|string|max:5000',
            'next_follow_up' => 'nullable|date',
        ]);
        $lead->interactions()->create(['type' => $data['type'], 'body' => $data['body'], 'user_id' => $request->user()->id]);
        $changes = array_key_exists('next_follow_up', $data) ? ['next_follow_up' => $data['next_follow_up']] : [];
        if ($lead->stage === 'new_enquiry' && $data['type'] !== 'note') {
            $changes['stage'] = 'contacted';
        }
        $lead->update($changes);

        return $this->show($lead);
    }

    public function consultation(Request $request, Lead $lead)
    {
        $data = $request->validate([
            'scheduled_at' => 'required|date', 'channel' => 'required|in:in_person,phone,video,whatsapp',
            'location' => 'nullable|string|max:255', 'host_id' => 'nullable|exists:users,id',
        ]);
        $lead->consultations()->create($data + ['host_id' => $request->user()->id]);
        if (in_array($lead->stage, ['new_enquiry', 'contacted'], true)) {
            $lead->update(['stage' => 'consultation_scheduled']);
        }

        return $this->show($lead);
    }

    public function calendar(Request $request)
    {
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);

        return Consultation::with('lead:id,code,business_name', 'client:id,code,name', 'host')
            ->whereBetween('scheduled_at', [$data['from'].' 00:00:00', $data['to'].' 23:59:59'])
            ->orderBy('scheduled_at')->limit(500)->get();
    }

    public function finishConsultation(Request $request, Consultation $consultation, Onboarding $onboarding)
    {
        $data = $request->validate(['status' => 'required|in:completed,cancelled,no_show', 'outcome' => 'nullable|string|max:5000']);
        $consultation->update($data);
        if ($data['status'] === 'completed') {
            if ($consultation->lead?->stage === 'consultation_scheduled') {
                $consultation->lead->update(['stage' => 'consultation_completed']);
            }
            if ($client = $consultation->client) {
                $onboarding->complete($client, 'consultation');
            }
        }

        return $consultation->fresh(['host']);
    }

    /** Won lead -> client record, onboarding checklist and, if wanted, a draft engagement. */
    public function convert(Request $request, Lead $lead, Onboarding $onboarding)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(ClientController::CATEGORIES)],
            'create_engagement' => 'boolean',
            'engagement_title' => 'required_if:create_engagement,true|nullable|string|max:255',
            'service_category_id' => 'required_if:create_engagement,true|nullable|exists:service_categories,id',
            'contract_value' => 'nullable|numeric|min:0|max:999999999',
        ]);

        return DB::transaction(function () use ($request, $lead, $data, $onboarding) {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($lead->client_id) {
                $this->refuse('This lead has already been converted.');
            }
            // A mapped business becomes the client, so its history stays on one profile.
            $client = $lead->business_id ? Client::lockForUpdate()->find($lead->business_id) : null;
            if (! $client) {
                $client = Client::create([
                    'name' => $lead->business_name, 'category' => $data['category'], 'status' => 'onboarding',
                    'county' => $lead->county, 'challenges' => $lead->enquiry, 'referral_source' => $lead->source,
                    'account_manager_id' => $lead->assigned_to,
                ]);
            } elseif (in_array($client->status, Client::PROSPECT, true)) {
                $client->update(['status' => 'onboarding', 'category' => $data['category'], 'account_manager_id' => $client->account_manager_id ?? $lead->assigned_to]);
            }
            $known = $client->contacts()->where(fn ($q) => $q->where('phone', $lead->phone ?? '')->orWhere('email', $lead->email ?? ''))->exists();
            if (! $known) {
                $client->contacts()->create(['name' => $lead->contact_name, 'phone' => $lead->phone, 'whatsapp' => $lead->phone,
                    'email' => $lead->email, 'is_primary' => $client->contacts()->where('is_primary', true)->doesntExist()]);
            }
            if ($client->onboardingSteps()->doesntExist()) {
                $onboarding->start($client);
            }

            $service = $data['service_category_id'] ?? $lead->service_category_id;
            if ($service) {
                $client->services()->syncWithoutDetaching([$service]);
                $onboarding->complete($client, 'services');
            }
            if ($lead->consultations()->where('status', 'completed')->exists()) {
                $onboarding->complete($client, 'consultation');
            }
            $lead->consultations()->update(['client_id' => $client->id]);
            $contact = $client->contacts()->whereNull('erased_at')->where(fn ($q) => $q->where('phone', $lead->phone ?? '')->orWhere('email', $lead->email ?? ''))->first();
            Quotation::where('lead_id', $lead->id)->toBase()->update(['client_id' => $client->id, 'client_contact_id' => $contact?->id]);
            if ($lead->quotations()->where('status', 'accepted')->exists()) {
                $onboarding->complete($client, 'proposal');
            }

            if ($data['create_engagement'] ?? false) {
                Engagement::create(['client_id' => $client->id, 'lead_id' => $lead->id, 'service_category_id' => $service,
                    'title' => $data['engagement_title'], 'contract_value' => $data['contract_value'] ?? $lead->estimated_value ?? 0,
                    'created_by' => $request->user()->id]);
            }
            $lead->update(['stage' => 'won', 'client_id' => $client->id, 'closed_at' => now(), 'lost_reason' => null]);

            return response()->json($client->fresh(), 201);
        });
    }

    public function destroy(Lead $lead)
    {
        if ($lead->client_id) {
            $this->refuse('A converted lead is part of the client record and cannot be deleted.');
        }
        $lead->delete();

        return response()->noContent();
    }

    private function rules(Request $request): array
    {
        return $request->validate([
            'business_name' => 'required|string|max:255', 'contact_name' => 'required|string|max:255',
            'business_category' => ['nullable', Rule::in(ClientController::CATEGORIES)],
            'phone' => 'nullable|string|max:30|required_without:email', 'email' => 'nullable|email|max:255',
            'county' => 'nullable|string|max:100',
            'source' => ['required', Rule::in(Lead::SOURCES)], 'business_id' => ['nullable', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'service_category_id' => 'nullable|exists:service_categories,id',
            'estimated_value' => 'nullable|numeric|min:0|max:999999999', 'enquiry' => 'nullable|string|max:5000',
            'assigned_to' => 'nullable|exists:users,id', 'next_follow_up' => 'nullable|date',
        ]);
    }
}
