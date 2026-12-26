<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ClientContact;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectLink;
use App\Models\ProjectMilestone;
use App\Models\ProjectPayment;
use App\Models\Quotation;
use App\Models\User;
use App\Notifications\OwnerMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Projects in stages: what must be finished first, the owner's budget and decisions,
 * the payments due at each stage, and the plan for a new business.
 */
class Setup
{
    /** Stages of a new business: name, days, what comes first, owner must approve, deliverable, first tasks. */
    public const TEMPLATE = [
        'consultation' => ['Initial consultation', 1, [], false, null, ['Meet the owner for 2 to 3 hours']],
        'discovery' => ['Business discovery', 3, ['consultation'], false, null, ['Agree the concept, target clients and budget']],
        'assessment' => ['Business assessment', 5, ['discovery'], false, 'Assessment report', ['Study the market and competitors', 'Write the assessment report']],
        'scouting' => ['Location scouting', 14, ['assessment'], false, 'Location shortlist', ['Visit possible locations', 'Compare rent, foot traffic and space']],
        'location' => ['Location approval', 5, ['scouting'], true, null, ['Present the shortlist to the owner', 'Check the lease terms']],
        'structures' => ['Business structures and documents', 14, ['assessment'], false, 'Operating documents', ['Draft roles and reporting lines', 'Write procedures and contracts']],
        'coaching' => ['Business owner coaching', 30, ['assessment'], false, null, ['Hold the coaching sessions']],
        'design' => ['Interior design and 3D renders', 14, ['location'], true, '3D renders', ['Measure the space', 'Prepare the layout and renders']],
        'licensing' => ['Licensing and business registration', 21, ['location'], false, null, ['Register the business', 'Apply for county permits']],
        'fitout' => ['Interior fit-out', 49, ['design'], false, null, ['Appoint the contractor', 'Supervise the works', 'Inspect and list defects']],
        'equipment' => ['Equipment, tools and products', 28, ['design'], true, 'Purchase list', ['Get three quotes', 'Order and check deliveries']],
        'software' => ['Software installation', 7, ['equipment'], false, null, ['Install and test the booking and payment system']],
        'recruitment' => ['Staff recruitment', 14, ['structures', 'equipment'], false, null, ['Advertise and shortlist', 'Interview and make offers']],
        'managers' => ['Managers\' training', 5, ['recruitment'], false, null, ['Train the managers']],
        'staff' => ['Staff training', 7, ['managers'], false, null, ['Train the whole team']],
        'harmonization' => ['Technical harmonization', 3, ['fitout', 'software', 'staff'], false, null, ['Run a full trial day']],
        'launch_plan' => ['Launch planning', 10, ['structures', 'design'], true, 'Launch plan', ['Plan the launch and its promotion']],
        'launch' => ['Official business launch', 1, ['harmonization', 'licensing', 'launch_plan'], false, null, ['Open the business']],
        'support' => ['Post-launch management support', 30, ['launch'], false, null, ['Make weekly support visits', 'Review the first month']],
    ];

    public function __construct(private Inbox $inbox, private ProjectAlerts $alerts, private Quotations $quotations) {}

    // ---- Stages -----------------------------------------------------------------

    /** Every stage with its progress and what it waits for. */
    public function stages(Project $p): Collection
    {
        $rows = $p->milestones()->with('needs:id,name,completed_at,due_date', 'consultant')->withAvg('tasks as tasks_progress', 'progress')
            ->withCount(['tasks', 'tasks as started_count' => fn ($t) => $t->where('progress', '>', 0), 'tasks as done_count' => fn ($t) => $t->where('status', 'done')])->withSum('costs as spent', 'amount')->get();

        return $rows->map(function (ProjectMilestone $m) use ($p) {
            $waits = $m->needs->whereNull('completed_at');
            $late = ! $m->completed_at && (bool) $m->due_date?->lt(today());

            return $m->only('id', 'name', 'description', 'consultant_id', 'needs_approval', 'budget', 'completed_at', 'tasks_count', 'done_count') + [
                'start_date' => $m->start_date?->toDateString(), 'due_date' => $m->due_date?->toDateString(), 'after' => $m->needs->pluck('id')->all(), 'waits_for' => $waits->pluck('name')->values()->all(),
                'responsible' => $m->consultant?->name ?? $p->manager?->name, 'spent' => (float) $m->spent, 'late' => $late,
                'progress' => $m->completed_at ? 100 : min(99, (int) round((float) $m->tasks_progress)),
                'state' => match (true) {
                    (bool) $m->completed_at => 'completed', $waits->isNotEmpty() => 'waiting', $m->started_count > 0 => 'in_progress', default => 'not_started',
                }];
        });
    }

