<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Services\Onboarding;
use App\Services\TierSuggestion;
use App\Support\Kenya;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClientController extends Controller
{
    public const CATEGORIES = ['salon', 'spa', 'barbershop', 'beauty_clinic', 'nail_studio', 'beauty_academy', 'beauty_investor', 'other'];

    public const MODELS = ['employed_staff', 'commission', 'chair_rental', 'mixed', 'franchise', 'mobile'];

    public const STATUSES = ['prospect', 'lead', 'onboarding', 'active', 'inactive', 'completed', 'suspended'];

    public function index(Request $request)
    {
        $q = Client::visibleTo($request->user())
            ->with('primaryContact', 'accountManager', 'services:id,name', 'tier')
            ->withCount(['projects' => fn ($p) => $p->visibleTo($request->user())])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->category, fn ($q, $v) => $q->where('category', $v))
            ->when($request->county, fn ($q, $v) => $q->where('county', $v))
            ->when($request->kind === 'clients', fn ($q) => $q->whereNotIn('status', Client::PROSPECT))
            ->when($request->kind === 'prospects', fn ($q) => $q->whereIn('status', Client::PROSPECT))
            ->when($request->tier_id, fn ($q, $v) => $v === 'none' ? $q->whereNull('tier_id') : $q->where('tier_id', (int) $v))
            ->when($request->service_category_id, fn ($q, $v) => $q->whereHas('services', fn ($s) => $s->whereKey($v)));

        $page = $this->page($request, $this->search($q, $request->search, ['name', 'code', 'county', 'subcounty', 'town', 'location', 'training_needs'])->orderBy('name'));
        if (! $request->user()->can('projects.view_all')) {
            $page->getCollection()->each->makeHidden(Client::COMMERCIAL);
        }

        return $page;
    }

    public function show(Request $request, int $id, TierSuggestion $tiers)
    {
        $user = $request->user();
        $client = Client::visibleTo($user)->findOrFail($id);
        $client->setAttribute('map_location', $client->map_url ?? ($client->latitude !== null ? "{$client->latitude}, {$client->longitude}" : null));
        $client->load(['contacts', 'accountManager', 'services:id,name', 'projects' => fn ($q) => $q->visibleTo($user)->withProgress()->with('manager')]);

        // Consultants get the profile they need to do the work and nothing commercial.
        if (! $user->can('projects.view_all')) {
            $client->projects->each->makeHidden(['budget', 'contract_value']);

            return $client->makeHidden(Client::COMMERCIAL);
        }
        $client->load('onboardingSteps.completedBy', 'interactions.user', 'consultations.host', 'tier');
        $client->setAttribute('tier_suggestion', $tiers->for($client));
        if ($user->can('leads.view')) {
            $client->load('leads:id,code,business_id,stage,source,created_at');
        }
        if ($user->can('assessments.view')) {
            $client->load('assessments.assessor');
        }
        if ($user->can('engagements.view')) {
            $client->load('engagements.serviceCategory:id,name');
        }
        if ($user->can('quotations.view')) {
            $client->load('quotations');
        }
        if ($user->can('finance.view')) {
            $client->load(['invoices' => fn ($q) => $q->withSum('payments as paid', 'amount')]);
        }
        $client->setAttribute('activity', ActivityLog::with('user')->where('subject_type', 'client')->where('subject_id', $client->id)
            ->latest('id')->limit(30)->get(['id', 'user_id', 'action', 'description', 'created_at']));

        return $client;
    }

    public function store(Request $request, Onboarding $onboarding)
    {
        $data = $this->rules($request);

        return DB::transaction(function () use ($request, $data, $onboarding) {
            $client = Client::create(collect($data)->except('contact', 'service_ids')->all() + ['account_manager_id' => $request->user()->id]);
            if ($contact = $this->contact($data)) {
                $client->contacts()->create($contact + ['is_primary' => true]);
            }
            $client->services()->sync($data['service_ids'] ?? []);
            $this->startOnboarding($client, $onboarding);

            return response()->json($client->fresh(), 201);
        });
    }

    public function update(Request $request, Client $client, Onboarding $onboarding)
    {
        $data = $this->rules($request);
        DB::transaction(function () use ($client, $data, $onboarding) {
            $client->update(collect($data)->except('contact', 'service_ids')->all());
            if ($contact = $this->contact($data)) {
                $client->contacts()->updateOrCreate(['is_primary' => true], $contact);
            }
            if (array_key_exists('service_ids', $data)) {
                $client->services()->sync($data['service_ids'] ?? []);
            }
            $this->startOnboarding($client, $onboarding);
        });

        return $client->fresh();
    }

    public function interaction(Request $request, Client $client)
    {
        $data = $request->validate(['type' => 'required|in:note,call,email,whatsapp,meeting', 'body' => 'required|string|max:5000']);

        return response()->json($client->interactions()->create($data + ['user_id' => $request->user()->id])->load('user'), 201);
    }

    public function step(Request $request, Client $client, string $key, Onboarding $onboarding)
    {
        $data = $request->validate(['note' => 'nullable|string|max:500']);
        $onboarding->completeManually($client, $key, $data['note'] ?? null);

        return $client->fresh('onboardingSteps.completedBy');
    }

    public function addContact(Request $request, Client $client)
    {
        return response()->json($client->contacts()->create($request->validate($this->contactRules())), 201);
    }

    public function removeContact(Client $client, int $contact)
    {
        $row = $client->contacts()->findOrFail($contact);
        if ($row->is_primary) {
            $this->refuse('Every client needs a primary contact. Edit the client to change it.');
        }
        $row->delete();

        return response()->noContent();
    }

    public function destroy(Client $client)
    {
        if ($client->projects()->exists() || $client->invoices()->exists()) {
            $this->refuse('This client has projects or invoices. Set the status to inactive instead.');
        }
        $client->delete();

        return response()->noContent();
    }

    /** A business that is only mapped has no onboarding checklist until it becomes a client. */
    private function startOnboarding(Client $client, Onboarding $onboarding): void
    {
        if (in_array($client->status, Client::PROSPECT, true)) {
            return;
        }
        if ($client->onboardingSteps()->doesntExist()) {
            $onboarding->start($client);
        }
        if ($client->services()->exists()) {
            $onboarding->complete($client, 'services');
        }
    }

    /** Researchers often find a phone number before they know whose it is. */
    private function contact(array $data): ?array
    {
        $contact = $data['contact'] ?? [];

        return array_filter($contact) ? ['name' => ($contact['name'] ?? null) ?: 'Name not known yet'] + $contact : null;
    }

    private function contactRules(string $prefix = ''): array
    {
        return collect(['name' => 'required|string|max:255', 'position' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30',
            'whatsapp' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255'])->mapWithKeys(fn ($r, $k) => [$prefix.$k => $r])->all();
    }

    private function rules(Request $request): array
    {
        $options = collect(TierSuggestion::ANSWERS)->map(fn ($answers) => ['nullable', Rule::in(array_keys($answers))])->all();
        $data = $request->validate([
            'name' => 'required|string|max:255', 'category' => ['required', Rule::in(self::CATEGORIES)],
            'subcounty' => 'nullable|string|max:100', 'town' => 'nullable|string|max:100', 'map_location' => 'nullable|string|max:1000',
            'operating_model' => ['nullable', Rule::in(self::MODELS)], 'target_clientele' => 'nullable|string|max:255', 'workstations' => 'nullable|integer|between:0,10000',
            'training_needs' => 'nullable|string|max:5000', 'tier_id' => 'nullable|exists:business_tiers,id',
            'status' => ['required', Rule::in(self::STATUSES)],
            'registration_number' => 'nullable|string|max:100', 'location' => 'nullable|string|max:255', 'county' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255', 'website' => 'nullable|url:http,https|max:255',
            'social_links' => 'nullable|array', 'social_links.*' => 'nullable|string|max:255',
            'business_size' => 'nullable|in:micro,small,medium,large', 'employees' => 'nullable|integer|min:0|max:100000',
            'branches' => 'nullable|integer|min:0|max:10000', 'description' => 'nullable|string|max:5000',
            'operations' => 'nullable|string|max:5000', 'challenges' => 'nullable|string|max:5000',
            'referral_source' => 'nullable|string|max:255', 'account_manager_id' => 'nullable|exists:users,id',
            'service_ids' => 'nullable|array', 'service_ids.*' => 'exists:service_categories,id',
            'contact' => 'required_unless:status,prospect|nullable|array',
        ] + $options + ['contact.name' => 'required_unless:status,prospect|nullable|string|max:255'] + $this->contactRules('contact.'));
        if (array_key_exists('map_location', $data)) {
            $place = Kenya::location($data['map_location']) ?? $this->refuse('Paste a Google Maps link, or a latitude and longitude in Kenya such as -1.2921, 36.8219.', 'map_location');
            unset($data['map_location']);
            $data += $place;
        }

        return $data;
    }
}
