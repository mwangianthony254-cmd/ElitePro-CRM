<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\DataRequest;
use App\Models\Lead;
use App\Models\PrivacyNotice;
use App\Models\RetentionRule;
use App\Services\PersonalData;
use App\Services\Retention;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PrivacyController extends Controller
{
    private const CHANNELS = 'in:in_person,phone,email,whatsapp,website,signed_form';

    public function __construct(private PersonalData $people, private Retention $retention) {}

    public function overview()
    {
        $open = fn () => DataRequest::where('status', 'open');

        return [
            'open' => $open()->count(),
            'overdue' => $open()->whereDate('due_on', '<', today())->count(),
            'without_notice' => collect(['lead', 'client_contact', 'consultant'])->sum(fn ($t) => $this->withoutNotice($t)->count()),
            'retention_due' => RetentionRule::where('active', true)->get()->sum(fn ($r) => $this->retention->due($r)->count()),
        ];
    }

    // ---- Consent -------------------------------------------------------------

    public function consents(Request $request, string $type, int $id)
    {
        abort_unless($request->user()->can('consents.manage') || $request->user()->can('privacy.view'), 403);

        return $this->consentsOf($this->subject($request, $type, $id));
    }

    public function giveConsent(Request $request, string $type, int $id)
    {
        $data = $request->validate(['purpose' => ['required', Rule::in(Consent::PURPOSES)], 'given_on' => 'required|date|before_or_equal:today',
            'channel' => 'required|'.self::CHANNELS, 'evidence' => 'nullable|string|max:500']);
        $m = $this->subject($request, $type, $id);
        if ($m->erased_at) {
            $this->refuse('This person\'s details have been erased.');
        }
        $notice = PrivacyNotice::current($m instanceof Consultant ? 'consultants' : 'clients');
        if ($data['purpose'] === 'privacy_notice' && ! $notice) {
            $this->refuse('Publish a privacy notice first, under Data protection.', 'purpose');
        }
        DB::transaction(function () use ($m, $data, $notice, $request) {
            $m->newQueryWithoutScopes()->whereKey($m->getKey())->lockForUpdate()->first();
            $same = Consent::where($this->morph($m))->where('purpose', $data['purpose'])->whereNull('withdrawn_at')
                ->when($data['purpose'] === 'privacy_notice', fn ($q) => $q->where('privacy_notice_id', $notice->id));
            if ($same->exists()) {
                $this->refuse('This is already on record.', 'purpose');
            }
            Consent::create($this->morph($m) + $data + ['privacy_notice_id' => $notice?->id, 'recorded_by' => $request->user()->id]);
        });

        return response()->json($this->consentsOf($m), 201);
    }

    public function withdrawConsent(Request $request, Consent $consent)
    {
        $data = $request->validate(['withdrawal_note' => 'nullable|string|max:500']);
        $m = $this->subject($request, $consent->subject_type, $consent->subject_id);
        if ($consent->purpose === 'privacy_notice' || $consent->withdrawn_at) {
            $this->refuse('This entry cannot be withdrawn.');
        }
        $consent->update($data + ['withdrawn_at' => now(), 'withdrawn_by' => $request->user()->id]);

        return $this->consentsOf($m);
    }

    public function register(Request $request)
    {
        $page = $this->page($request, Consent::with('notice', 'recordedBy')->when($request->purpose, fn ($q, $v) => $q->where('purpose', $v))
            ->when($request->state === 'active', fn ($q) => $q->whereNull('withdrawn_at'))->when($request->state === 'withdrawn', fn ($q) => $q->whereNotNull('withdrawn_at'))->latest('id'));
        $page->getCollection()->transform(fn ($c) => $c->setAttribute('person', ($m = PersonalData::query($c->subject_type)->find($c->subject_id)) ? $this->people->describe($m) : null));

        return $page;
    }

    public function missingNotice(Request $request)
    {
        $request->validate(['type' => 'nullable|in:lead,client_contact,consultant']);
        $page = $this->page($request, $this->withoutNotice($request->type ?: 'client_contact')->orderBy('id'));
        $page->getCollection()->transform(fn ($m) => $this->people->describe($m));

        return $page;
    }

    // ---- Notices ----------------------------------------------------------------

    public function notices()
    {
        return PrivacyNotice::orderBy('audience')->orderByRaw('version desc nulls first')->orderByDesc('id')->get();
    }

    public function saveNotice(Request $request, ?int $id = null)
    {
        $data = $request->validate(['audience' => 'required|in:clients,consultants', 'body' => 'required|string|max:30000']);
        $notice = $id ? PrivacyNotice::findOrFail($id) : new PrivacyNotice;
        if ($notice->published_at) {
            $this->refuse('A published notice cannot be changed. Create a new version instead.');
        }
        $notice->fill($data)->save();

        return $this->notices();
    }

    public function publishNotice(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            PrivacyNotice::orderBy('id')->lockForUpdate()->get('id');
            $notice = PrivacyNotice::findOrFail($id);
            if ($notice->published_at) {
                $this->refuse('This notice is already published.');
            }
            if (preg_match('/\[[^\]]+\]/', $notice->body, $gap)) {
                $this->refuse("Fill in {$gap[0]} before publishing.");
            }
            $notice->update(['version' => (int) PrivacyNotice::where('audience', $notice->audience)->max('version') + 1, 'published_at' => now(), 'published_by' => $request->user()->id]);
        });

        return $this->notices();
    }

    // ---- Requests -----------------------------------------------------------------

    public function requests(Request $request)
    {
        $q = DataRequest::with('assignee')->when($request->status, fn ($q, $v) => $q->where('status', $v))->when($request->type, fn ($q, $v) => $q->where('type', $v));

        return $this->page($request, $this->search($q, $request->search, ['code', 'requester_name', 'contact'])
            ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByRaw("case when status = 'open' then due_on end")->latest('id'));
    }

    public function request(int $id)
    {
        $r = DataRequest::with('people', 'assignee', 'verifiedBy', 'closedBy')->findOrFail($id);
        $people = $r->people->map(function ($p) {
            $m = PersonalData::query($p->subject_type)->find($p->subject_id);

            return $m ? $this->people->describe($m) + ['link_id' => $p->id, 'blocker' => $m->erased_at ? null : $this->people->blocker($m)]
                : ['link_id' => $p->id, 'name' => 'Deleted record', 'detail' => 'No longer in the system', 'erased_at' => $p->created_at];
        });

        return $r->unsetRelation('people')->setAttribute('people', $people);
    }

    public function storeRequest(Request $request)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(DataRequest::DAYS))], 'received_on' => 'required|date|before_or_equal:today'] + $this->requestRules());
        $r = DataRequest::create($data + ['due_on' => now()->parse($data['received_on'])->addDays(DataRequest::DAYS[$data['type']])]);

        return response()->json($this->request($r->id), 201);
    }

    public function updateRequest(Request $request, int $id)
    {
        $this->open($id)->update($request->validate($this->requestRules()));

        return $this->request($id);
    }

    public function findPeople(Request $request)
    {
        return $this->people->search($request->validate(['search' => 'required|string|min:3|max:255'])['search']);
    }

    public function linkPerson(Request $request, int $id)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(PersonalData::TYPES))], 'id' => 'required|integer']);
        $m = PersonalData::query($data['type'])->findOrFail($data['id']);
        $this->open($id)->people()->firstOrCreate($this->morph($m));

        return $this->request($id);
    }

    public function unlinkPerson(int $id, int $link)
    {
        $this->open($id)->people()->findOrFail($link)->delete();

        return $this->request($id);
    }

    public function verify(Request $request, int $id)
    {
        $data = $request->validate(['verification' => 'required|string|max:500']);
        $this->open($id)->update($data + ['verified_at' => now(), 'verified_by' => $request->user()->id]);

        return $this->request($id);
    }

    public function export(Request $request, int $id)
    {
        $data = $request->validate(['format' => 'required|in:json,pdf']);
        $r = $this->open($id);
        if (! in_array($r->type, ['access', 'portability'], true)) {
            $this->refuse('Only access and portability requests can be exported.');
        }
        $this->mustBeVerified($r);
        $sections = $r->people()->get()->flatMap(fn ($p) => $this->people->export(PersonalData::query($p->subject_type)->findOrFail($p->subject_id)));
        if ($sections->isEmpty()) {
            $this->refuse('Link the person\'s records first.');
        }
        ActivityLog::record('exported', $r, "Personal data for request {$r->code} exported as {$data['format']}");
        $payload = ['request' => $r->code, 'prepared_on' => now()->toDateString(), 'person' => $r->requester_name, 'data' => $sections->values()];

        return $data['format'] === 'json'
            ? response()->streamDownload(fn () => print json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "personal-data-{$r->code}.json", ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'])
            : Pdf::loadView('pdf.personal-data', $payload)->setPaper('a4')->download("personal-data-{$r->code}.pdf");
    }

    public function erase(Request $request, int $id)
    {
        $data = $request->validate(['confirm' => 'required|string', 'keep_agreements' => 'required|boolean']);
        $kept = DB::transaction(function () use ($id, $data) {
            $r = $this->open($id, true);
            if ($r->type !== 'deletion') {
                $this->refuse('Only deletion requests can erase records.');
            }
            $this->mustBeVerified($r);
            if (trim($data['confirm']) !== $r->code) {
                $this->refuse("Type {$r->code} to confirm.", 'confirm');
            }
            $people = $r->people()->get()->map(fn ($p) => PersonalData::query($p->subject_type)->findOrFail($p->subject_id));
            // A consultant's account is erased with their consultant record, so accounts go last.
            $people = $people->whereNull('erased_at')->sortBy(fn ($m) => $m->getMorphClass() === 'user');
            if ($people->isEmpty()) {
                $this->refuse('Link the person\'s records first.');
            }
            $kept = [];
            foreach ($people as $m) {
                if (! $m->fresh()?->erased_at) {
                    array_push($kept, ...$this->people->erase($m, "Data request {$r->code}", $data['keep_agreements']));
                }
            }

            return array_values(array_unique($kept));
        });

        return ['kept' => $kept, 'request' => $this->request($id)];
    }

    public function close(Request $request, int $id)
    {
        $data = $request->validate(['status' => 'required|in:completed,refused', 'outcome' => 'required|string|max:5000']);
        $r = $this->open($id);
        if ($data['status'] === 'completed') {
            $this->mustBeVerified($r);
            if ($r->type === 'deletion' && collect($this->request($id)->people)->contains(fn ($p) => ! $p['erased_at'])) {
                $this->refuse('Some linked records have not been erased yet.');
            }
        }
        $r->update($data + ['closed_at' => now(), 'closed_by' => $request->user()->id]);

        return $this->request($id);
    }

    // ---- Retention --------------------------------------------------------------------

    public function rules()
    {
        return RetentionRule::with('reviewedBy')->orderBy('id')->get()->map(function ($r) {
            [$label, $action] = Retention::RULES[$r->key];

            return $r->toArray() + compact('label', 'action') + ['due' => $this->retention->due($r)->count()];
        });
    }

    public function saveRule(Request $request, RetentionRule $rule)
    {
        $data = $request->validate(['months' => 'required|integer|between:1,240', 'purpose' => 'required|string|max:500', 'active' => 'required|boolean']);
        $rule->update($data + ['reviewed_at' => now(), 'reviewed_by' => $request->user()->id]);

        return $this->rules();
    }

    public function dueRecords(Request $request, RetentionRule $rule)
    {
        $page = $this->page($request, $this->retention->due($rule)->orderBy('id'));
        $page->getCollection()->transform(fn ($m) => $this->retention->describe($rule, $m));

        return $page;
    }

    public function eraseDue(Request $request, RetentionRule $rule)
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer']);
        if (! $rule->active) {
            $this->refuse('Approve this rule before erasing records under it.');
        }

        return ['erased' => $this->retention->erase($rule, $data['ids'])];
    }

    // ---- Helpers ------------------------------------------------------------------------

    /** Consent follows the same access rules as the record it belongs to. */
    private function subject(Request $request, string $type, int $id): Model
    {
        [$right, $q] = match ($type) {
            'lead' => ['leads.view', Lead::query()],
            'client_contact' => ['clients.view', ClientContact::whereIn('client_id', Client::visibleTo($request->user())->select('id'))],
            'consultant' => ['consultants.view', Consultant::query()],
            default => abort(404),
        };
        abort_unless($request->user()->can($right), 403);

        return $q->findOrFail($id);
    }

    private function consentsOf(Model $m)
    {
        return Consent::where($this->morph($m))->with('notice', 'recordedBy')->latest('id')->get();
    }

    private function withoutNotice(string $type): Builder
    {
        $q = match ($type) {
            'lead' => Lead::whereNotIn('stage', ['won', 'lost']),
            'client_contact' => ClientContact::whereIn('client_id', Client::select('id')),
            'consultant' => Consultant::where('status', '!=', 'rejected'),
        };

        return $q->whereNull('erased_at')->whereNotIn('id', Consent::where(['subject_type' => $type, 'purpose' => 'privacy_notice'])->select('subject_id'));
    }

    private function open(int $id, bool $lock = false): DataRequest
    {
        $r = DataRequest::when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        if ($r->status !== 'open') {
            $this->refuse('This request is closed.');
        }

        return $r;
    }

    private function mustBeVerified(DataRequest $r): void
    {
        if (! $r->verified_at) {
            $this->refuse('Confirm the person\'s identity first.');
        }
    }

    private function requestRules(): array
    {
        return ['requester_name' => 'required|string|max:255', 'contact' => 'required|string|max:255', 'details' => 'nullable|string|max:5000', 'assigned_to' => 'nullable|exists:users,id'];
    }

    private function morph(Model $m): array
    {
        return ['subject_type' => $m->getMorphClass(), 'subject_id' => $m->getKey()];
    }
}