    /** Sets what must be finished before a stage. Circles would block every stage in them for good. */
    public function after(ProjectMilestone $m, array $ids): void
    {
        $all = DB::table('milestone_dependencies as d')->join('project_milestones as m', 'm.id', '=', 'd.milestone_id')->where('m.project_id', $m->project_id)->where('m.id', '!=', $m->id)->get(['d.milestone_id', 'd.needs_id'])->groupBy('milestone_id');
        $check = $ids;
        $seen = [];
        while ($check) {
            $id = (int) array_pop($check);
            if ($id === $m->id) {
                $this->stop('This would make two stages wait for each other.', 'after');
            }
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                array_push($check, ...($all[$id] ?? collect())->pluck('needs_id'));
            }
        }
        $changed = $m->needs()->sync($ids);
        if (array_filter($changed)) {
            ActivityLog::record('updated', $m, "What comes before stage \"{$m->name}\" changed");
        }
    }

    /** Work cannot begin in a stage while another stage must be finished first. */
    public function mayStart(?int $milestone): void
    {
        $waits = $milestone ? ProjectMilestone::find($milestone)?->needs()->whereNull('completed_at')->pluck('name') : null;
        if ($waits?->isNotEmpty()) {
            $this->stop('This stage cannot start yet. Complete '.$waits->map(fn ($n) => "\"$n\"")->join(', ', ' and ').' first.');
        }
    }

    public function toggle(ProjectMilestone $m, User $by): void
    {
        DB::transaction(function () use ($m, $by) {
            Project::lockForUpdate()->findOrFail($m->project_id);
            $m->refresh();
            if ($m->completed_at) {
                if ($next = $m->neededBy()->whereNotNull('completed_at')->value('name')) {
                    $this->stop("\"$next\" was completed after this stage. Reopen that one first.");
                }
                $m->update(['completed_at' => null, 'approved_by' => null]);

                return;
            }
            $this->mayStart($m->id);
            if ($open = $m->tasks()->where('status', '!=', 'done')->count()) {
                $this->stop("$open task(s) under this stage are still open.");
            }
            $decisions = ProjectDecision::where('milestone_id', $m->id)->where('status', '!=', 'withdrawn')->latest('id')->get();
            if ($decisions->contains('status', 'waiting')) {
                $this->stop('The owner has not answered a decision for this stage yet.');
            }
            // Only the latest answer counts: asking again after "changes requested" replaces the first answer.
            if ($m->needs_approval && $decisions->first()?->status !== 'approved') {
                $this->stop($decisions->isEmpty() ? 'The owner must approve this stage first. Ask for their decision under Owner.' : 'The owner asked for changes. Ask for their decision again when they are made.');
            }
            $m->update(['completed_at' => now(), 'approved_by' => $by->id]);
            foreach (ProjectPayment::where('milestone_id', $m->id)->with('invoice', 'project')->get()->reject->invoiced() as $pay) {
                $this->inbox->tell($this->inbox->holders('finance.manage'), ActivityLog::record('ready', $pay, "\"{$pay->name}\" on {$pay->project->name} can be invoiced"), $m->project_id);
            }
        });
    }

    /** Lays out a new business from the template. Left-out stages pass on what came before them. */
    public function plan(Project $p, array $keys, ?float $investment): void
    {
        DB::transaction(function () use ($p, $keys, $investment) {
            $p = Project::lockForUpdate()->findOrFail($p->id);
            if ($p->milestones()->exists()) {
                $this->stop('This project already has stages. Add or edit them one by one.');
            }
            $before = function (string $key) use (&$before, $keys): array {
                return collect(self::TEMPLATE[$key][2])->flatMap(fn ($k) => in_array($k, $keys, true) ? [$k] : $before($k))->unique()->values()->all();
            };
            $made = [];
            $begin = ($p->start_date ?? today())->copy();
            foreach (self::TEMPLATE as $key => [$name, $days, , $approval, $deliverable, $tasks]) {
                if (! in_array($key, $keys, true)) {
                    continue;
                }
                $needs = array_map(fn ($k) => $made[$k], $before($key));
                $start = collect($needs)->map(fn ($m) => $m->due_date->copy()->addDay())->max() ?? $begin->copy();
                $end = $start->copy()->addDays($days - 1);
                $m = $made[$key] = $p->milestones()->create(['name' => $name, 'start_date' => $start, 'due_date' => $end, 'needs_approval' => $approval]);
                $m->needs()->sync(array_map(fn ($n) => $n->id, $needs));
                foreach ($tasks as $title) {
                    $p->tasks()->create(['title' => $title, 'milestone_id' => $m->id, 'start_date' => $start, 'due_date' => $end, 'status' => 'todo', 'priority' => 'medium', 'progress' => 0]);
                }
                if ($deliverable) {
                    $p->deliverables()->create(['title' => $deliverable, 'milestone_id' => $m->id, 'due_date' => $end]);
                }
            }
            $last = collect($made)->max('due_date');
            $p->update(['investment_budget' => $investment ?? $p->investment_budget, 'due_date' => $p->due_date?->gt($last) ? $p->due_date : $last]);
        });
    }

    // ---- The owner -----------------------------------------------------------------

    /** Opens the private page for one contact and, if wanted, emails them the link. */
    public function invite(Project $p, ClientContact $c, bool $email): ProjectLink
    {
        if ($email && ! $c->email) {
            $this->stop('This contact has no email address. Copy the link and send it another way.', 'email');
        }
        $link = ProjectLink::firstOrCreate(['project_id' => $p->id, 'client_contact_id' => $c->id]);
        ActivityLog::record('invited', $p, "{$c->name} can follow {$p->name} by private link");
        $link->update(['email_status' => $email ? 'pending' : ($link->email_status ?? 'not_emailed')]);
        if ($email) {
            $this->mail($link);
        }

        return $link;
    }

    public function ask(Project $p, array $d, User $by): ProjectDecision
    {
        $file = null;
        if ($d['deliverable_id'] ?? null) {
            $row = $p->deliverables()->with('document.latestVersion')->findOrFail($d['deliverable_id']);
            if ($row->status !== 'approved' || ! $row->document?->latestVersion) {
                $this->stop('Approve this deliverable first. The owner should only see work that passed your own review.', 'deliverable_id');
            }
            $file = $row->document->latestVersion->version;
        }
        $row = ProjectDecision::create($d + ['project_id' => $p->id, 'file_version' => $file, 'created_by' => $by->id]);
        foreach (ProjectLink::where('project_id', $p->id)->with('contact')->get()->filter(fn ($l) => $l->contact->email) as $link) {
            $this->mail($link, $row);
        }

        return $row;
    }

    public function answer(ProjectDecision $d, array $a, ClientContact $who, string $channel, ?User $by = null): void
    {
        DB::transaction(function () use ($d, $a, $who, $channel, $by) {
            $d = ProjectDecision::lockForUpdate()->with('project')->findOrFail($d->id);
            if ($d->status !== 'waiting') {
                $this->stop('This decision has already been answered or withdrawn. Refresh the page to see it.');
            }
            $ok = $a['answer'] === 'approved';
            if ($ok && $d->options && ! in_array($a['choice'] ?? null, $d->options, true)) {
                $this->stop('Choose one of the options.', 'choice');
            }
            $d->update(['status' => $a['answer'], 'choice' => $ok && $d->options ? $a['choice'] : null, 'answer_note' => $a['note'] ?? null, 'client_contact_id' => $who->id, 'answered_at' => now(), 'answer_channel' => $channel, 'answer_recorded_by' => $by?->id]);
            $this->inbox->tell($this->line($d->project), ActivityLog::record('answered', $d, 'The owner '.($ok ? ($d->options ? "chose \"{$d->choice}\" for" : 'approved') : 'asked for changes to')." \"{$d->title}\""), $d->project_id);
        });
    }

    /** Sends after the person has their answer, so a slow mail server delays nobody. */
    private function mail(ProjectLink $link, ?ProjectDecision $decision = null): void
    {
        DB::afterCommit(fn () => app()->terminating(function () use ($link, $decision) {
            try {
                $link->load('contact', 'project');
                Notification::route('mail', $link->contact->email)->notifyNow(new OwnerMail($link, $decision));
                $status = ProjectAlerts::emailReady() ? 'sent' : 'logged';
            } catch (Throwable $e) {
                report($e);
                $status = 'failed';
            }
            ProjectLink::whereKey($link->id)->update(['email_status' => $status]);
        }));
    }

    // ---- Payments --------------------------------------------------------------------

    public function payments(Project $p): Collection
    {
        return ProjectPayment::where('project_id', $p->id)->with(['milestone:id,name,completed_at,due_date', 'invoice' => fn ($i) => $i->withSum('payments as paid', 'amount')])->get()
            ->sortBy(fn ($x) => [$x->milestone?->due_date?->timestamp ?? 0, $x->id])->values()
            ->map(fn ($x) => $x->only('id', 'name', 'amount', 'milestone_id') + ['when' => $x->milestone ? "When \"{$x->milestone->name}\" is complete" : 'When the project starts', 'state' => $x->state(),
                'invoice' => $x->invoiced() ? $x->invoice->only('id', 'code', 'total') + ['paid' => (float) $x->invoice->paid, 'due_date' => $x->invoice->due_date->toDateString()] : null]);
    }

    /** The plan can never ask for more than the contract. */
    public function savePayment(Project $p, ?ProjectPayment $row, array $d): void
    {
        DB::transaction(function () use ($p, $row, $d) {
            $p = Project::lockForUpdate()->findOrFail($p->id);
            if ($row?->invoiced()) {
                $this->stop('This payment has an invoice, so it can no longer be changed.');
            }
            $free = round($p->contract_value - (float) ProjectPayment::where('project_id', $p->id)->when($row, fn ($q) => $q->where('id', '!=', $row->id))->sum('amount'), 2);
            if ($d['amount'] > $free) {
                $this->stop('Only KES '.number_format($free, 2).' of the contract value is not planned yet.', 'amount');
            }
            $row ? $row->update($d) : ProjectPayment::create($d + ['project_id' => $p->id]);
        });
    }

    public function invoice(ProjectPayment $row, array $d, User $by): Invoice
    {
        return DB::transaction(function () use ($row, $d, $by) {
            $p = Project::lockForUpdate()->findOrFail($row->project_id);
            $row = ProjectPayment::lockForUpdate()->with('milestone', 'invoice')->findOrFail($row->id);
            if ($row->invoiced()) {
                $this->stop('This payment already has an invoice.');
            }
            if ($row->state() !== 'ready') {
                $this->stop("This payment is due when \"{$row->milestone->name}\" is complete.");
            }
            $quotation = $p->engagement_id ? Quotation::lockForUpdate()->where('engagement_id', $p->engagement_id)->first() : null;
            if ($quotation) {
                $invoice = $this->quotations->charge($quotation, $row->amount, "{$row->name}, {$p->name}", $d['invoice_date'], $d['due_date'], $by);
            } else {
                $before = (float) Invoice::where('project_id', $p->id)->whereNull('voided_at')->sum('subtotal');
                if ($before + $row->amount > $p->contract_value + 1) {
                    $this->stop('Invoices for this project would come to more than its contract value. KES '.number_format($before, 2).' before VAT is already invoiced.');
                }
                $tax = round($row->amount * $d['tax_rate'] / 100, 2);
                $invoice = Invoice::create(['client_id' => $p->client_id, 'project_id' => $p->id, 'invoice_date' => $d['invoice_date'], 'due_date' => $d['due_date'], 'description' => mb_substr("{$row->name}, {$p->name}", 0, 490),
                    'subtotal' => $row->amount, 'tax' => $tax, 'total' => round($row->amount + $tax, 2), 'created_by' => $by->id]);
                $invoice->items()->create(['description' => mb_substr("{$row->name}, {$p->name}", 0, 250), 'quantity' => 1, 'unit_price' => $row->amount, 'amount' => $row->amount]);
            }
            $row->update(['invoice_id' => $invoice->id]);

            return $invoice;
        });
    }

    // ---- Reminders ----------------------------------------------------------------------

    /** Tells the managers once about each stage that runs late and each answer that is overdue. */
    public function remind(): int
    {
        $sent = 0;
        $running = fn ($q) => $q->whereIn('status', ['approved', 'not_started', 'in_progress', 'under_review']);
        $tell = function ($row, string $date, string $text) use (&$sent) {
            $told = ActivityLog::where('subject_type', $row->getMorphClass())->where('subject_id', $row->id)->where('action', 'late')->where('created_at', '>', $row->$date)->exists(); // a new date can run late again
            if (! $told) {
                $this->inbox->tell($this->line($row->project), ActivityLog::record('late', $row, $text), $row->project_id);
                $sent++;
            }
        };
        ProjectMilestone::with('project')->whereNull('completed_at')->where('due_date', '<', today()->toDateString())->whereHas('project', $running)->get()
            ->each(fn ($m) => $tell($m, 'due_date', "Stage \"{$m->name}\" is late. It was due {$m->due_date->format('j F')}"));
        ProjectDecision::with('project')->where('status', 'waiting')->where('answer_by', '<', today()->toDateString())->whereHas('project', $running)->get()
            ->each(fn ($d) => $tell($d, 'answer_by', "The owner has not answered \"{$d->title}\", due {$d->answer_by->format('j F')}"));

        return $sent;
    }

    private function line(Project $p): Collection
    {
        $line = $this->alerts->line($p);

        return $line->isNotEmpty() ? $line : $this->inbox->holders('projects.manage');
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
