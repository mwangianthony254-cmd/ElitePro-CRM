<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Alert;
use App\Models\ClientContact;
use App\Models\ClientUpdate;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAlerts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AlertController extends Controller
{
    /** Alerts that are not about a project: the permission to see them, a heading and the page to open. */
    private const OTHER = ['lead' => ['leads.view', 'Leads and enquiries', '/leads?view=list&open='], 'client' => ['clients.view', 'Businesses', '/clients/'],
        'consultant' => ['consultants.view', 'Consultant applications', '/consultants/'],
        'visit' => ['visits.view', 'Visits', '/visits/'], 'support_package' => ['visits.plan', 'Packages', '/visits?view=packages&open='], 'complaint' => ['complaints.manage', 'Complaints', '/quality?open='],
        'training' => ['training.view', 'Training', '/training/'], 'course' => ['training.view', 'Training', '/training?tab=consultants&course='], 'enrolment' => ['training.view', 'Training', '/training?tab=consultants&enrolment='],
        'client_followup' => ['loyalty.view', 'Client follow-ups', '/retention?tab=followups&open='], 'referral_reward' => ['finance.view', 'Referral rewards', '/retention?tab=referrals&reward=approved&open='],
        'payout' => ['finance.view', 'Payments', '/pay?tab=payments&open='], 'earning' => ['finance.view', 'Earnings', '/pay?tab=earnings&open='],
        'report_run' => ['reports.view', 'Reports', '/reports?run='], 'marketing_account' => ['marketing.view', 'Digital marketing', '/marketing/'],
        'quotation' => ['quotations.view', 'Quotations', '/quotations?open='], 'payroll_run' => ['payroll.view', 'Payroll', '/payroll?open='], 'employee' => ['payroll.view', 'Payroll', '/payroll?tab=staff&open='], 'payslip' => ['pay.own', 'Your payslip', '/my-pay?slip=']];

    /** The same alerts for the person being paid. */
    private const OWN_PAY = ['payout', 'earning', 'consultant', 'employee'];

    public function index(Request $request)
    {
        $page = $this->page($request, $this->mine($request->user())->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->with('log.user', 'project:id,code,name')->latest('id'));
        $page->through(fn (Alert $a) => ['id' => $a->id, 'text' => ProjectAlerts::describe($a->log), 'by' => $a->log->user?->name,
            'about' => $a->project?->name ?? ($this->ownPay($request->user(), $a) ? 'Your earnings' : self::OTHER[$a->log->subject_type][1]), 'link' => $this->link($request->user(), $a), 'read_at' => $a->read_at, 'created_at' => $a->created_at]);

        return $page->toArray() + ['unread' => $this->mine($request->user())->whereNull('read_at')->count()];
    }

    /** Marks the given alerts as read, or all of them. */
    public function read(Request $request)
    {
        $data = $request->validate(['ids' => 'sometimes|array|max:200', 'ids.*' => 'integer']);
        Alert::where('user_id', $request->user()->id)->whereNull('read_at')
            ->when(isset($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function settings(Request $request, int $id, ProjectAlerts $alerts)
    {
        $project = $this->projectFor($request, $id);

        return [
            'notify_line' => $project->notify_line,
            'client_contact_id' => $project->client_contact_id,
            'line' => $alerts->line($project)->map->only('id', 'name')->values(),
            'contacts' => ClientContact::where('client_id', $project->client_id)->whereNull('erased_at')->orderByDesc('is_primary')->orderBy('id')->get(['id', 'name', 'email', 'is_primary']),
            'email_ready' => ProjectAlerts::emailReady(),
            'updates' => ClientUpdate::where('project_id', $id)->with('contact:id,name', 'author')->latest('id')->limit(50)->get()
                ->each(fn ($u) => $u->setAttribute('can_resend', $this->canResend($u))),
        ];
    }

    public function save(Request $request, int $id, ProjectAlerts $alerts)
    {
        $project = $this->projectFor($request, $id);
        $project->update($request->validate([
            'notify_line' => 'required|boolean',
            'client_contact_id' => ['present', 'nullable', Rule::exists('client_contacts', 'id')->where('client_id', $project->client_id)->whereNull('erased_at')->whereNotNull('email')],
        ], ['client_contact_id.exists' => 'Choose a contact of this client who has an email address.']));

        return $this->settings($request, $id, $alerts);
    }

    public function write(Request $request, int $id, ProjectAlerts $alerts)
    {
        $project = $this->projectFor($request, $id);
        $data = $request->validate(['message' => 'required|string|max:3000']);
        if (! $project->client_contact_id) {
            $this->refuse('Choose which client contact receives updates first.');
        }

        return response()->json($alerts->queue($project, $data['message'], $request->user()->id), 201);
    }

    public function resend(Request $request, int $id, int $update, ProjectAlerts $alerts)
    {
        $row = ClientUpdate::where('project_id', $this->projectFor($request, $id)->id)->findOrFail($update);
        if (! $this->canResend($row) || ! ClientUpdate::whereKey($row->id)->where('status', $row->status)->update(['status' => 'pending'])) {
            $this->refuse('This update has already been sent.');
        }
        ActivityLog::record('resent', $row, $row->auditLabel().' sent again');
        $alerts->sendLater($row);

        return response()->noContent();
    }

    private function mine(User $user)
    {
        $types = array_keys(array_filter(self::OTHER, fn ($o) => $user->can($o[0])));
        $types = array_unique([...$types, ...($user->can('pay.own') ? self::OWN_PAY : [])]);

        return Alert::where('user_id', $user->id)->where(fn ($q) => $q->whereHas('project', fn ($p) => $p->visibleTo($user))
            ->orWhere(fn ($w) => $w->whereNull('project_id')->whereHas('log', fn ($l) => $l->whereIn('subject_type', $types))));
    }

    /** Anything still waiting after five minutes was interrupted. */
    private function canResend(ClientUpdate $u): bool
    {
        return in_array($u->status, ['failed', 'logged'], true) || ($u->status !== 'sent' && $u->updated_at->lt(now()->subMinutes(5)));
    }

    private function ownPay(User $user, Alert $a): bool
    {
        return ! $a->project && in_array($a->log->subject_type, self::OWN_PAY, true) && ! $user->can(self::OTHER[$a->log->subject_type][0]);
    }

    private function link(User $user, Alert $a): string
    {
        if ($a->log->subject_type === 'enrolment' && ! $user->can('training.manage')) {
            return '/my-learning/'.$a->log->subject_id; // their own course
        }
        if (! $a->project) {
            return $this->ownPay($user, $a) ? '/my-pay' : self::OTHER[$a->log->subject_type][2].$a->log->subject_id;
        }
        $tab = ['project_task' => 'tasks', 'project_milestone' => 'milestones', 'project_deliverable' => 'deliverables', 'project_comment' => 'discussion',
            'document' => 'documents', 'document_version' => 'documents', 'client_update' => 'updates', 'project_decision' => 'owner', 'project_payment' => 'money'][$a->log->subject_type] ?? 'overview';

        return "/projects/{$a->project_id}?tab=$tab";
    }
}