<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\DataRequest;
use App\Models\DataRequestPerson;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Enrolment;
use App\Models\Placement;
use App\Models\Lead;
use App\Models\Project;
use App\Models\RetentionRule;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Works out which records have passed the period the company chose. Nothing is erased until a person confirms it. */
class Retention
{
    /** key => [label, action, suggested months, suggested purpose]. The company decides the real periods. */
    public const RULES = [
        'lost_leads' => ['Lost and deleted leads', 'Erase contact details and notes', 24, 'To follow up if the business returns, and to measure conversion.'],
        'prospects' => ['Contacts at businesses that never became clients', 'Erase contact details', 24, 'To offer services to the business and to plan by county.'],
        'rejected_applicants' => ['Rejected consultant applicants', 'Erase the application and its files', 12, 'To answer questions about the decision. Applicants who agreed to be considered for future roles are left out.'],
        'former_clients' => ['Contacts at former clients', 'Erase contact details', 84, 'To support accounting records and any contract claims after the work ends.'],
        'closed_accounts' => ['Deactivated staff accounts', 'Erase account details', 84, 'To identify who did past work while records may be questioned.'],
        'former_staff' => ['Former employees', 'Erase payroll details and the account', 84, 'To answer questions about pay, tax and contributions. Payslips are kept.'],
        'learners' => ['People trained at client businesses', 'Erase names, contact details and feedback', 36, 'To confirm certificates and to plan follow-up training. Results are kept without the name.'],
        'placements' => ['People placed with clients', 'Erase names, contact details and notes', 24, 'To support the client and the person after the placement, and to answer questions about it.'],
        'closed_requests' => ['Closed data requests', 'Erase the requester\'s details', 36, 'To show how each request was handled if there is a complaint.'],
        'visit_locations' => ['Exact check-in locations', 'Remove the coordinates', 6, 'To answer questions about attendance. The times and distances are kept.'],
        'deleted_files' => ['Deleted documents', 'Permanently remove the files', 3, 'To recover files deleted by mistake.'],
    ];

    public function __construct(private PersonalData $people) {}

