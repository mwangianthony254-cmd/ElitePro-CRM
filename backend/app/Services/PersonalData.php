<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Consent;
use App\Models\Consultant;
use App\Models\Consultation;
use App\Models\Earning;
use App\Models\Employee;
use App\Models\Enrolment;
use App\Models\Interaction;
use App\Models\Lead;
use App\Models\PayAgreement;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Payout;
use App\Models\Payslip;
use App\Models\Placement;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use App\Models\Quotation;
use App\Models\ReferralReward;
use App\Models\Referrer;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitInvite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finds, exports and erases what the system holds about one person. Anything
 * that stores personal details in a new place must be added to export() and erase().
 */
class PersonalData
{
    public const TYPES = ['lead' => Lead::class, 'client_contact' => ClientContact::class, 'consultant' => Consultant::class, 'user' => User::class, 'employee' => Employee::class, 'enrolment' => Enrolment::class, 'referrer' => Referrer::class, 'placement' => Placement::class];

    public const ERASED = 'Erased person';

    /** Deleted records still hold personal details, so they are always included. */
    public static function query(string $type): Builder
    {
        $class = self::TYPES[$type] ?? abort(404);

        return in_array(SoftDeletes::class, class_uses_recursive($class), true) ? $class::withTrashed() : $class::query();
    }

    public function search(string $term): array
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $digits = substr(preg_replace('/\D/', '', $term), -9);
        $found = [];
        foreach (array_keys(self::TYPES) as $type) {
            $name = $type === 'lead' ? 'contact_name' : 'name';
            $rows = self::query($type)->whereNull('erased_at')->when($type === 'enrolment', fn ($q) => $q->whereNull('consultant_id'))->where(function ($q) use ($name, $like, $digits) {
                $q->where($name, 'ilike', $like)->orWhere('email', 'ilike', $like);
                if (strlen($digits) >= 7) {
                    $q->orWhereRaw("regexp_replace(phone, '\\D', '', 'g') like ?", ["%$digits"]);
                }
            })->orderBy('id')->limit(25)->get();
            array_push($found, ...$rows->map(fn ($m) => $this->describe($m)));
        }

