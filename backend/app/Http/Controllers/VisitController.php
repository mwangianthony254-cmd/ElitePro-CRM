<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\Document;
use App\Models\PackageItem;
use App\Models\PrivacyNotice;
use App\Models\Project;
use App\Models\User;
use App\Models\Visit;
use App\Services\DocumentStore;
use App\Services\Pay;
use App\Services\Visits;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class VisitController extends Controller
{
    private const WITH = ['client:id,name,code,county,town', 'consultant', 'serviceCategory', 'project'];

    /** Minutes before the start when check-in opens. */
    private const EARLY = 60;

    /** A phone reading worse than this many metres proves nothing. */
    private const POOR_ACCURACY = 200;

    public function __construct(private Visits $visits, private Pay $pay) {}

    // ---- Lists ---------------------------------------------------------------

    public function index(Request $request)
    {
        $user = $request->user();
        $q = Visit::visibleTo($user)->with(self::WITH)
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v))
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->project_id, fn ($q, $v) => $q->where('project_id', $v));
        if ($request->boolean('attention')) {
            $this->attention($q, $user);
            $q->orderBy('starts_at');
        }
        if ($term = trim((string) $request->search)) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('title', 'ilike', $like)->orWhere('code', 'ilike', $like)->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', $like)));
        }
        $page = $this->page($request, $q->orderByDesc('starts_at')->orderByDesc('id'));
        $page->getCollection()->each(fn ($v) => $this->tidy($user, $v));

        return $page;
    }

    public function week(Request $request)
    {
        $start = $this->monday($request);
        $user = $request->user();
        $rows = Visit::visibleTo($user)->with(self::WITH)->whereBetween('starts_at', [$start, $start->copy()->endOfWeek()])->orderBy('starts_at')->orderBy('id')->get();

        return ['start' => $start->toDateString(), 'drafts' => $rows->where('status', 'draft')->count(), 'attention' => $this->attention(Visit::visibleTo($user), $user)->count(),
            'visits' => $rows->each(fn ($v) => $this->tidy($user, $v))];
    }

    /** Choices for the planning form. */
    public function options()
    {
        return [
            'clients' => Client::orderBy('name')->get(['id', 'name', 'latitude'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'mapped' => $c->latitude !== null]),
            'consultants' => Consultant::where('status', 'active')->whereNotIn('availability', ['unavailable', 'suspended'])->orderBy('name')->get(['id', 'name']),
            'projects' => Project::whereIn('status', Project::OPEN)->orderBy('name')->get(['id', 'name', 'client_id']),
            'items' => PackageItem::where('kind', '!=', 'document')->whereHas('package', fn ($p) => $p->where('active', true)->whereDate('ends_on', '>=', today()))->with('package:id,name,client_id')->get()
                ->map(fn ($i) => ['id' => $i->id, 'client_id' => $i->package->client_id, 'name' => $i->package->name, 'kind' => $i->kind]),
            'contacts' => ClientContact::whereNull('erased_at')->orderByDesc('is_primary')->orderBy('id')->get(['id', 'name', 'client_id']),
        ];
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();
        $v = Visit::visibleTo($user)->with(['client:id,name,code,county,subcounty,town,location,address,map_url,latitude,longitude', 'client.primaryContact:id,client_id,name,phone', 'consultant', 'serviceCategory', 'project',
            'packageItem.package:id,name', 'planner', 'answerContact', 'answerRecorder', 'attendanceRecorder', 'verifier', 'decisionContact', 'decisionRecorder', 'validator', 'reconciler', 'documents.latestVersion'])->findOrFail($id);
        $actions = $this->visits->actions($user, $v);
        $v->setAttribute('actions', $actions);
        $v->setAttribute('check_in_opens_at', $v->starts_at->copy()->subMinutes(self::EARLY));
        $v->setAttribute('check_in_radius', config('sak.check_in_radius'));
        if (in_array('check_in', $actions, true) || in_array('check_out', $actions, true)) {
            $v->setAttribute('location_agreed', $this->agreed($v->consultant_id));
        }
        if ($user->can('visits.plan')) {
            $v->setAttribute('contacts', ClientContact::where('client_id', $v->client_id)->whereNull('erased_at')->orderByDesc('is_primary')->get(['id', 'name']));
            $v->setAttribute('links', $v->invites()->with('contact:id,name,phone,whatsapp')->get()->map(fn ($i) => ['id' => $i->id, 'name' => $i->contact->name, 'phone' => $i->contact->whatsapp ?? $i->contact->phone,
                'email_status' => $i->email_status, 'opened_at' => $i->opened_at, 'url' => $i->url()]));
        }
        if ($this->seesFees($user)) {
            $v->load('agreement:id,code,rate', 'earning:id,visit_id,code,status');
        }
        if ($user->can('complaints.manage')) {
            $v->load('complaints');
        }

        return $this->tidy($user, $v);
    }

    public function performance(Request $request)
    {
        $data = $request->validate(['consultant_id' => 'nullable|integer', 'month' => 'nullable|date_format:Y-m']);
        $own = $request->user()->consultant;
        $c = ! empty($data['consultant_id']) && $request->user()->can('consultants.view') ? Consultant::findOrFail($data['consultant_id']) : ($own ?? abort(404));
        $result = $this->visits->performance($c, Carbon::parse(($data['month'] ?? now()->format('Y-m')).'-01'));
        if ($own?->id !== $c->id && ! $this->seesFees($request->user())) {
            unset($result['fees_validated'], $result['fees_waiting']);
        }

        return $result;
    }

    // ---- Planning --------------------------------------------------------------

    public function store(Request $request)
    {
        $data = $this->rules($request);
        $v = DB::transaction(function () use ($request, $data) {
            $this->checkPlan($data);
            $data = $this->pay->planFee($data);

            return Visit::create($data + ['created_by' => $request->user()->id]);
        });

        return response()->json($this->show($request, $v->id), 201);
    }

    public function update(Request $request, int $id)
    {
        return $this->act($request, $id, 'edit', function (Visit $v) use ($request) {
            $data = $this->rules($request);
            $this->checkPlan($data, $v);
            $data = $this->pay->planFee($data, $v);
            $before = $v->only('consultant_id', 'mode', 'title') + ['s' => $v->starts_at->timestamp, 'e' => $v->ends_at->timestamp];
            $previous = $this->visits->consultantUser($v);
            $v->update($data);
            $v->unsetRelation('consultant')->unsetRelation('client');
            if ($v->status !== 'draft' && $before !== $v->only('consultant_id', 'mode', 'title') + ['s' => $v->starts_at->timestamp, 'e' => $v->ends_at->timestamp]) {
                $this->visits->changed($v, $previous);
            }
        });
    }

    public function destroy(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $this->take($request, $id, 'delete')->delete();
        });

        return response()->noContent();
    }

    /** Sends one visit, or every draft in a week, to the consultant and the client. */
    public function publish(Request $request)
    {
        $data = $request->validate(['id' => 'nullable|integer', 'start' => 'required_without:id|nullable|date']);
        $q = Visit::where('status', 'draft')->with('client', 'consultant')->orderBy('starts_at');
        if (isset($data['id'])) {
            $q->whereKey($data['id']);
        } else {
            $start = $this->monday($request);
            $q->whereBetween('starts_at', [$start, $start->copy()->endOfWeek()]);
        }

        return DB::transaction(function () use ($q) {
            [$ready, $past] = $q->lockForUpdate()->get()->partition(fn ($v) => $v->starts_at->isFuture());
            if ($ready->isEmpty()) {
                $this->refuse($past->isEmpty() ? 'There is nothing to publish.' : 'These drafts are in the past. Change their dates first.');
            }
            $ready->each(fn ($v) => $this->visits->publish($v));

            return ['published' => $ready->count(), 'skipped' => $past->count()];
        });
    }

    /** Copies last week's plan into this week as drafts. */
    public function copyWeek(Request $request)
    {
        $start = $this->monday($request);
        $from = $start->copy()->subWeek();

        return DB::transaction(function () use ($request, $from) {
            $copied = $skipped = 0;
            foreach (Visit::whereBetween('starts_at', [$from, $from->copy()->endOfWeek()])->whereNotIn('status', ['cancelled', 'declined'])->with('packageItem.package')->orderBy('starts_at')->get() as $v) {
                $data = $v->only('client_id', 'project_id', 'package_item_id', 'consultant_id', 'service_category_id', 'title', 'details', 'expected', 'resources', 'mode', 'consultant_fee', 'work_value')
                    + ['starts_at' => $v->starts_at->copy()->addWeek(), 'ends_at' => $v->ends_at->copy()->addWeek(), 'report_due_at' => $v->report_due_at->copy()->addWeek()];
                if ($data['package_item_id'] && ! $this->covers($v->packageItem, $data)) {
                    $data['package_item_id'] = null;
                }
                if ($this->planProblem($data) || $data['starts_at']->isPast()) {
                    $skipped++;

                    continue;
                }
                // A percentage may have changed since last week; a fee that was typed stays as it was.
                if ($v->pay_agreement_id) {
                    $fresh = $this->pay->planFee(['consultant_fee' => null] + $data);
                    $data = $fresh['pay_agreement_id'] ? $fresh : $data;
                }
                Visit::create($data + ['created_by' => $request->user()->id]);
                $copied++;
            }
            if (! $copied) {
                $this->refuse($skipped ? 'Nothing was copied. Those times are taken, past, or the consultants are not available.' : 'There were no visits in the week before.');
            }

            return compact('copied', 'skipped');
        });
    }

    public function cancel(Request $request, int $id)
    {
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        return $this->act($request, $id, 'cancel', fn ($v) => $this->visits->cancel($v, $data['reason']));
    }

    /** Staff write down what the client said by phone or in person. */
    public function answer(Request $request, int $id)
    {
        $data = $request->validate(['answer' => 'required|in:confirmed,reschedule_requested,declined', 'note' => 'required_unless:answer,confirmed|nullable|string|max:1000', 'contact_id' => 'required|integer']);

        return $this->act($request, $id, 'answer', fn ($v) => $this->visits->answer($v, $data['answer'], $data['note'] ?? null, $this->contact($v, $data['contact_id']), $request->user()));
    }

    // ---- Attendance --------------------------------------------------------------

    public function checkIn(Request $request, int $id)
    {
        $d = $request->validate(['latitude' => 'nullable|required_with:longitude|numeric|between:-90,90', 'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0', 'reason' => 'nullable|string|max:500', 'agree' => 'boolean']);

        return $this->act($request, $id, 'check_in', function (Visit $v) use ($d) {
            if (now()->lt($opens = $v->starts_at->copy()->subMinutes(self::EARLY))) {
                $this->refuse('Check-in opens at '.$opens->format('H:i, l j F').'.');
            }
            $set = ['status' => 'in_progress', 'checked_in_at' => now(), 'attendance_note' => $d['reason'] ?? null];
            if ($v->mode === 'on_site') {
                $set += $this->locate($v, $d);
            }
            $v->update($set);
        });
    }

    public function checkOut(Request $request, int $id)
    {
        $d = $request->validate(['latitude' => 'nullable|required_with:longitude|numeric|between:-90,90', 'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180']);

        return $this->act($request, $id, 'check_out', function (Visit $v) use ($d) {
            $set = ['status' => 'report_due', 'checked_out_at' => now()];
            if ($v->mode === 'on_site' && isset($d['latitude']) && $this->agreed($v->consultant_id)) {
                $set += ['check_out_latitude' => $d['latitude'], 'check_out_longitude' => $d['longitude'], 'check_out_distance' => $this->metres($v, $d)];
            }
            $v->update($set);
        });
    }

    /** For a flat battery or a forgotten check-in. The visit is marked so that nobody mistakes it for a phone reading. */
    public function attendance(Request $request, int $id)
    {
        $d = $request->validate(['checked_in_at' => 'required|date|before_or_equal:now', 'checked_out_at' => 'required|date|after:checked_in_at|before_or_equal:now', 'attendance_note' => 'required|string|max:500']);

        return $this->act($request, $id, 'attendance', function (Visit $v) use ($d, $request) {
            if (! Carbon::parse($d['checked_in_at'])->isSameDay($v->starts_at)) {
                $this->refuse('The arrival must be on the day of the visit.', 'checked_in_at');
            }
            $v->update($d + ['status' => 'report_due', 'attendance_recorded_by' => $request->user()->id]);
        });
    }

    // ---- Report and sign-off --------------------------------------------------------

    public function report(Request $request, int $id, DocumentStore $store)
    {
        $d = $request->validate(['activities' => 'required|string|max:10000', 'topics' => 'nullable|string|max:5000', 'attendees' => 'nullable|integer|between:0,10000', 'recommendations' => 'nullable|string|max:5000',
            'challenges' => 'nullable|string|max:5000', 'follow_up' => 'nullable|string|max:5000', 'files' => 'nullable|array|max:10', 'files.*' => DocumentStore::fileRules()]);
        $store->transaction(function () use ($request, $id, $d, $store) {
            $v = $this->take($request, $id, 'report');
            foreach ($d['files'] ?? [] as $file) {
                $doc = Document::create(['title' => mb_substr(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) ?: 'File', 0, 200), 'category' => 'visit_report', 'client_id' => $v->client_id, 'project_id' => $v->project_id,
                    'owner_type' => 'visit', 'owner_id' => $v->id, 'created_by' => $request->user()->id]);
                $store->addVersion($doc, $file);
            }
            $v->update(collect($d)->except('files')->all() + ['status' => 'submitted', 'reported_at' => now(), 'verified_at' => null, 'verified_by' => null]);
            $this->visits->reported($v);
        });

        return $this->show($request, $id);
    }

    public function verify(Request $request, int $id)
    {
        $d = $request->validate(['decision' => 'required|in:accept,return', 'note' => 'required_if:decision,return|nullable|string|max:5000']);

        return $this->act($request, $id, $d['decision'] === 'accept' ? 'verify' : 'return', fn ($v) => $this->visits->verify($v, $d['decision'] === 'accept', $d['note'] ?? null, $request->user()));
    }

    public function decide(Request $request, int $id)
    {
        $d = $request->validate(self::decisionRules() + ['contact_id' => 'required|integer']);

        return $this->act($request, $id, 'decide', fn ($v) => $this->visits->decide($v, $d, $this->contact($v, $d['contact_id']), $request->user()));
    }

    public function validateFee(Request $request, int $id)
    {
        return $this->act($request, $id, 'validate', function (Visit $v) use ($request) {
            $d = $request->validate(['approved_fee' => ['nullable', 'numeric', 'min:0', 'max:'.($v->consultant_fee ?? 0), Rule::requiredIf($v->client_decision === 'partial' && $v->consultant_fee > 0)]],
                ['approved_fee.required' => 'The client approved only part of the work. Enter the fee that applies.', 'approved_fee.max' => 'The fee cannot be more than the planned fee.']);
            $v->update(['status' => 'validated', 'approved_fee' => $d['approved_fee'] ?? $v->consultant_fee ?? 0, 'validated_by' => $request->user()->id, 'validated_at' => now()]);
            $this->pay->fromVisit($v);
        });
    }

    public function reconcile(Request $request, int $id)
    {
        return $this->act($request, $id, 'reconcile', function (Visit $v) use ($request) {
            // Accepting the fee and reconciling the visit are one step, whichever page it is done from.
            if (($e = $v->earning()->with('consultant')->first()) && $e->status === 'earned') {
                $this->pay->decide($e, true, null, $request->user());
            } else {
                $v->update(['status' => 'reconciled', 'reconciled_by' => $request->user()->id, 'reconciled_at' => now()]);
            }
        });
    }

    public static function decisionRules(): array
    {
        return ['decision' => 'required|in:approved,partial,rejected', 'rating' => 'nullable|integer|between:1,5', 'comment' => 'required_unless:decision,approved|nullable|string|max:3000'];
    }

    // ---- Helpers ---------------------------------------------------------------------

    /** Locks the visit, checks the step is allowed for this person now, runs it and returns the result. */
    private function act(Request $request, int $id, string $action, Closure $work)
    {
        DB::transaction(fn () => $work($this->take($request, $id, $action)));

        return $this->show($request, $id);
    }

    private function take(Request $request, int $id, string $action): Visit
    {
        $v = Visit::visibleTo($request->user())->lockForUpdate()->findOrFail($id);
        if (! in_array($action, $this->visits->actions($request->user(), $v), true)) {
            $this->refuse('This step is not open to you at this stage. Refresh the page to see where the visit stands.');
        }

        return $v;
    }

    /** What is waiting for this person. */
    private function attention($q, User $user)
    {
        return $q->where(function ($w) use ($user) {
            $w->whereRaw('false');
            if ($user->can('visits.plan')) {
                $w->orWhereIn('status', ['reschedule_requested', 'declined', 'disputed'])->orWhere(fn ($x) => $x->where('status', 'awaiting_client')->where('starts_at', '<=', now()->addDay()))
                    ->orWhere(fn ($x) => $x->where('status', 'missed')->where('starts_at', '>=', now()->subWeek()))
                    ->orWhere(fn ($x) => $x->where('status', 'verified')->where('verified_at', '<=', now()->subDays(2)));
            }
            if ($user->can('visits.verify')) {
                $w->orWhere('status', 'submitted');
            }
            if ($user->can('visits.validate')) {
                $w->orWhere('status', 'approved');
            }
            if ($user->can('finance.manage')) {
                $w->orWhere('status', 'validated');
            }
            if ($user->can('visits.deliver') && $user->consultant) {
                $w->orWhere(fn ($x) => $x->where('consultant_id', $user->consultant->id)->whereIn('status', ['in_progress', 'report_due', 'returned']));
            }
        });
    }

    private function seesFees(User $user): bool
    {
        return $user->can('visits.plan') || $user->can('finance.view');
    }

    private function tidy(User $user, Visit $v): Visit
    {
        $own = $v->consultant->user_id === $user->id;

        // What the client pays is for the office. The consultant sees their own fee.
        return $this->seesFees($user) ? $v : $v->makeHidden($own ? ['work_value', 'pay_agreement_id'] : ['consultant_fee', 'approved_fee', 'work_value', 'pay_agreement_id']);
    }

    private function monday(Request $request): Carbon
    {
        $request->validate(['start' => 'nullable|date']);

        return Carbon::parse($request->input('start') ?: 'today')->startOfWeek(Carbon::MONDAY);
    }

    private function contact(Visit $v, int $id): ClientContact
    {
        return ClientContact::where('client_id', $v->client_id)->whereNull('erased_at')->find($id) ?? $this->refuse('Choose a contact of this client.', 'contact_id');
    }

    private function agreed(int $consultant): bool
    {
        return Consent::where(['subject_type' => 'consultant', 'subject_id' => $consultant, 'purpose' => 'fieldwork_location'])->whereNull('withdrawn_at')->exists();
    }

    private function metres(Visit $v, array $d): ?int
    {
        return $v->client->latitude === null ? null : Visits::distance((float) $d['latitude'], (float) $d['longitude'], $v->client->latitude, $v->client->longitude);
    }

    /** Checks the phone's position against the business. A written reason lets the visit go ahead, marked for the manager. */
    private function locate(Visit $v, array $d): array
    {
        $reason = trim($d['reason'] ?? '');
        if (! isset($d['latitude'])) {
            return $reason !== '' ? [] : $this->refuse('Share your location, or write why you cannot.', 'location');
        }
        if (! $this->agreed($v->consultant_id)) {
            if (! ($d['agree'] ?? false)) {
                $this->refuse('Agree to share your location first, or write why you cannot.', 'agree');
            }
            Consent::create(['subject_type' => 'consultant', 'subject_id' => $v->consultant_id, 'purpose' => 'fieldwork_location', 'given_on' => today(), 'channel' => 'website',
                'privacy_notice_id' => PrivacyNotice::current('consultants')?->id, 'evidence' => 'Agreed in the system when checking in']);
        }
        $accuracy = (int) round($d['accuracy'] ?? 0);
        if ($accuracy > self::POOR_ACCURACY && $reason === '') {
            $this->refuse("Your phone only knows where you are to within $accuracy metres. Turn on precise location or step outside and try again, or write why you cannot.", 'location');
        }
        $distance = $this->metres($v, $d);
        // Allow for the phone's own error, but never for more than 100 metres of it.
        $outside = $distance !== null && ($accuracy > self::POOR_ACCURACY || $distance > config('sak.check_in_radius') + min($accuracy, 100));
        if ($outside && $reason === '') {
            $far = $distance >= 1000 ? round($distance / 1000, 1).' km' : "$distance metres";
            $this->refuse("You are about $far from {$v->client->name}. Check in when you arrive, or write why you are somewhere else.", 'location');
        }

        return ['check_in_latitude' => $d['latitude'], 'check_in_longitude' => $d['longitude'], 'check_in_distance' => $distance, 'outside_site' => $outside];
    }

    private function rules(Request $request): array
    {
        $d = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at')], 'consultant_id' => 'required|exists:consultants,id', 'title' => 'required|string|max:255',
            'starts_at' => 'required|date|after:now', 'duration' => 'required|integer|between:15,720', 'mode' => 'required|in:on_site,remote',
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('client_id', $request->client_id)->whereNull('deleted_at')], 'package_item_id' => 'nullable|exists:package_items,id',
            'service_category_id' => 'nullable|exists:service_categories,id', 'details' => 'nullable|string|max:5000', 'expected' => 'nullable|string|max:5000', 'resources' => 'nullable|string|max:5000',
            'consultant_fee' => 'nullable|numeric|min:0|max:9999999', 'work_value' => 'nullable|numeric|min:0|max:99999999', 'report_due_at' => 'nullable|date',
        ], ['starts_at.after' => 'Choose a time in the future.']);
        $d['starts_at'] = Carbon::parse($d['starts_at']);
        $d['ends_at'] = $d['starts_at']->copy()->addMinutes((int) $d['duration']);
        $d['report_due_at'] = isset($d['report_due_at']) ? Carbon::parse($d['report_due_at']) : $d['ends_at']->copy()->addDay();
        if ($d['report_due_at']->lt($d['ends_at'])) {
            $this->refuse('The report cannot be due before the visit ends.', 'report_due_at');
        }
        unset($d['duration']);

        return $d;
    }

    private function checkPlan(array $data, ?Visit $v = null): void
    {
        if ($problem = $this->planProblem($data, $v)) {
            $this->refuse($problem[1], $problem[0]);
        }
        if (! empty($data['package_item_id']) && ! $this->covers(PackageItem::with('package')->findOrFail($data['package_item_id']), $data)) {
            $this->refuse('That package belongs to another client or does not cover this date.', 'package_item_id');
        }
    }

    /** @return array{0: string, 1: string}|null the field and what is wrong with it */
    private function planProblem(array $data, ?Visit $v = null): ?array
    {
        // Locking the consultant stops two planners from booking them at the same time.
        $c = Consultant::lockForUpdate()->findOrFail($data['consultant_id']);
        if ($v?->consultant_id !== $c->id && ($c->status !== 'active' || in_array($c->availability, ['unavailable', 'suspended'], true))) {
            return ['consultant_id', "{$c->name} is not available for visits."];
        }
        $clash = Visit::where('consultant_id', $c->id)->whereNotIn('status', ['cancelled', 'declined', 'missed'])->when($v, fn ($q) => $q->whereKeyNot($v->id))
            ->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])->with('client:id,name')->first();

        return $clash ? ['starts_at', "{$c->name} is already booked at {$clash->client->name} from {$clash->starts_at->format('H:i')} to {$clash->ends_at->format('H:i')}."] : null;
    }

    private function covers(PackageItem $item, array $data): bool
    {
        return $item->kind !== 'document' && $item->package->active && $item->package->client_id === (int) $data['client_id'] && $data['starts_at']->betweenIncluded($item->package->starts_on->startOfDay(), $item->package->ends_on->endOfDay());
    }
}