    public function due(RetentionRule $rule): Builder
    {
        $cut = now()->subMonthsNoOverflow($rule->months);

        return match ($rule->key) {
            'lost_leads' => $this->free('lead', Lead::withTrashed())->whereNull('client_id')
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('stage', 'lost')->where('closed_at', '<=', $cut))->orWhere('deleted_at', '<=', $cut)),
            'prospects' => $this->free('client_contact', ClientContact::query())->whereIn('client_id', Client::withTrashed()->select('id')->where('updated_at', '<=', $cut)
                ->whereIn('status', Client::PROSPECT)->whereDoesntHave('leads', fn ($l) => $l->whereNotIn('stage', ['won', 'lost']))),
            'rejected_applicants' => $this->free('consultant', Consultant::withTrashed())->where('status', 'rejected')->where('updated_at', '<=', $cut)
                ->whereNotIn('id', Consent::where(['subject_type' => 'consultant', 'purpose' => 'future_roles'])->whereNull('withdrawn_at')->select('subject_id')),
            'former_clients' => $this->free('client_contact', ClientContact::query())->whereIn('client_id', Client::withTrashed()->select('id')->where('updated_at', '<=', $cut)
                ->where(fn ($q) => $q->whereIn('status', ['inactive', 'completed'])->orWhereNotNull('deleted_at'))
                ->whereDoesntHave('projects', fn ($p) => $p->whereIn('status', Project::OPEN))
                ->whereDoesntHave('invoices', fn ($i) => $i->where('invoice_date', '>', $cut))),
            'closed_accounts' => $this->free('user', User::withTrashed())->where('active', false)->where('updated_at', '<=', $cut)
                ->whereNotIn('id', Consultant::withTrashed()->whereNotNull('user_id')->select('user_id'))
                ->whereNotIn('id', Employee::whereNull('erased_at')->whereNotNull('user_id')->select('user_id')),
            'former_staff' => $this->free('employee', Employee::query())->where('ends_on', '<=', $cut->toDateString())->where(fn ($q) => $q->whereNull('user_id')->orWhereIn('user_id', User::withTrashed()->where('active', false)->select('id'))),
            'learners' => $this->free('enrolment', Enrolment::whereNull('consultant_id'))->where('updated_at', '<=', $cut)->where(fn ($q) => $q->whereNull('certificate_expires_on')->orWhere('certificate_expires_on', '<', today()->toDateString()))->whereHas('training', fn ($t) => $t->where('status', '!=', 'planned')),
            'placements' => $this->free('placement', Placement::query())->where(fn ($q) => $q->where('left_on', '<=', $cut->toDateString())->orWhere(fn ($w) => $w->whereNull('left_on')->where('started_on', '<=', $cut->toDateString())->where('updated_at', '<=', $cut))),
            'closed_requests' => DataRequest::whereNull('erased_at')->where('closed_at', '<=', $cut),
            'visit_locations' => Visit::where('starts_at', '<=', $cut)->where(fn ($q) => $q->whereNotNull('check_in_latitude')->orWhereNotNull('check_out_latitude')),
            'deleted_files' => Document::onlyTrashed()->where('deleted_at', '<=', $cut),
        };
    }

    public function describe(RetentionRule $rule, Model $m): array
    {
        [$name, $detail, $since] = match (true) {
            $m instanceof DataRequest => [$m->code, ucfirst($m->type).' request from '.$m->requester_name, $m->closed_at],
            $m instanceof Document => [$m->title, ucfirst(str_replace('_', ' ', $m->category)), $m->deleted_at],
            $m instanceof Visit => [$m->code, $m->title.', '.(Consultant::withTrashed()->whereKey($m->consultant_id)->value('name') ?? 'a consultant'), $m->starts_at],
            default => [($d = $this->people->describe($m))['name'], $d['detail'], $m instanceof Lead ? ($m->deleted_at ?? $m->closed_at)
                : ($m instanceof ClientContact ? Client::withTrashed()->find($m->client_id)?->updated_at : $m->updated_at)],
        };

        return ['id' => $m->getKey(), 'name' => $name, 'detail' => $detail, 'since' => $since];
    }

    /** Only touches records that are still due at this moment. */
    public function erase(RetentionRule $rule, array $ids): int
    {
        return DB::transaction(function () use ($rule, $ids) {
            $rows = $this->due($rule)->whereIn('id', $ids)->get();
            if ($rule->key === 'deleted_files') {
                $this->people->purgeDocuments($rows->modelKeys());
            }
            if ($rule->key === 'visit_locations') {
                PersonalData::clearLocations(Visit::whereKey($rows->modelKeys()));
            }
            foreach ($rows as $m) {
                if ($m instanceof DataRequest) {
                    $m->forceFill(['requester_name' => PersonalData::ERASED, 'contact' => null, 'details' => null, 'verification' => null, 'outcome' => null, 'erased_at' => now()])->saveQuietly();
                } elseif (! $m instanceof Document && ! $m instanceof Visit) {
                    $this->people->erase($m, "Retention period of {$rule->months} months ended", false);
                }
            }
            if ($rows->isNotEmpty()) {
                ActivityLog::record('erased', $rule, self::RULES[$rule->key][0].": {$rows->count()} past the retention period erased");
            }

            return $rows->count();
        });
    }

    /** Skips erased records and anyone with an open data request, which must be answered first. */
    private function free(string $type, Builder $q): Builder
    {
        return $q->whereNull('erased_at')->whereNotIn('id', DataRequestPerson::where('subject_type', $type)
            ->whereIn('data_request_id', DataRequest::where('status', 'open')->select('id'))->select('subject_id'));
    }
}