        return $found;
    }

    public function describe(Model $m): array
    {
        $detail = match (true) {
            $m instanceof Lead => "Lead {$m->code}, {$m->business_name}",
            $m instanceof ClientContact => 'Contact at '.(Client::withTrashed()->whereKey($m->client_id)->value('name') ?? 'a client'),
            $m instanceof Consultant => "Consultant {$m->code}",
            $m instanceof Employee => "Employee {$m->code}",
            $m instanceof Referrer => "Referrer {$m->code}",
            $m instanceof Placement => "Placed as {$m->job_title} at ".(Client::withTrashed()->whereKey($m->client_id)->value('name') ?? 'a client'),
            $m instanceof Enrolment => 'Learner on '.(DB::table('courses')->where('id', $m->course_id)->value('title') ?? 'a course'),
            default => 'System account',
        };

        return ['type' => $m->getMorphClass(), 'id' => $m->getKey(), 'name' => $m instanceof Lead ? $m->contact_name : $m->name,
            'email' => $m->email, 'phone' => $m->phone, 'detail' => $detail, 'client_id' => $m->client_id ?? null, 'erased_at' => $m->erased_at];
    }

    // ---- Export ------------------------------------------------------------

    /** @return list<array{title: string, rows: list<array<string, mixed>>}> */
    public function export(Model $m): array
    {
        $about = $this->describe($m)['detail'];
        $sections = [[$about, [$this->profile($m)]]];

        if ($m instanceof Lead) {
            $sections[] = ['Contact history', $this->interactions($m)];
            $sections[] = ['Consultations', $this->consultations(Consultation::where('lead_id', $m->id))];
            $sections[] = ['Quotations', $this->quotations(Quotation::where('lead_id', $m->id))];
        }
        if ($m instanceof ClientContact) {
            $client = Client::withTrashed()->findOrFail($m->client_id);
            $sections[] = ['Contact history of the business', $this->interactions($client)];
            $sections[] = ['Consultations', $this->consultations(Consultation::where('client_id', $client->id))];
            $sections[] = ['Quotations', $this->quotations(Quotation::where('client_contact_id', $m->id))];
            $sections[] = ['Project updates emailed to them', DB::table('client_updates')->where('client_contact_id', $m->id)->orderBy('id')->get()
                ->map(fn ($u) => ['Date' => $u->created_at, 'Status' => $u->status, 'Message' => $u->message])->all()];
            $sections[] = ['Projects they follow by private link', ProjectLink::where('client_contact_id', $m->id)->with('project')->orderBy('id')->get()->map(fn ($l) => ['Project' => $l->project?->name, 'Link opened' => $l->opened_at])->all()];
            $sections[] = ['Project decisions they made', ProjectDecision::where('client_contact_id', $m->id)->orderBy('id')->get()->map(fn ($d) => ['Decision' => $d->title, 'Answer' => $d->status, 'Choice' => $d->choice, 'Note' => $d->answer_note, 'Answered' => $d->answered_at])->all()];
            $sections[] = ['Training they follow by private link', DB::table('training_links as l')->join('trainings as t', 't.id', '=', 'l.training_id')->where('l.client_contact_id', $m->id)->orderBy('l.id')->get(['t.title', 'l.opened_at'])->map(fn ($l) => ['Training' => $l->title, 'Link opened' => $l->opened_at])->all()];
            $sections[] = ['Marketing pages they follow by private link', DB::table('marketing_links as l')->join('marketing_accounts as a', 'a.id', '=', 'l.marketing_account_id')->where('l.client_contact_id', $m->id)->orderBy('l.id')->get(['a.name', 'l.opened_at'])->map(fn ($l) => ['Account' => $l->name, 'Link opened' => $l->opened_at])->all()];
            $sections[] = ['Marketing content they answered', DB::table('content_items')->where('client_contact_id', $m->id)->orderBy('id')->get()->map(fn ($i) => ['Content' => $i->title, 'Answered' => $i->decided_at, 'Note' => $i->decision_note])->all()];
            $sections[] = ['Workplace checks they made', DB::table('workplace_checks')->where('client_contact_id', $m->id)->orderBy('id')->get()->map(fn ($c) => ['Date' => $c->created_at, 'Score from 1 to 5' => $c->applying, 'Note' => $c->note])->all()];
            $sections[] = ['Visits they were told about', VisitInvite::where('client_contact_id', $m->id)->with('visit')->orderBy('id')->get()->map(fn ($i) => ['Visit' => $i->visit->title, 'Date' => $i->visit->starts_at, 'Link opened' => $i->opened_at,
                'Their answer' => $i->visit->answer_contact_id === $m->id ? $i->visit->answered_at : null, 'Note' => $i->visit->answer_contact_id === $m->id ? $i->visit->answer_note : null,
                'Their decision' => $i->visit->decision_contact_id === $m->id ? $i->visit->client_decision : null, 'Rating' => $i->visit->decision_contact_id === $m->id ? $i->visit->client_rating : null,
                'Comment' => $i->visit->decision_contact_id === $m->id ? $i->visit->client_comment : null])->all()];
            $sections[] = ['Complaints they raised', DB::table('complaints')->where('client_contact_id', $m->id)->orderBy('id')->get()->map(fn ($c) => ['Date' => $c->created_at, 'Complaint' => $c->details, 'Status' => $c->status, 'Resolution' => $c->resolution])->all()];
        }
        if ($m instanceof Consultant) {
            $sections[] = ['Interviews', $m->interviews()->get()->map(fn ($i) => ['Date' => $i->scheduled_at, 'Channel' => $i->channel,
                'Score out of 10' => $i->score, 'Evaluation' => $i->evaluation, 'Recommendation' => $i->recommendation])->all()];
            $sections[] = ['Onboarding', $m->onboardingSteps()->whereNotNull('completed_at')->get()
                ->map(fn ($s) => ['Step' => $s->label, 'Completed' => $s->completed_at, 'Note' => $s->note])->all()];
            $sections[] = ['Project assignments', $m->assignments()->with('project:id,name')->get()->map(fn ($a) => ['Project' => $a->project?->name,
                'Role' => $a->role, 'Share of time' => $a->allocation.'%', 'Assigned' => $a->created_at, 'Ended' => $a->ended_at])->all()];
            $sections[] = ['Visits', Visit::where('consultant_id', $m->id)->where('status', '!=', 'draft')->with('client:id,name')->orderBy('starts_at')->get()->map(fn ($v) => ['Visit' => $v->title, 'Client' => $v->client->name, 'Planned' => $v->starts_at, 'Status' => $v->status,
                'Checked in' => $v->checked_in_at, 'Checked in at' => $v->check_in_latitude ? "{$v->check_in_latitude}, {$v->check_in_longitude}" : null, 'Metres from the business' => $v->check_in_distance, 'Checked out' => $v->checked_out_at,
                'Checked out at' => $v->check_out_latitude ? "{$v->check_out_latitude}, {$v->check_out_longitude}" : null, 'Note' => $v->attendance_note, 'Client rating' => $v->client_rating, 'Client comment' => $v->client_comment, 'Fee (KES)' => $v->approved_fee ?? $v->consultant_fee])->all()];
            $sections[] = ['Pay agreements', $this->agreements(PayAgreement::where('consultant_id', $m->id))];
            $sections[] = ['Earnings', $this->earnings(Earning::where('consultant_id', $m->id))];
            $sections[] = ['Payments made to them', Payout::where('consultant_id', $m->id)->where('status', '!=', 'cancelled')->with('remittance')->orderBy('id')->get()->map(fn ($p) => ['Payment' => $p->code, 'Status' => $p->status, 'Paid on' => $p->paid_on?->toDateString(),
                'Before tax (KES)' => $p->gross, 'Tax withheld (KES)' => $p->tax, 'Paid (KES)' => $p->net, 'Reference' => $p->reference, 'Tax paid to KRA on' => $p->remittance?->paid_on->toDateString(), 'Tax certificate' => $p->certificate_no])->all()];
            $sections[] = ['Files held', DB::table('documents')->where('consultant_id', $m->id)->orderBy('id')->get()
                ->map(fn ($d) => ['Title' => $d->title, 'Category' => $d->category, 'Added' => $d->created_at, 'Expires' => $d->expires_at])->all()];
            if ($m->user_id) {
                array_push($sections, ...$this->accountSections(User::withTrashed()->findOrFail($m->user_id)));
            }
        }
        if ($m instanceof Referrer) {
            array_push($sections, ...$this->referred(Referrer::where('id', $m->id)));
        }
        if ($m instanceof Consultant) {
            array_push($sections, ...$this->referred(Referrer::where('consultant_id', $m->id)));
        }
        if ($m instanceof Enrolment) {
            array_push($sections, ...$this->training(Enrolment::where('id', $m->id)));
        }
        if ($m instanceof Consultant) {
            array_push($sections, ...$this->training(Enrolment::where('consultant_id', $m->id)));
        }
        if ($m instanceof Employee) {
            $sections[] = ['Regular additions and deductions', $m->items()->get()->map(fn ($i) => ['For' => $i->name, 'Kind' => $i->kind, 'Amount (KES)' => $i->amount, 'From' => $i->from_month, 'To' => $i->to_month])->all()];
            $sections[] = ['Payslips', Payslip::where('employee_id', $m->id)->whereHas('run', fn ($q) => $q->where('status', '!=', 'cancelled'))->with('run')->orderBy('id')->get()->map(fn ($s) => ['Month' => $s->run->month, 'Status' => $s->run->status, 'Gross (KES)' => $s->gross, 'PAYE (KES)' => $s->paye, 'NSSF (KES)' => $s->nssf, 'SHIF (KES)' => $s->shif,
                'Housing Levy (KES)' => $s->housing, 'Pension (KES)' => $s->pension, 'Other deductions (KES)' => round($s->advance + $s->third_party, 2), 'Net (KES)' => $s->net])->all()];
            if ($m->user_id) {
                array_push($sections, ...$this->accountSections(User::withTrashed()->findOrFail($m->user_id)));
            }
        }
        if ($m instanceof User) {
            array_push($sections, ...$this->accountSections($m));
        }
        $sections[] = ['Privacy notice and consent', Consent::where($this->morph($m))->with('notice')->orderBy('id')->get()->map(fn ($c) => [
            'Purpose' => $c->purpose, 'Given' => $c->given_on->toDateString(), 'How' => $c->channel, 'Notice version' => $c->notice?->version,
            'Evidence' => $c->evidence, 'Withdrawn' => $c->withdrawn_at])->all()];

        return collect($sections)->filter(fn ($s) => $s[1])->map(fn ($s) => ['title' => $s[0], 'rows' => array_map($this->plain(...), array_values($s[1]))])->values()->all();
    }

    /** Businesses are named without the people in them, who have privacy of their own. */
    private function referred(Builder $q): array
    {
        $rows = $q->with('leads.reward')->get();

        return [['Referral link', $rows->map(fn ($r) => ['Code' => $r->code, 'Active' => $r->active, 'Notes' => $r->notes])->all()],
            ['Referrals', $rows->flatMap(fn ($r) => $r->leads->map(fn ($l) => ['Business' => $l->business_name, 'Date' => $l->referred_at, 'Rate' => $l->referral_rate, 'Reward (KES)' => $l->reward?->amount, 'Status' => $l->reward?->status]))->all()]];
    }

    private function training(Builder $q): array
    {
        $rows = $q->with('course.topics', 'training.sessions', 'attendances', 'marks', 'attempts', 'checks')->orderBy('id')->get();

        return [
            ['Training', $rows->map(fn ($e) => ['Course' => $e->course->title, 'Class' => $e->training?->title, 'Exam score' => $e->exam_score, 'Assignment' => $e->assignment_text, 'Feedback' => $e->assignment_feedback, 'To work on' => $e->improve, 'Certificate' => $e->certificate_no, 'Certified' => $e->certified_at, 'Runs out' => $e->certificate_expires_on?->toDateString()])->all()],
            ['Training attendance', $rows->flatMap(fn ($e) => $e->attendances->map(fn ($a) => ['Session' => $e->training?->sessions->firstWhere('id', $a->training_session_id)?->title, 'Attendance' => $a->status]))->all()],
            ['Skill marks from 1 to 4', $rows->flatMap(fn ($e) => $e->marks->map(fn ($x) => ['Topic' => $e->course->topics->firstWhere('id', $x->course_topic_id)?->name, 'Before' => $x->before, 'After' => $x->after, 'Follow-up' => $x->follow_up]))->all()],
            ['Workplace checks', $rows->flatMap(fn ($e) => $e->checks->map(fn ($c) => ['Date' => $c->created_at, 'Uses the training, from 1 to 5' => $c->applying, 'Note' => $c->note]))->all()],
        ];
    }

    /** Results stay for the figures of the class, without saying whose they were. */
    private function eraseEnrolments(Builder $q, array &$subjects): void
    {
        $ids = (clone $q)->pluck('id')->all();
        $subjects['enrolment'] = $ids;
        $subjects['workplace_check'] = DB::table('workplace_checks')->whereIn('enrolment_id', $ids)->pluck('id')->all();
        DB::table('workplace_checks')->whereIn('enrolment_id', $ids)->update(['note' => null]);
        $q->toBase()->update(['name' => self::ERASED, 'erased_at' => now()] + array_fill_keys(['job_title', 'phone', 'email', 'token', 'token_hash', 'assignment_text', 'assignment_feedback', 'improve', 'certificate_no'], null));
    }

    private function profile(Model $m): array
    {
        return match (true) {
            $m instanceof Lead => ['Name' => $m->contact_name, 'Phone' => $m->phone, 'Email' => $m->email, 'Business' => $m->business_name, 'County' => $m->county,
                'How they heard about us' => $m->source, 'Enquiry' => $m->enquiry, 'Stage' => $m->stage, 'Reason closed' => $m->lost_reason, 'Recorded' => $m->created_at],
            $m instanceof ClientContact => ['Name' => $m->name, 'Position' => $m->position, 'Phone' => $m->phone, 'WhatsApp' => $m->whatsapp, 'Email' => $m->email, 'Recorded' => $m->created_at],
            $m instanceof Consultant => ['Name' => $m->name, 'Email' => $m->email, 'Phone' => $m->phone, 'National ID' => $m->national_id, 'KRA PIN' => $m->kra_pin, 'Tax residency' => $m->tax_residency, 'Type of engagement' => $m->engagement_type, 'Paid by' => $m->pay_method, 'Payment account' => $m->pay_account, 'Tax certificate expires' => $m->tax_certificate_expires_on, 'County' => $m->county, 'Counties served' => implode(', ', $m->counties_served ?? []),
                'Expected fee (KES)' => $m->expected_fee, 'Fee per' => $m->fee_unit, 'How they heard about us' => $m->source, 'Address' => $m->address,
                'Title' => $m->title, 'Qualifications' => $m->qualifications, 'Certifications' => $m->certifications, 'Years of experience' => $m->years_experience,
                'Experience' => $m->experience, 'References' => $m->references, 'Portfolio' => $m->portfolio_url, 'Status' => $m->status, 'Specialisations' => $m->specialisations()->pluck('name')->join(', '), 'Recorded' => $m->created_at],
            $m instanceof Employee => ['Name' => $m->name, 'Email' => $m->email, 'Phone' => $m->phone, 'Job title' => $m->job_title, 'Started' => $m->starts_on, 'Left' => $m->ends_on, 'Basic salary (KES)' => $m->basic_salary, 'National ID' => $m->national_id, 'KRA PIN' => $m->kra_pin, 'NSSF number' => $m->nssf_no, 'SHA number' => $m->shif_no,
                'Paid by' => $m->pay_method, 'Payment account' => $m->pay_account, 'Insurance premium (KES)' => $m->insurance_premium, 'Mortgage interest (KES)' => $m->mortgage_interest, 'Recorded' => $m->created_at],
            $m instanceof Enrolment => ['Name' => $m->name, 'Job title' => $m->job_title, 'Phone' => $m->phone, 'Email' => $m->email, 'Recorded' => $m->created_at],
            $m instanceof Placement => ['Name' => $m->name, 'Phone' => $m->phone, 'Email' => $m->email, 'Job title' => $m->job_title, 'Started' => $m->started_on->toDateString(), 'Left' => $m->left_on?->toDateString(), 'Note' => $m->note, 'Recorded' => $m->created_at],
            default => ['Name' => $m->name, 'Email' => $m->email, 'Phone' => $m->phone, 'Recorded' => $m->created_at],
        };
    }

    private function accountSections(User $u): array
    {
        return [
            ['Sign-in account', [['Name' => $u->name, 'Email' => $u->email, 'Phone' => $u->phone, 'Can sign in' => $u->active, 'Reports to' => $u->manager()->value('name'), 'Two-factor on since' => $u->two_factor_confirmed_at, 'Last sign-in' => $u->last_login_at]]],
            ['Tasks assigned', DB::table('project_tasks')->where('assignee_id', $u->id)->orderBy('id')->get()
                ->map(fn ($t) => ['Task' => $t->title, 'Status' => $t->status, 'Due' => $t->due_date, 'Completed' => $t->completed_at])->all()],
            ['Sales targets', DB::table('sales_targets')->where('user_id', $u->id)->orderBy('year')->get()
                ->map(fn ($t) => ['Year' => $t->year, 'Target (KES)' => $t->amount])->all()],
            ['Pay agreements', $this->agreements(PayAgreement::where('user_id', $u->id))],
            ...$this->referred(Referrer::where('user_id', $u->id)),
            ['Commission earned', $this->earnings(Earning::where('user_id', $u->id))],
            ['Project comments written', DB::table('project_comments')->where('user_id', $u->id)->orderBy('id')->get()
                ->map(fn ($c) => ['Date' => $c->created_at, 'Comment' => $c->body])->all()],
            ['Actions recorded in the audit log', DB::table('activity_logs')->where('user_id', $u->id)->orderBy('id')->get()
                ->map(fn ($l) => ['Date' => $l->created_at, 'Action' => $l->action, 'Address' => $l->ip])->all()],
        ];
    }

    private function agreements(Builder $q): array
    {
        return $q->orderBy('id')->get()->map(fn ($a) => ['Agreement' => $a->code, 'For' => $a->kind, 'Percent' => $a->rate, 'Each month (KES)' => $a->amount, 'From' => $a->starts_on->toDateString(), 'To' => $a->ends_on?->toDateString(), 'Status' => $a->status, 'Notes' => $a->notes])->all();
    }

    private function earnings(Builder $q): array
    {
        return $q->orderBy('id')->get()->map(fn ($e) => ['Date' => $e->earned_on->toDateString(), 'For' => $e->description, 'Kind' => $e->kind, 'Amount (KES)' => $e->amount, 'Status' => $e->status, 'Note' => $e->decision_note])->all();
    }

    private function interactions(Model $m): array
    {
        return Interaction::where($this->morph($m))->orderBy('id')->get()->map(fn ($i) => ['Date' => $i->created_at, 'Type' => $i->type, 'Note' => $i->body])->all();
    }

    private function quotations(Builder $q): array
    {
        return $q->orderBy('id')->get()->map(fn ($x) => ['Quotation' => $x->code, 'For' => $x->title, 'Total (KES)' => $x->total, 'Status' => $x->state, 'Sent' => $x->sent_at, 'Link opened' => $x->opened_at, 'Answered' => $x->answered_at, 'Answered by' => $x->answered_by, 'Note' => $x->answer_note])->all();
    }

    /** Closes what is still open and stops the private links. The name on an accepted offer stays, as with a signed agreement. */
    private function eraseQuotations(Builder $q, array &$subjects, bool $close): array
    {
        $subjects['quotation'] = (clone $q)->pluck('id')->all();
        (clone $q)->toBase()->update(['token' => null, 'token_hash' => null]);
        (clone $q)->where('status', '!=', 'accepted')->toBase()->update(['answered_by' => null, 'answer_note' => null]);
        if ($close) {
            (clone $q)->whereIn('status', Quotation::OPEN)->toBase()->update(['status' => 'withdrawn', 'withdrawn_reason' => 'Personal details erased']);
        }

        return $q->exists() ? ['Quotations and their prices, and the name on any that was accepted, in case of a legal claim.'] : [];
    }

    private function consultations(Builder $q): array
    {
        return $q->orderBy('scheduled_at')->get()->map(fn ($c) => ['Date' => $c->scheduled_at, 'Channel' => $c->channel, 'Place' => $c->location, 'Status' => $c->status, 'Outcome' => $c->outcome])->all();
    }

    private function plain(array $row): array
    {
        return array_map(fn ($v) => match (true) {
            $v instanceof \DateTimeInterface => $v->setTimezone(new \DateTimeZone(config('app.timezone')))->format('Y-m-d H:i'),
            is_bool($v) => $v ? 'Yes' : 'No',
            default => $v,
        }, $row);
    }

    // ---- Erasure -------------------------------------------------------------

    /** Why a record cannot be erased yet, or null when it can. */
    public function blocker(Model $m): ?string
    {
        if ($m->erased_at) {
            return 'This record has already been erased.';
        }
        if ($m instanceof Consultant && $m->activeAssignments()->exists()) {
            return "{$m->name} is on an open project. Remove them from the project team first.";
        }
        if ($m instanceof Consultant && Visit::where('consultant_id', $m->id)->whereIn('status', ['draft', ...Visit::BOOKED, 'in_progress'])->exists()) {
            return "{$m->name} still has visits planned. Give them to someone else or cancel them first.";
        }
        if ($m instanceof Consultant && Earning::where('consultant_id', $m->id)->whereIn('status', ['earned', 'approved'])->exists()) {
            return "{$m->name} is still owed money. Pay or reject every open earning first.";
        }
        if ($m instanceof Referrer && ! $m->name) {
            return 'This referrer has a record of their own. Erase that one instead.';
        }
        if ($m instanceof Referrer && ReferralReward::where('referrer_id', $m->id)->where('status', 'approved')->exists()) {
            return "{$m->name} is still owed a referral reward. Pay it first.";
        }
        if ($m instanceof Enrolment && $m->consultant_id) {
            return 'This is a consultant. Erase the consultant record instead; it includes their training.';
        }
        if ($m instanceof User && Earning::where('user_id', $m->id)->whereIn('status', ['earned', 'approved'])->exists()) {
            return "{$m->name} is still owed commission. Settle or reject every open earning first.";
        }
        if ($m instanceof Consultant && Payout::where('consultant_id', $m->id)->where('status', 'paid')->where('tax', '>', 0)->where(fn ($q) => $q->whereNull('tax_remittance_id')->orWhereNull('certificate_no'))->exists()) {
            return "Tax withheld from {$m->name} has not been fully settled. Record the payment to KRA and the certificate first.";
        }
        if ($m instanceof ClientContact && $m->is_primary
            && Project::where('client_id', $m->client_id)->whereIn('status', Project::OPEN)->exists()) {
            return "{$m->name} is the primary contact for an open project. Close the project first, or refuse the request with that reason.";
        }
        if ($m instanceof User && Consultant::withTrashed()->where('user_id', $m->id)->whereNull('erased_at')->exists()) {
            return "{$m->name} has a consultant record. Link that record too; erasing it includes the account.";
        }
        if ($m instanceof User && Employee::where('user_id', $m->id)->whereNull('erased_at')->exists()) {
            return "{$m->name} has a payroll record. Link that record too; erasing it includes the account.";
        }
        if ($m instanceof Employee && ! $m->ends_on?->isPast()) {
            return "{$m->name} is still employed. Enter their last day under Payroll first.";
        }
        if ($m instanceof Employee && PayrollRun::whereIn('status', ['prepared', 'approved'])->whereHas('payslips', fn ($q) => $q->where('employee_id', $m->id))->exists()) {
            return "{$m->name} is in a payroll that is not finished. Finish or cancel it first.";
        }
        if ($m instanceof Employee && $m->user_id && Earning::where('user_id', $m->user_id)->whereIn('status', ['earned', 'approved'])->exists()) {
            return "{$m->name} is still owed commission. Settle or reject every open earning first.";
        }
        if ($m instanceof Employee && $m->user_id && User::where('active', true)->whereKey($m->user_id)->exists()) {
            return "Deactivate {$m->name}'s account in Settings first.";
        }
        if ($m instanceof User && $m->active) {
            return "Deactivate {$m->name}'s account in Settings first.";
        }

        return null;
    }

    /** Replaces personal details and returns a plain list of what was kept and why. */
    public function erase(Model $m, string $reason, bool $keepAgreements = true): array
    {
        return DB::transaction(function () use ($m, $reason, $keepAgreements) {
            $m = self::query($m->getMorphClass())->lockForUpdate()->findOrFail($m->getKey());
            if ($blocker = $this->blocker($m)) {
                throw ValidationException::withMessages(['form' => $blocker]);
            }
            $known = [$m instanceof Lead ? $m->contact_name : $m->name, $m->email, $m->phone, $m->whatsapp ?? null];
            $subjects = [$m->getMorphClass() => [$m->getKey()]];
            $kept = match (true) {
                $m instanceof Lead => $this->eraseLead($m, $subjects),
                $m instanceof ClientContact => $this->eraseContact($m, $subjects),
                $m instanceof Consultant => $this->eraseConsultant($m, $keepAgreements, $subjects),
                $m instanceof Employee => $this->eraseEmployee($m, $subjects),
                $m instanceof Enrolment => $this->eraseLearner($m, $subjects),
                $m instanceof Referrer => $this->eraseReferrer($m),
                $m instanceof Placement => $this->erasePlacement($m),
                default => $this->eraseUser($m),
            };
            $consents = Consent::where($this->morph($m));
            $subjects['consent'] = (clone $consents)->pluck('id')->all();
            (clone $consents)->update(['evidence' => null, 'withdrawal_note' => null]);
            $consents->where('purpose', '!=', 'privacy_notice')->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);

            $this->scrubLog($subjects, $known);
            $kept[] = 'Audit log entries, without the personal details.';
            ActivityLog::record('erased', $m, 'Personal details erased from '.str_replace('_', ' ', $m->getMorphClass()).' '.($m->code ?? '#'.$m->getKey()), ['reason' => $reason, 'kept' => $kept]);

            return $kept;
        });
    }

    private function erasePlacement(Placement $m): array
    {
        $m->forceFill(['name' => self::ERASED, 'phone' => null, 'email' => null, 'note' => null, 'erased_at' => now()])->saveQuietly();

        return ['The job, client and dates without the name, to count placements.'];
    }

    private function eraseReferrer(Referrer $m): array
    {
        $m->forceFill(['name' => self::ERASED, 'phone' => null, 'email' => null, 'notes' => null, 'active' => false, 'erased_at' => now()])->saveQuietly();

        return ['Referrals and rewards without the name.', ...(ReferralReward::where('referrer_id', $m->id)->where('status', 'paid')->exists() ? ['Payments made to them under company spending, because tax law requires them.'] : [])];
    }

    private function eraseLearner(Enrolment $m, array &$subjects): array
    {
        $this->eraseEnrolments(Enrolment::where('id', $m->id), $subjects);

        return ['Attendance and marks without the name, for the results of the class.'];
    }

    private function eraseLead(Lead $m, array &$subjects): array
    {
        $notes = Interaction::where($this->morph($m));
        $subjects['interaction'] = (clone $notes)->pluck('id')->all();
        $notes->delete();
        $subjects['consultation'] = Consultation::where('lead_id', $m->id)->pluck('id')->all();
        Consultation::where('lead_id', $m->id)->update(['location' => null, 'outcome' => null]);
        $m->forceFill(['contact_name' => self::ERASED, 'phone' => null, 'email' => null, 'enquiry' => null, 'next_follow_up' => null, 'erased_at' => now()]);
        if (! $m->client_id) {
            $m->forceFill(['business_name' => "Erased lead {$m->code}", 'stage' => 'lost', 'lost_reason' => 'Personal details erased', 'closed_at' => $m->closed_at ?? now()]);
        }
        $m->saveQuietly();
        $quotations = $this->eraseQuotations(Quotation::where('lead_id', $m->id), $subjects, ! $m->client_id);

        return [...$quotations, $m->client_id ? 'The business name, because the lead became a client.' : 'The lead\'s source, value and dates, for statistics.'];
    }

    private function eraseContact(ClientContact $m, array &$subjects): array
    {
        $m->forceFill(['name' => self::ERASED, 'position' => null, 'phone' => null, 'whatsapp' => null, 'email' => null, 'is_primary' => false, 'erased_at' => now()])->saveQuietly();
        DB::table('projects')->where('client_contact_id', $m->id)->update(['client_contact_id' => null]);
        DB::table('visit_invites')->where('client_contact_id', $m->id)->delete(); // their private links stop working
        DB::table('project_links')->where('client_contact_id', $m->id)->delete();
        DB::table('training_links')->where('client_contact_id', $m->id)->delete();
        DB::table('marketing_links')->where('client_contact_id', $m->id)->delete();
        DB::table('content_items')->where('client_contact_id', $m->id)->update(['decision_note' => null]);
        DB::table('workplace_checks')->where('client_contact_id', $m->id)->update(['note' => null, 'client_contact_id' => null]);
        DB::table('project_decisions')->where('client_contact_id', $m->id)->update(['answer_note' => null]);

        return [...$this->eraseQuotations(Quotation::where('client_contact_id', $m->id), $subjects, true), 'The client\'s business records, invoices and contact history. Check the written notes for mentions of this person.'];
    }

    private function eraseConsultant(Consultant $m, bool $keepAgreements, array &$subjects): array
    {
        $this->eraseEnrolments(Enrolment::where('consultant_id', $m->id), $subjects);
        $interviews = $m->interviews();
        $subjects['consultant_interview'] = (clone $interviews)->pluck('id')->all();
        $interviews->update(['evaluation' => null, 'score' => null, 'recommendation' => null]);
        $subjects['onboarding_step'] = $m->onboardingSteps()->pluck('id')->all();
        $m->onboardingSteps()->update(['note' => null]);
        $m->specialisations()->detach();
        self::clearLocations(Visit::where('consultant_id', $m->id));
        DB::table('visits')->where('consultant_id', $m->id)->update(['attendance_note' => null]);

        $files = DB::table('documents')->where('consultant_id', $m->id);
        $agreements = (clone $files)->where('category', 'consultant_agreement')->count();
        $files->where(fn ($q) => $q->whereNull('owner_type')->orWhere('owner_type', '!=', 'payout')); // tax certificates stay with the payment
        $this->purgeDocuments($files->when($keepAgreements, fn ($q) => $q->where('category', '!=', 'consultant_agreement'))->pluck('id')->all());

        $m->forceFill(['name' => self::ERASED, 'email' => "erased-consultant-{$m->id}@erased.invalid", 'status' => 'erased', 'availability' => 'unavailable', 'erased_at' => now()]
            + array_fill_keys(['phone', 'national_id', 'county', 'address', 'kra_pin', 'counties_served', 'expected_fee', 'fee_unit', 'tax_certificate_expires_on', 'tax_residency', 'engagement_type', 'pay_method', 'pay_account', 'title', 'qualifications', 'certifications', 'years_experience', 'experience', 'references', 'portfolio_url'], null))->saveQuietly();
        $subjects['pay_agreement'] = PayAgreement::where('consultant_id', $m->id)->pluck('id')->all();
        DB::table('pay_agreements')->where('consultant_id', $m->id)->update(['notes' => null]);
        $kept = ['Project history and comments, shown under "'.self::ERASED.'".'];
        if (Payout::where('consultant_id', $m->id)->where('status', 'paid')->exists()) {
            $kept[] = 'Payment and tax records with their name and KRA PIN, because tax law requires them.';
        }
        if ($m->user_id && ($user = User::withTrashed()->find($m->user_id)) && ! $user->erased_at) {
            $subjects['user'] = [$user->id];
            $this->eraseUser($user);
        }
        if ($keepAgreements && $agreements) {
            $kept[] = "Signed agreements ($agreements), in case of a legal claim.";
        }

        return $kept;
    }

    private function eraseEmployee(Employee $m, array &$subjects): array
    {
        $subjects['payroll_item'] = $m->items()->pluck('id')->all();
        PayrollItem::where('employee_id', $m->id)->toBase()->delete();
        $m->forceFill(['name' => self::ERASED, 'basic_salary' => 0, 'insurance_premium' => 0, 'mortgage_interest' => 0, 'erased_at' => now()] + array_fill_keys(['email', 'phone', 'job_title', 'national_id', 'kra_pin', 'nssf_no', 'shif_no', 'pay_method', 'pay_account'], null))->saveQuietly();
        if ($m->user_id && ($user = User::withTrashed()->find($m->user_id)) && ! $user->erased_at) {
            $subjects['user'] = [$user->id];
            $this->eraseUser($user);
        }

        return ['Work records such as tasks and comments, shown under "'.self::ERASED.'".', ...(Payslip::where('employee_id', $m->id)->exists() ? ['Payslips with their name and official numbers, because employment and tax law require them.'] : [])];
    }

    /** Removes exact positions but keeps the times and distances that show the visit happened. */
    public static function clearLocations(Builder $visits): void
    {
        $visits->toBase()->update(array_fill_keys(['check_in_latitude', 'check_in_longitude', 'check_out_latitude', 'check_out_longitude'], null));
    }

    private function eraseUser(User $u): array
    {
        DB::table('sessions')->where('user_id', $u->id)->delete();
        DB::table('sales_targets')->where('user_id', $u->id)->delete();
        DB::table('alerts')->where('user_id', $u->id)->delete();
        // Their team moves up to the next manager, so the reporting line stays whole.
        DB::table('users')->where('reports_to', $u->id)->update(['reports_to' => $u->reports_to]);
        DB::table('password_reset_tokens')->where('email', $u->email)->delete();
        DB::table('activity_logs')->where('user_id', $u->id)->update(['ip' => null]);
        $u->forceFill(['reports_to' => null, 'name' => self::ERASED, 'email' => "erased-user-{$u->id}@erased.invalid", 'phone' => null, 'password' => Str::random(60), 'active' => false,
            'remember_token' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'erased_at' => now()])->saveQuietly();

        return ['Work records such as tasks and comments, shown under "'.self::ERASED.'".'];
    }

    /** Removes document records at once, and their files as soon as the change is saved. */
    public function purgeDocuments(array $ids): void
    {
        if (! $ids) {
            return;
        }
        $versions = DB::table('document_versions')->whereIn('document_id', $ids)->get(['id', 'path']);
        $this->scrubLog(['document' => $ids, 'document_version' => $versions->pluck('id')->all()], []);
        DB::table('documents')->whereIn('id', $ids)->delete();
        DB::afterCommit(function () use ($versions) {
            foreach ($versions as $v) {
                Storage::disk('local')->delete($v->path);
                if (Storage::disk('local')->exists($v->path)) {
                    Log::error('An erased file could not be removed from storage.', ['path' => $v->path]);
                }
            }
        });
    }

    /**
     * The audit log keeps who did what and when, but not the erased details. This is the only
     * place that rewrites entries, and each erasure adds an entry of its own.
     */
    private function scrubLog(array $subjects, array $known): void
    {
        foreach ($subjects as $type => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('activity_logs')->where('subject_type', $type)->whereIn('subject_id', $chunk)
                    ->update(['changes' => null, 'description' => ucfirst(str_replace('_', ' ', $type)).' record (details erased)']);
            }
        }
        foreach (array_unique(array_filter($known, fn ($k) => mb_strlen((string) $k) >= 5)) as $value) {
            if ($value === self::ERASED || $this->stillHeld($value)) {
                continue; // someone else, or another record of the same person, still uses it
            }
            $json = trim(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"');
            DB::table('activity_logs')->whereRaw('position(? in description) > 0', [$value])
                ->update(['description' => DB::raw('left(replace(description, '.DB::getPdo()->quote($value).", '".self::ERASED."'), 255)")]);
            DB::table('activity_logs')->whereRaw('position(? in changes::text) > 0', [$json])
                ->update(['changes' => DB::raw('replace(changes::text, '.DB::getPdo()->quote($json).", '".self::ERASED."')::jsonb")]);
        }
    }

    private function stillHeld(string $value): bool
    {
        foreach (array_keys(self::TYPES) as $type) {
            $columns = [$type === 'lead' ? 'contact_name' : 'name', 'email', 'phone', ...($type === 'client_contact' ? ['whatsapp'] : [])];
            if (self::query($type)->where(fn ($q) => collect($columns)->each(fn ($c) => $q->orWhere($c, $value)))->exists()) {
                return true;
            }
        }

        return false;
    }

    private function morph(Model $m): array
    {
        return ['subject_type' => $m->getMorphClass(), 'subject_id' => $m->getKey()];
    }
}
