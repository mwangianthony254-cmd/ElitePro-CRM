<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\MarketingAccount;
use App\Models\Project;
use App\Models\ReportRun;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Builds every management report from the records at the moment it is opened. A figure that cannot be
 * split by a chosen filter is left out and named, so no number ever covers more than the filters say.
 */
class Reports
{
    /** key => [title, what it answers, rights needed besides reports.view, filters]. */
    public const LIST = [
        'daily' => ['Daily accomplishments', 'What was planned and done on one day', ['projects.view_all', 'visits.view'], ['county', 'consultant', 'client', 'tier', 'service']],
        'weekly' => ['Weekly accomplishments', 'Planned against completed work, sales, placements, training and open issues', ['projects.view_all', 'visits.view'], ['county', 'consultant', 'client', 'tier', 'service']],
        'management' => ['Monthly management report', 'The whole company, compared with the period before', ['projects.view_all', 'visits.view'], ['county', 'client', 'tier', 'service']],
        'consultants' => ['Consultant performance', 'Work, ratings, complaints and expired papers for each consultant', ['consultants.view'], ['county', 'consultant']],
        'sales' => ['Sales', 'Enquiries, sales activity, conversions and targets', ['leads.view'], ['county', 'service', 'department']],
        'recruitment' => ['Recruitment', 'People placed with clients and consultant applications', ['projects.view_all'], ['county', 'client', 'consultant', 'tier']],
        'training' => ['Training', 'Sessions, attendance and certificates', ['training.view', 'projects.view_all'], ['county', 'client', 'consultant', 'tier']],
        'satisfaction' => ['Client satisfaction', 'Ratings, comments and complaints', ['projects.view_all', 'visits.view'], ['county', 'client', 'consultant', 'tier']],
        'financial' => ['Financial', 'Income, costs, profit and cash', ['finance.view'], ['county', 'client', 'tier', 'service']],
        'tax' => ['Tax compliance', 'Withholding tax, VAT received and payroll deductions', ['finance.view'], ['consultant']],
        'commission' => ['Commission statements', 'What each person earned and what is still owed', ['finance.view'], ['consultant', 'client']],
        'growth' => ['Business growth', 'New, returning and lost clients', ['projects.view_all'], ['county', 'tier']],
        'county' => ['County performance', 'Businesses, work and income in each county', ['projects.view_all', 'visits.view'], ['county', 'tier']],
        'services' => ['Service profitability', 'What each service brings in and costs', ['finance.view'], ['county', 'client', 'tier', 'service']],
        'referrals' => ['Loyalty and referrals', 'Referred clients, rewards and points', ['loyalty.view'], ['county', 'service']],
        'marketing' => ['Digital marketing', 'Promised and published content, and results', ['marketing.view', 'projects.view_all'], ['county', 'client', 'consultant', 'tier']],
    ];

    // Which column each filter uses. Leaving one out means the figure cannot be split that way.
    private const ON_CLIENT = ['county' => 'c.county', 'tier' => 'c.tier_id', 'client' => 'c.id'];

    private const ON_VISIT = self::ON_CLIENT + ['consultant' => 'v.consultant_id', 'service' => 'v.service_category_id'];

    private const ON_PROJECT = self::ON_CLIENT + ['service' => 'pr.service_category_id'];

    private const ON_EARNING = self::ON_CLIENT + ['consultant' => 'e.consultant_id', 'service' => 'pr.service_category_id'];

    private const ON_LEAD = ['county' => 'l.county', 'client' => 'l.client_id', 'service' => 'l.service_category_id', 'department' => 'u.department_id'];

    private const ON_CONTACT = ['department' => 'u.department_id'];

    private const ON_QUOTE = ['county' => 'coalesce(c.county, l.county)', 'tier' => 'c.tier_id', 'client' => 'q.client_id', 'service' => 'q.service_category_id', 'department' => 'u.department_id'];

    private const ON_PLACEMENT = self::ON_CLIENT + ['consultant' => 'p.consultant_id'];

    private const ON_TRAINING = self::ON_CLIENT + ['consultant' => 't.trainer_id'];

    private const ON_COMPLAINT = self::ON_CLIENT + ['consultant' => 'm.consultant_id'];

    private const ON_CONSULTANT = ['county' => 'k.county', 'consultant' => 'k.id'];

    /** Visits that were never part of the plan. */
    private const NOT_WORK = ['draft', 'cancelled', 'declined'];

    /** Rows shown in one table. The reader is told when there are more. */
    private const MOST = 200;

    private array $f = [];

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    private User $user;

    private array $parts = [];

    private array $left = [];

    private array $notes = [];

    public function __construct(private Profit $profit, private SalesTargets $targets, private Marketing $marketing, private Inbox $inbox) {}

    public static function allowed(User $u, string $key): bool
    {
        return isset(self::LIST[$key]) && collect(['reports.view', ...self::LIST[$key][2]])->every(fn ($p) => $u->can($p));
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    public static function period(string $key): array
    {
        $today = CarbonImmutable::today();

        return match ($key) {
            'daily' => [$today, $today],
            'weekly' => [$today->startOfWeek()->subWeek(), $today->startOfWeek()->subDay()],
            default => [$today->startOfMonth(), $today],
        };
    }

    /** $f holds the filters that were chosen: county, consultant, client, department, tier, service. */
    public function build(string $key, CarbonImmutable $from, CarbonImmutable $to, array $f, User $user): array
    {
        [$this->f, $this->from, $this->to, $this->user] = [array_filter($f), $from->startOfDay(), $to->startOfDay(), $user];
        $this->parts = $this->left = $this->notes = [];
        $this->{$key}();
        if ($this->left) {
            $this->notes[] = 'Left out because the chosen filters do not apply to them: '.implode(', ', array_unique($this->left)).'.';
        }

        return ['key' => $key, 'title' => self::LIST[$key][0], 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'made_at' => now(), 'filters' => $this->names(),
            'parts' => array_values(array_filter($this->parts, fn ($p) => isset($p['columns']) || $p['figures'])), 'notes' => $this->notes];
    }

    /** Announces last week's and last month's report once each, however often this runs. */
    public function announce(): int
    {
        $today = CarbonImmutable::today();
        $month = $today->startOfMonth()->subMonth();
        $made = 0;
        foreach (['weekly' => self::period('weekly'), 'management' => [$month, $month->endOfMonth()->startOfDay()]] as $key => [$from, $to]) {
            $run = ReportRun::firstOrCreate(['key' => $key, 'from_on' => $from->toDateString(), 'to_on' => $to->toDateString()]);
            if ($run->wasRecentlyCreated) {
                $text = $key === 'weekly' ? 'The report on the week of '.$from->format('j F').' is ready' : 'The management report for '.$from->format('F Y').' is ready';
                $this->inbox->tell($this->inbox->role('management')->filter(fn ($u) => self::allowed($u, $key)), ActivityLog::record('report_ready', $run, $text));
                $made++;
            }
        }

        return $made;
    }

    // ---- Accomplishments ---------------------------------------------------------------

    private function daily(): void
    {
        $this->work();
        $this->table('Visits and sessions', ['Time' => 'text', 'What' => 'text', 'Client' => 'text', 'Consultant' => 'text', 'Status' => 'label'], self::ON_VISIT, fn () => $this->visits()->join('consultants as k', 'k.id', '=', 'v.consultant_id')->orderBy('v.starts_at')
            ->selectRaw("to_char(v.starts_at, 'HH24:MI') as time, v.title, c.name as client, k.name as consultant, v.status"));
        $this->issues();
    }

    private function weekly(): void
    {
        $this->work();
        $this->table('Planned and completed each day', ['Day' => 'date', 'Planned' => 'number', 'Completed' => 'number', 'Not completed' => 'number', 'Approved by client' => 'number'], self::ON_VISIT, fn () => $this->visits()->selectRaw('v.starts_at::date as day, '.self::outcome())->groupByRaw('v.starts_at::date')->orderBy('day'));
        $this->byConsultant();
        $this->issues();
    }

    private function management(): void
    {
        $days = (int) $this->from->diffInDays($this->to) + 1;
        $whole = $this->from->day === 1 && $this->to->isSameDay($this->to->endOfMonth());
        // Whole months are compared with whole months, anything else with the same number of days before it.
        $before = $whole ? [$this->from->subMonths((int) round($this->from->diffInMonths($this->to->addDay()))), $this->from->subDay()] : [$this->from->subDays($days), $this->from->subDay()];
        $rows = [];
        foreach ([['Visits and sessions completed', 'number', self::ON_VISIT, fn () => $this->visits()->whereIn('v.status', Visit::DONE)->count(), null],
            ['New enquiries', 'number', self::ON_LEAD, fn () => $this->leads('created_at')->count(), 'leads.view'], ['Enquiries won', 'number', self::ON_LEAD, fn () => $this->leads('closed_at')->where('l.stage', 'won')->count(), 'leads.view'],
            ['New clients', 'number', self::ON_CLIENT, fn () => $this->clients()->whereBetween('c.client_since', $this->days())->count(), null], ['Complaints received', 'number', self::ON_COMPLAINT, fn () => $this->complaints('created_at')->count(), null],
            ['Projects completed', 'number', self::ON_PROJECT, fn () => $this->projects()->where('pr.status', 'completed')->whereBetween('pr.completed_at', $this->times())->count(), null],
            ['Received from clients', 'money', self::ON_PROJECT, fn () => (float) $this->payments()->sum('p.amount'), 'finance.view']] as [$name, $format, $on, $value, $can]) {
            if ($can && ! $this->user->can($can)) {
                continue;
            }
            if (! $this->fits($on)) {
                $this->left[] = $name;
                continue;
            }
            $now = $value();
            [$from, $to] = [$this->from, $this->to];
            [$this->from, $this->to] = $before;
            $then = $value();
            [$this->from, $this->to] = [$from, $to];
            $rows[] = [$name, ['value' => $now, 'format' => $format], ['value' => $then, 'format' => $format], ['value' => $now - $then, 'format' => $format]];
        }
        $this->parts[] = ['title' => 'Compared with '.$before[0]->format('j M Y').' to '.$before[1]->format('j M Y'), 'columns' => [['What', 'text'], ['This period', 'number'], ['Before', 'number'], ['Change', 'number']], 'rows' => $rows, 'total' => null];
        $this->work();
        $this->group('Finance');
        $s = ! $this->f && $this->user->can('finance.view') ? $this->profit->summary($this->from, $this->to) : [];
        foreach (['income' => 'Income without VAT', 'gross_profit' => 'Gross profit', 'net_profit' => 'Net profit', 'cash_flow' => 'Cash in less cash out', 'payables' => 'Owed to consultants and staff today', 'tax_owed' => 'Withholding tax not yet paid to KRA'] as $k => $name) {
            $this->fig($name, 'money', [], fn () => $s[$k], 'finance.view');
        }
        $this->byConsultant();
        $this->issues();
    }

    /** The headline figures shared by the daily, weekly and monthly reports. */
    private function work(): void
    {
        $v = $this->fits(self::ON_VISIT) ? $this->visits()->selectRaw(self::outcome().", count(*) filter (where v.status = 'missed') as missed, round(avg(v.client_rating), 1) as rating")->first() : null;
        $this->group('Work with clients');
        foreach (['planned' => 'Planned visits and sessions', 'done' => 'Completed', 'open' => 'Not completed', 'missed' => 'Missed', 'approved' => 'Approved by client'] as $k => $name) {
            $this->fig($name, 'number', self::ON_VISIT, fn () => (int) $v->$k);
        }
        $this->fig('Completion rate', 'percent', self::ON_VISIT, fn () => self::share($v->done, $v->planned));
        $this->fig('Average client rating', 'rating', self::ON_VISIT, fn () => $v->rating);
        $this->group('Sales');
        $this->activity();
        $this->group('People and training');
        $this->fig('People placed with clients', 'number', self::ON_PLACEMENT, fn () => $this->placements()->count());
        $this->fig('Training sessions planned', 'number', self::ON_TRAINING, fn () => $this->sessions()->count());
        $this->fig('Training sessions held', 'number', self::ON_TRAINING, fn () => $this->sessions()->whereNotNull('s.held_at')->count());
        $this->fig('Certificates issued', 'number', self::ON_TRAINING, fn () => $this->learners()->whereBetween('n.certified_at', $this->times())->count());
        $this->group('Money');
        $this->fig('Received from clients', 'money', self::ON_PROJECT, fn () => (float) $this->payments()->sum('p.amount'), 'finance.view');
        $this->fig('Consultant pay approved', 'money', self::ON_EARNING, fn () => (float) $this->earnings()->whereNotNull('e.consultant_id')->whereIn('e.status', ['approved', 'paid'])->sum('e.amount'), 'finance.view');
        $this->fig('Clients still owe today', 'money', self::ON_PROJECT, fn () => $this->owed(), 'finance.view');
        $this->group('Content');
        $on = self::ON_CLIENT + ['consultant' => 'a.consultant_id'];
        $this->fig('Content planned', 'number', $on, fn () => (int) $this->content()->sum('i.quantity'), 'marketing.view');
        $this->fig('Content published', 'number', $on, fn () => (int) $this->content()->where('i.status', 'published')->sum('i.published_quantity'), 'marketing.view');
    }

    /** What sales people did in the period. */
    private function activity(): void
    {
        $this->fig('New enquiries', 'number', self::ON_LEAD, fn () => $this->leads('created_at')->count(), 'leads.view');
        $this->fig('Calls made', 'number', self::ON_CONTACT, fn () => $this->contacts()->where('n.type', 'call')->count(), 'leads.view');
        $this->fig('Meetings held', 'number', self::ON_CONTACT, fn () => $this->contacts()->where('n.type', 'meeting')->count() + $this->consultations()->where('o.status', 'completed')->count(), 'leads.view');
        $this->fig('Quotations sent', 'number', self::ON_QUOTE, fn () => $this->quotes()->count(), 'quotations.view');
        $this->fig('Enquiries won', 'number', self::ON_LEAD, fn () => $this->leads('closed_at')->where('l.stage', 'won')->count(), 'leads.view');
        $this->fig('Enquiries lost', 'number', self::ON_LEAD, fn () => $this->leads('closed_at')->where('l.stage', 'lost')->count(), 'leads.view');
    }

    private function byConsultant(): void
    {
        $this->table('By consultant', ['Consultant' => 'text', 'Planned' => 'number', 'Completed' => 'number', 'Not completed' => 'number', 'Approved by client' => 'number'], self::ON_VISIT, fn () => $this->visits()->join('consultants as k', 'k.id', '=', 'v.consultant_id')->selectRaw('k.name, '.self::outcome())->groupBy('k.id', 'k.name')->orderByDesc('done')->orderBy('k.name'));
    }

    /** Work nobody should have to go looking for. */
    private function issues(): void
    {
        $visits = DB::table('visits as v')->join('clients as c', 'c.id', '=', 'v.client_id')->join('consultants as k', 'k.id', '=', 'v.consultant_id')
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('v.status', 'missed')->whereBetween('v.starts_at', $this->times()))->orWhere(fn ($m) => $m->whereIn('v.status', ['report_due', 'returned'])->where('v.report_due_at', '<', now()))->orWhere('v.status', 'disputed'))
            ->selectRaw("case v.status when 'missed' then 'Missed visit' when 'disputed' then 'Work not accepted' else 'Report late' end as kind, v.title as what, c.name as client, k.name as who, coalesce(case when v.status = 'missed' then v.starts_at end, v.report_due_at, v.starts_at)::date as due");
        $complaints = DB::table('complaints as m')->join('clients as c', 'c.id', '=', 'm.client_id')->leftJoin('users as u', 'u.id', '=', 'm.assigned_to')->where('m.status', '!=', 'resolved')
            ->selectRaw("'Open complaint', m.code, c.name, u.name, m.due_at::date");
        $tasks = DB::table('project_tasks as k')->join('projects as pr', 'pr.id', '=', 'k.project_id')->join('clients as c', 'c.id', '=', 'pr.client_id')->leftJoin('users as u', 'u.id', '=', 'k.assignee_id')->whereNull('k.deleted_at')->whereNull('pr.deleted_at')->whereIn('pr.status', Project::OPEN)->where('k.status', '!=', 'done')->where('k.due_date', '<', today()->toDateString())
            ->selectRaw("'Late task', k.title, c.name, u.name, k.due_date");
        $all = $this->apply($visits, self::ON_VISIT)->unionAll($this->apply($complaints, self::ON_COMPLAINT));
        if (! isset($this->f['consultant'])) { // tasks belong to accounts, not consultants
            $all->unionAll($this->apply($tasks, self::ON_PROJECT));
        }
        if (isset($this->f['service'])) {
            $this->left[] = 'Open issues';

            return;
        }
        $this->table('Open issues today', ['Issue' => 'text', 'What' => 'text', 'Client' => 'text', 'Who' => 'text', 'Due' => 'date'], $this->all(), fn () => $all->orderBy('due'));
    }

    // ---- People and work ------------------------------------------------------------------

    private function consultants(): void
    {
        $people = fn () => $this->apply(DB::table('consultants as k')->whereNull('k.deleted_at')->whereNull('k.erased_at'), self::ON_CONSULTANT);
        $visits = $this->apply(DB::table('visits as v')->join('consultants as k', 'k.id', '=', 'v.consultant_id'), self::ON_CONSULTANT)->whereNotIn('v.status', self::NOT_WORK)->whereBetween('v.starts_at', $this->times());
        $this->group('Consultants');
        $this->fig('Active today', 'number', self::ON_CONSULTANT, fn () => $people()->where('k.status', 'active')->count());
        $this->fig('Applied in the period', 'number', self::ON_CONSULTANT, fn () => $people()->whereBetween('k.created_at', $this->times())->count());
        $v = (clone $visits)->selectRaw(self::outcome().', round(avg(v.client_rating), 1) as rating')->first();
        $this->fig('Completed visits', 'number', self::ON_CONSULTANT, fn () => (int) $v->done);
        $this->fig('Completion rate', 'percent', self::ON_CONSULTANT, fn () => self::share($v->done, $v->planned));
        $this->fig('Average rating', 'rating', self::ON_CONSULTANT, fn () => $v->rating);
        $money = $this->user->can('finance.view');
        $sums = (clone $visits)->selectRaw('v.consultant_id as id, '.self::outcome().", count(*) filter (where v.status = 'missed') as missed, round(avg(v.client_rating), 1) as rating")->groupBy('v.consultant_id')->get()->keyBy('id');
        $complaints = $this->complaints('created_at', false)->selectRaw('m.consultant_id as id, count(*) as n')->groupBy('m.consultant_id')->pluck('n', 'id');
        $earned = $money ? DB::table('earnings')->where('status', '!=', 'rejected')->whereBetween('earned_on', $this->days())->whereNotNull('consultant_id')->selectRaw('consultant_id as id, sum(amount) as n')->groupBy('consultant_id')->pluck('n', 'id') : [];
        $papers = DB::table('documents')->whereNull('deleted_at')->whereNotNull('consultant_id')->where('expires_at', '<', today()->toDateString())->selectRaw('consultant_id as id, count(*) as n')->groupBy('consultant_id')->pluck('n', 'id');
        $rows = $people()->where(fn ($q) => $q->where('k.status', 'active')->orWhereIn('k.id', $sums->keys()))->orderBy('k.name')->get(['k.id', 'k.name', 'k.county'])->map(fn ($k) => [$k->name, $k->county, (int) ($sums[$k->id]->planned ?? 0), (int) ($sums[$k->id]->done ?? 0), (int) ($sums[$k->id]->missed ?? 0), (int) ($sums[$k->id]->approved ?? 0), $sums[$k->id]->rating ?? null, (int) ($complaints[$k->id] ?? 0), (int) ($papers[$k->id] ?? 0), ...($money ? [(float) ($earned[$k->id] ?? 0)] : [])]);
        $this->rows('Each consultant', ['Consultant' => 'text', 'County' => 'text', 'Planned' => 'number', 'Completed' => 'number', 'Missed' => 'number', 'Approved by client' => 'number', 'Rating' => 'rating', 'Complaints' => 'number', 'Expired papers' => 'number'] + ($money ? ['Earned' => 'money'] : []), $rows->all());
        $this->table('Specialisations of active consultants', ['Specialisation' => 'text', 'Consultants' => 'number'], self::ON_CONSULTANT, fn () => $people()->where('k.status', 'active')->join('consultant_specialisation as x', 'x.consultant_id', '=', 'k.id')->join('specialisations as s', 's.id', '=', 'x.specialisation_id')->selectRaw('s.name, count(*) as n')->groupBy('s.name')->orderByDesc('n')->orderBy('s.name'));
    }

    private function sales(): void
    {
        $this->group('Sales');
        $this->activity();
        $won = $this->fits(self::ON_LEAD) ? $this->leads('closed_at')->selectRaw("count(*) filter (where l.stage = 'won') as won, count(*) filter (where l.stage in ('won', 'lost')) as closed, coalesce(sum(l.estimated_value) filter (where l.stage = 'won'), 0) as value")->first() : null;
        $this->fig('Won out of all closed', 'percent', self::ON_LEAD, fn () => self::share($won->won, $won->closed));
        $this->fig('Estimated value won', 'money', self::ON_LEAD, fn () => (float) $won->value);
        $this->fig('Received from clients', 'money', self::ON_PROJECT, fn () => (float) $this->payments()->sum('p.amount'), 'finance.view');
        $people = DB::table('users as u')->leftJoin('departments as d', 'd.id', '=', 'u.department_id')->when($this->f['department'] ?? null, fn ($q, $v) => $q->where('u.department_id', $v))->orderBy('u.name')->get(['u.id', 'u.name', 'd.name as department'])->keyBy('id');
        $count = fn (Builder $q, string $who, string $what = 'count(*)') => $q->selectRaw("$who as who, $what as n")->groupByRaw($who)->pluck('n', 'who');
        $sets = [$count($this->leads('created_at'), 'l.assigned_to'), $count($this->leads('closed_at')->where('l.stage', 'won'), 'l.assigned_to'), $count($this->leads('closed_at')->where('l.stage', 'won'), 'l.assigned_to', 'coalesce(sum(l.estimated_value), 0)')];
        $all = ! array_diff(array_keys($this->f), ['department']);
        if ($all) { // calls and meetings have no county or service
            array_push($sets, $count($this->contacts()->where('n.type', 'call'), 'n.user_id'), $count($this->contacts()->where('n.type', 'meeting'), 'n.user_id'));
        }
        $ids = collect($sets)->flatMap(fn ($s) => $s->keys())->unique()->filter(fn ($id) => $people->has($id));
        $this->rows('Each salesperson', ['Name' => 'text', 'Department' => 'text', 'New enquiries' => 'number', 'Won' => 'number', 'Estimated value won' => 'money'] + ($all ? ['Calls' => 'number', 'Meetings logged' => 'number'] : []), $people->only($ids->all())->map(fn ($p) => [$p->name, $p->department, ...array_map(fn ($s) => (float) ($s[$p->id] ?? 0), $sets)])->values()->all());
        if ($this->user->can('finance.view')) {
            $year = $this->to->year;
            if (! $this->f) {
                $company = $this->targets->company($year);
                $rows = [['The whole company', $company['target'], $company['achieved'], $company['percent'] ?? null], ...array_map(fn ($t) => [$t['name'], $t['target'], $t['achieved'], $t['percent'] ?? null], $this->targets->staff($year))];
                $this->rows("Targets for the whole of $year", ['Who' => 'text', 'Target' => 'money', 'Received so far' => 'money', 'Reached' => 'percent'], $rows);
            } else {
                $this->left[] = 'Targets';
            }
        }
        $this->table('Where enquiries came from', ['Source' => 'label', 'New enquiries' => 'number', 'Won so far' => 'number'], self::ON_LEAD, fn () => $this->leads('created_at')->selectRaw("l.source, count(*) as n, count(*) filter (where l.stage = 'won') as won")->groupBy('l.source')->orderByDesc('n'));
        $this->table('Why enquiries were lost', ['Reason' => 'text', 'Enquiries' => 'number'], self::ON_LEAD, fn () => $this->leads('closed_at')->where('l.stage', 'lost')->selectRaw("coalesce(l.lost_reason, 'No reason given') as reason, count(*) as n")->groupByRaw("coalesce(l.lost_reason, 'No reason given')")->orderByDesc('n'));
    }

    private function recruitment(): void
    {
        $this->group('Placements');
        $this->fig('People placed', 'number', self::ON_PLACEMENT, fn () => $this->placements()->count());
        $this->fig('Of these, still employed', 'number', self::ON_PLACEMENT, fn () => $this->placements()->where(fn ($q) => $q->whereNull('p.left_on')->orWhere('p.left_on', '>', today()->toDateString()))->count());
        $this->fig('Left in the period', 'number', self::ON_PLACEMENT, fn () => $this->placements(false)->whereBetween('p.left_on', $this->days())->count());
        $work = self::ON_CLIENT;
        $recruiting = fn () => $this->projects()->where('sc.name', 'Recruitment');
        $this->fig('Recruitment projects open today', 'number', $work, fn () => $recruiting()->whereIn('pr.status', Project::OPEN)->count());
        $this->fig('Recruitment projects completed', 'number', $work, fn () => $recruiting()->where('pr.status', 'completed')->whereBetween('pr.completed_at', $this->times())->count());
        $this->group('Consultant applications');
        $applied = fn () => $this->apply(DB::table('consultants as k'), self::ON_CONSULTANT)->whereNull('k.deleted_at')->whereBetween('k.created_at', $this->times());
        $can = 'consultants.view';
        $this->fig('Received', 'number', self::ON_CONSULTANT, fn () => $applied()->count(), $can);
        $this->fig('Approved so far', 'number', self::ON_CONSULTANT, fn () => $applied()->whereIn('k.status', ['approved', 'active'])->count(), $can);
        $this->fig('Refused so far', 'number', self::ON_CONSULTANT, fn () => $applied()->where('k.status', 'rejected')->count(), $can);
        // Names stay in the placement records, because reports are downloaded and passed on.
        $this->table('People placed', ['Placement' => 'text', 'Job' => 'text', 'Client' => 'text', 'County' => 'text', 'Recruited by' => 'text', 'Started' => 'date', 'Left' => 'date'], self::ON_PLACEMENT, fn () => $this->placements()->leftJoin('consultants as k', 'k.id', '=', 'p.consultant_id')->orderBy('p.started_on')->orderBy('p.id')->selectRaw('p.code, p.job_title, c.name as client, c.county, k.name as who, p.started_on, p.left_on'));
        $this->table('Where applications came from', ['Source' => 'label', 'Applications' => 'number'], self::ON_CONSULTANT, fn () => $applied()->selectRaw('k.source, count(*) as n')->groupBy('k.source')->orderByDesc('n'), $can);
    }

    private function training(): void
    {
        $this->group('Training');
        $this->fig('Sessions planned', 'number', self::ON_TRAINING, fn () => $this->sessions()->count());
        $this->fig('Sessions held', 'number', self::ON_TRAINING, fn () => $this->sessions()->whereNotNull('s.held_at')->count());
        $classes = fn () => $this->apply(DB::table('trainings as t')->leftJoin('clients as c', 'c.id', '=', 't.client_id'), self::ON_TRAINING)->where('t.status', 'completed')->whereBetween('t.completed_at', $this->times());
        $this->fig('Classes completed', 'number', self::ON_TRAINING, fn () => $classes()->count());
        $this->fig('People in completed classes', 'number', self::ON_TRAINING, fn () => $classes()->join('enrolments as n', 'n.training_id', '=', 't.id')->count());
        $here = fn () => $this->sessions()->join('attendances as x', 'x.training_session_id', '=', 's.id');
        $this->fig('Attendance', 'percent', self::ON_TRAINING, fn () => self::share($here()->whereIn('x.status', ['present', 'late'])->count(), $here()->count()));
        $this->fig('Certificates issued', 'number', self::ON_TRAINING, fn () => $this->learners()->whereBetween('n.certified_at', $this->times())->count());
        $this->table('Classes with sessions in the period', ['Class' => 'text', 'Client' => 'text', 'Trainer' => 'text', 'Status' => 'label', 'Sessions' => 'number', 'Held' => 'number', 'People' => 'number', 'Certified' => 'number'], self::ON_TRAINING, fn () => $this->sessions()->leftJoin('consultants as k', 'k.id', '=', 't.trainer_id')
            ->selectRaw('t.title, c.name as client, k.name as trainer, t.status, count(*) as n, count(s.held_at) as held, (select count(*) from enrolments e where e.training_id = t.id) as people, (select count(e.certified_at) from enrolments e where e.training_id = t.id) as certified')->groupBy('t.id', 'c.name', 'k.name')->orderBy('t.title'));
        $this->table('Certificates by course', ['Course' => 'text', 'Certificates' => 'number', 'Average exam score' => 'percent'], self::ON_TRAINING, fn () => $this->learners()->join('courses as r', 'r.id', '=', 'n.course_id')->whereBetween('n.certified_at', $this->times())->selectRaw('r.title, count(*) as n, round(avg(n.exam_score)) as score')->groupBy('r.id', 'r.title')->orderByDesc('n'));
    }

    private function satisfaction(): void
    {
        $rated = fn () => $this->visits()->whereNotNull('v.client_rating');
        $x = $rated()->selectRaw('count(*) as n, round(avg(v.client_rating), 1) as rating, count(*) filter (where v.client_rating <= 2) as low')->first();
        $this->group('Ratings');
        $this->fig('Average rating of visits', 'rating', self::ON_VISIT, fn () => $x->rating);
        $this->fig('Visits rated', 'number', self::ON_VISIT, fn () => (int) $x->n);
        $this->fig('Ratings of 1 or 2', 'number', self::ON_VISIT, fn () => (int) $x->low);
        $this->fig('Average rating of projects', 'rating', self::ON_PROJECT, fn () => ($n = $this->projects()->whereBetween('pr.completed_at', $this->times())->avg('pr.client_rating')) ? round($n, 1) : null);
        $this->group('Complaints');
        $this->fig('Received', 'number', self::ON_COMPLAINT, fn () => $this->complaints('created_at')->count());
        $this->fig('Resolved', 'number', self::ON_COMPLAINT, fn () => $this->complaints('resolved_at')->count());
        $this->fig('Open today', 'number', self::ON_COMPLAINT, fn () => $this->apply(DB::table('complaints as m')->join('clients as c', 'c.id', '=', 'm.client_id'), self::ON_COMPLAINT)->where('m.status', '!=', 'resolved')->count());
        $this->fig('Average days to resolve', 'decimal', self::ON_COMPLAINT, fn () => ($n = $this->complaints('resolved_at')->selectRaw('avg(extract(epoch from m.resolved_at - m.created_at)) / 86400 as n')->value('n')) === null ? null : round($n, 1));
        $this->table('Ratings by client', ['Client' => 'text', 'County' => 'text', 'Visits rated' => 'number', 'Average' => 'rating', 'Lowest' => 'number'], self::ON_VISIT, fn () => $rated()->selectRaw('c.name, c.county, count(*) as n, round(avg(v.client_rating), 1) as rating, min(v.client_rating) as low')->groupBy('c.id', 'c.name', 'c.county')->orderBy('rating')->orderBy('c.name'));
        $this->table('Low ratings and comments', ['Date' => 'date', 'Client' => 'text', 'Visit' => 'text', 'Consultant' => 'text', 'Rating' => 'number', 'Comment' => 'text'], self::ON_VISIT, fn () => $rated()->join('consultants as k', 'k.id', '=', 'v.consultant_id')->where('v.client_rating', '<=', 2)->orderByDesc('v.starts_at')->selectRaw('v.starts_at::date as day, c.name, v.title, k.name as who, v.client_rating, v.client_comment'));
        $this->table('Complaints by kind', ['Kind' => 'label', 'Received' => 'number', 'Still open' => 'number'], self::ON_COMPLAINT, fn () => $this->complaints('created_at')->selectRaw("m.kind, count(*) as n, count(*) filter (where m.status <> 'resolved') as open")->groupBy('m.kind')->orderByDesc('n'));
    }

    // ---- Money -------------------------------------------------------------------------------

    private function financial(): void
    {
        $p = $this->narrowed();
        $s = $p->summary($this->from, $this->to);
        $this->group('Income and profit');
        foreach (['income' => 'Income without VAT', 'vat_received' => 'VAT received', 'delivery' => 'Consultant pay', 'direct_expenses' => 'Spent directly on clients', 'gross_profit' => 'Gross profit'] as $k => $name) {
            $this->fig($name, 'money', self::ON_PROJECT, fn () => $s[$k]);
        }
        foreach (['invoiced' => 'Invoiced without VAT', 'sales' => 'Sales and referral commission', 'payroll' => 'Staff salaries and employer costs', 'overheads' => 'Other running costs', 'net_profit' => 'Net profit'] as $k => $name) {
            $this->fig($name, 'money', [], fn () => $s[$k]);
        }
        $this->group('Cash');
        foreach (['cash_in' => 'Money in', 'cash_out' => 'Money out', 'cash_flow' => 'In less out'] as $k => $name) {
            $this->fig($name, 'money', $k === 'cash_in' ? self::ON_PROJECT : [], fn () => $s[$k]);
        }
        $this->group('Owed today');
        $this->fig('By clients', 'money', self::ON_PROJECT, fn () => $this->owed());
        $this->fig('By clients, past the due date', 'money', self::ON_PROJECT, fn () => $this->owed(true));
        foreach (['payables' => 'To consultants and staff', 'tax_owed' => 'Withholding tax to KRA', 'payroll_owed' => 'Payroll deductions'] as $k => $name) {
            $this->fig($name, 'money', [], fn () => $s[$k]);
        }
        $this->rows('Each month', ['Month' => 'month', 'Income' => 'money', 'Costs' => 'money', 'Profit' => 'money'], array_map(fn ($m) => [$m['month'], $m['income'], $m['costs'], $m['profit']], $p->months($this->from, $this->to)), true);
        $this->rows('Spending', ['For' => 'label', 'Amount' => 'money'], $s['expenses']->map(fn ($x) => [$x['name'], $x['value']])->all(), true);
        $this->table('Unpaid invoices today', ['Invoice' => 'text', 'Client' => 'text', 'Due' => 'date', 'Total' => 'money', 'Still owed' => 'money'], self::ON_PROJECT, fn () => $this->unpaid()->orderBy('i.due_date')->selectRaw('i.code, c.name, i.due_date, i.total, i.total - '.self::PAID.' as owed'), null, true);
        $this->notes[] = $this->f ? 'Income counts when it is received. Company costs, such as salaries, cannot be split, so profit here is before them.' : 'Income counts when it is received. Costs count when they are earned or spent, even if not paid yet.';
    }

    private function services(): void
    {
        $p = $this->narrowed();
        $columns = ['Income' => 'money', 'Consultant pay' => 'money', 'Commission' => 'money', 'Expenses' => 'money', 'Profit' => 'money', 'Margin' => 'percent'];
        $rows = fn ($by) => array_map(fn ($x) => [$x['name'], $x['income'], $x['delivery'], $x['sales'], $x['expenses'], $x['profit'], $x['margin']], $p->breakdown($by, $this->from, $this->to));
        $this->rows('Each service', ['Service' => 'text'] + $columns, $rows('service'), true);
        $this->rows('Each business tier', ['Tier' => 'text'] + $columns, $rows('tier'), true);
        $this->rows('Each client', ['Client' => 'text'] + $columns, $rows('client'), true);
        $this->notes[] = $this->f ? 'Income is money received, without VAT. Salaries and other company costs are left out.' : 'Income is money received, without VAT. Salaries and other costs that belong to no client are shown as not linked.';
    }

    private function tax(): void
    {
        $on = ['consultant' => 'o.consultant_id'];
        $paid = fn () => $this->apply(DB::table('payouts as o'), $on)->where('o.status', 'paid');
        $inside = fn () => $paid()->whereBetween('o.paid_on', $this->days());
        $this->group('Withholding tax');
        $this->fig('Withheld in the period', 'money', $on, fn () => (float) $inside()->sum('o.tax'));
        $this->fig('Paid to KRA in the period', 'money', [], fn () => (float) DB::table('tax_remittances')->whereBetween('paid_on', $this->days())->sum('amount'));
        $this->fig('Not yet paid to KRA today', 'money', $on, fn () => (float) $paid()->whereNull('o.tax_remittance_id')->sum('o.tax'));
        $this->fig('Of this, late', 'money', $on, fn () => (float) $paid()->whereNull('o.tax_remittance_id')->where('o.tax_due_on', '<', today()->toDateString())->sum('o.tax'));
        $this->fig('Payments without a tax certificate', 'number', $on, fn () => $paid()->where('o.tax', '>', 0)->whereNull('o.certificate_no')->count());
        $this->group('Other taxes');
        $this->fig('VAT in money received', 'money', [], fn () => $this->profit->summary($this->from, $this->to)['vat_received']);
        $this->fig('Payroll deductions not yet passed on', 'money', [], fn () => $this->profit->summary($this->from, $this->to)['payroll_owed']);
        $this->table('Tax withheld on each payment', ['Payment' => 'text', 'Paid on' => 'date', 'Consultant' => 'text', 'Before tax' => 'money', 'Tax' => 'money', 'Pay KRA by' => 'date', 'Paid to KRA' => 'date', 'Certificate' => 'text'], $on, fn () => $inside()->join('consultants as k', 'k.id', '=', 'o.consultant_id')->leftJoin('tax_remittances as r', 'r.id', '=', 'o.tax_remittance_id')->orderBy('o.paid_on')->orderBy('o.id')
            ->selectRaw('o.code, o.paid_on, k.name, o.gross, o.tax, o.tax_due_on, r.paid_on as kra, o.certificate_no'), null, true);
        $this->table('Consultants without a valid tax compliance certificate', ['Consultant' => 'text', 'Ran out on' => 'date'], self::ON_CONSULTANT, fn () => $this->apply(DB::table('consultants as k')->where('k.status', 'active')->whereNull('k.deleted_at')->where(fn ($q) => $q->whereNull('k.tax_certificate_expires_on')->orWhere('k.tax_certificate_expires_on', '<', today()->toDateString())), self::ON_CONSULTANT)->orderBy('k.name')->selectRaw('k.name, k.tax_certificate_expires_on'));
        $this->notes[] = 'This report helps you check what is due. It does not file anything with KRA.';
    }

    private function commission(): void
    {
        $sums = "coalesce(sum(e.amount) filter (where e.status <> 'rejected'), 0) as earned, coalesce(sum(e.amount) filter (where e.status = 'earned'), 0) as waiting, coalesce(sum(e.amount) filter (where e.status = 'approved'), 0) as approved, coalesce(sum(e.amount) filter (where e.status = 'paid'), 0) as paid";
        $t = $this->earnings()->selectRaw($sums)->first();
        $this->group('Earned in the period');
        foreach (['earned' => 'Earned', 'waiting' => 'Waiting for approval', 'approved' => 'Approved, not paid', 'paid' => 'Paid'] as $k => $name) {
            $this->fig($name, 'money', self::ON_EARNING, fn () => (float) $t->$k);
        }
        $who = fn () => $this->earnings()->leftJoin('consultants as k', 'k.id', '=', 'e.consultant_id')->leftJoin('users as u', 'u.id', '=', 'e.user_id');
        $this->table('Each person', ['Name' => 'text', 'Earned' => 'money', 'Waiting' => 'money', 'Approved, not paid' => 'money', 'Paid' => 'money'], self::ON_EARNING, fn () => $who()->selectRaw("coalesce(k.name, u.name) as name, $sums")->groupBy('k.id', 'k.name', 'u.id', 'u.name')->orderByDesc('earned'), null, true);
        $this->table('Each kind', ['Kind' => 'label', 'Earned' => 'money', 'Waiting' => 'money', 'Approved, not paid' => 'money', 'Paid' => 'money'], self::ON_EARNING, fn () => $this->earnings()->selectRaw("e.kind, $sums")->groupBy('e.kind')->orderByDesc('earned'), null, true);
        $this->table('Every line', ['Date' => 'date', 'Name' => 'text', 'For' => 'text', 'Client' => 'text', 'Rate' => 'percent', 'Amount' => 'money', 'Status' => 'label'], self::ON_EARNING, fn () => $who()->orderBy('e.earned_on')->orderBy('e.id')->selectRaw('e.earned_on, coalesce(k.name, u.name) as name, e.description, c.name as client, e.rate, e.amount, e.status'));
    }

    // ---- Growth ---------------------------------------------------------------------------------

    private function growth(): void
    {
        $since = $this->days()[0];
        $served = "(exists (select 1 from visits v where v.client_id = c.id and v.status in ('".implode("','", Visit::DONE)."') and v.starts_at between ? and ?) or exists (select 1 from invoices i join payments p on p.invoice_id = i.id where i.client_id = c.id and p.paid_on between ? and ?))";
        $bind = [...array_map(fn ($t) => $t->toDateTimeString(), $this->times()), ...$this->days()];
        $old = fn () => $this->clients()->where('c.client_since', '<', $since);
        $this->group('Clients');
        $this->fig('Businesses on record', 'number', self::ON_CLIENT, fn () => $this->clients(true)->count());
        $this->fig('Clients', 'number', self::ON_CLIENT, fn () => $this->clients()->count());
        $this->fig('Active today', 'number', self::ON_CLIENT, fn () => $this->clients()->where('c.status', 'active')->count());
        $this->fig('New in the period', 'number', self::ON_CLIENT, fn () => $this->clients()->whereBetween('c.client_since', $this->days())->count());
        $this->fig('Came back for another service', 'number', self::ON_CLIENT, fn () => $this->clients()->whereExists(fn ($q) => $q->from('engagements as e')->whereColumn('e.client_id', 'c.id')->whereNull('e.deleted_at')->whereIn('e.status', ['approved', 'converted'])->whereBetween('e.created_at', $this->times())->whereExists(fn ($w) => $w->from('engagements as b')->whereColumn('b.client_id', 'c.id')->whereColumn('b.id', '<', 'e.id')->whereNull('b.deleted_at')->whereIn('b.status', ['approved', 'converted'])))->count());
        $this->fig('No longer clients today', 'number', self::ON_CLIENT, fn () => $this->clients()->whereIn('c.status', ['inactive', 'suspended'])->count());
        $this->fig('Earlier clients served again', 'percent', self::ON_CLIENT, fn () => self::share($old()->whereRaw($served, $bind)->count(), $old()->count()));
        $sums = fn () => $this->clients(true)->selectRaw('count(*) as n')->selectRaw("count(*) filter (where c.status not in ('prospect', 'lead')) as clients, count(*) filter (where c.status = 'active') as active")->selectRaw("count(*) filter (where c.status not in ('prospect', 'lead') and c.client_since between ? and ?) as fresh", $this->days());
        $columns = ['Businesses' => 'number', 'Clients' => 'number', 'Active' => 'number', 'New in the period' => 'number'];
        $this->table('By county', ['County' => 'text'] + $columns, self::ON_CLIENT, fn () => $sums()->selectRaw("coalesce(c.county, 'No county') as county")->groupByRaw("coalesce(c.county, 'No county')")->orderByDesc('n')->orderBy('county'), null, true, 'county');
        $this->table('By tier', ['Tier' => 'text'] + $columns, self::ON_CLIENT, fn () => $sums()->leftJoin('business_tiers as t', 't.id', '=', 'c.tier_id')->selectRaw("coalesce(t.name, 'Not classified') as tier")->groupByRaw("coalesce(t.name, 'Not classified')")->orderBy('tier'), null, true, 'tier');
        $this->table('New clients', ['Client' => 'text', 'County' => 'text', 'Since' => 'date', 'How they found us' => 'label'], self::ON_CLIENT, fn () => $this->clients()->whereBetween('c.client_since', $this->days())->orderBy('c.client_since')->selectRaw('c.name, c.county, c.client_since, c.referral_source'));
        $this->notes[] = 'An earlier client counts as served again when they had a completed visit or made a payment in the period.';
    }

    private function county(): void
    {
        $by = fn (Builder $q, string $what, string $county = "coalesce(c.county, 'No county')") => $q->selectRaw("$county as county, $what as n")->groupByRaw($county)->pluck('n', 'county');
        $sets = ['Businesses' => $by($this->clients(true), 'count(*)'), 'Clients' => $by($this->clients(), 'count(*)'), 'New clients' => $by($this->clients()->whereBetween('c.client_since', $this->days()), 'count(*)'),
            'Planned visits' => $by($this->visits(), 'count(*)'), 'Completed' => $by($this->visits()->whereIn('v.status', Visit::DONE), 'count(*)')];
        $money = $this->user->can('finance.view');
        if ($money) {
            $sets['Received'] = $by($this->payments(), 'sum(p.amount)');
        }
        if (! isset($this->f['tier'])) { // enquiries and consultants have no tier
            if ($this->user->can('leads.view')) {
                $sets['New enquiries'] = $by($this->leads('created_at'), 'count(*)', "coalesce(l.county, 'No county')");
            }
            $sets['Active consultants'] = $by($this->apply(DB::table('consultants as k')->where('k.status', 'active')->whereNull('k.deleted_at'), self::ON_CONSULTANT), 'count(*)', "coalesce(k.county, 'No county')");
        }
        $keys = collect($sets)->flatMap(fn ($s) => $s->keys())->unique()->sortBy([fn ($a, $b) => ($sets['Businesses'][$b] ?? 0) <=> ($sets['Businesses'][$a] ?? 0), fn ($a, $b) => $a <=> $b]);
        $this->rows('Each county', ['County' => 'text'] + collect($sets)->map(fn ($s, $k) => $k === 'Received' ? 'money' : 'number')->all(), $keys->map(fn ($c) => [$c, ...array_map(fn ($s) => (float) ($s[$c] ?? 0), array_values($sets))])->values()->all(), true);
        $this->notes[] = 'Businesses, clients and consultants are counted as they stand today. The rest happened in the period.';
    }

    private function referrals(): void
    {
        $on = ['county' => 'l.county', 'service' => 'l.service_category_id'];
        $all = fn () => $this->apply(DB::table('leads as l')->join('referrers as r', 'r.id', '=', 'l.referrer_id')->whereNull('l.deleted_at'), $on);
        $new = fn () => $all()->whereBetween('l.referred_at', $this->times());
        $rewards = fn (string $on) => $all()->join('referral_rewards as w', 'w.lead_id', '=', 'l.id')->where('w.status', '!=', 'refused')->whereBetween($on, $on === 'w.paid_on' ? $this->days() : $this->times());
        $this->group('Referrals');
        $this->fig('New referrals', 'number', $on, fn () => $new()->count());
        $this->fig('Became clients', 'number', $on, fn () => $all()->where('l.stage', 'won')->whereBetween('l.closed_at', $this->times())->count());
        $this->fig('Rewards approved', 'money', $on, fn () => (float) $rewards('w.decided_at')->sum('w.amount'));
        $this->group('Points');
        $points = fn (array $kinds) => (int) DB::table('loyalty_entries')->whereIn('kind', $kinds)->whereBetween('created_at', $this->times())->sum('points');
        $this->fig('Points given for payments', 'number', [], fn () => $points(['earned']));
        $this->fig('Points used', 'number', [], fn () => -$points(['redeemed']));
        $this->fig('Points held by clients today', 'number', [], fn () => (int) DB::table('loyalty_entries')->sum('points'));
        $who = 'coalesce(r.name, c.name, k.name, u.name)';
        $this->table('Who referred businesses', ['Referrer' => 'text', 'Type' => 'label', 'Referred' => 'number', 'Won so far' => 'number', 'Rewards approved so far' => 'money'], $on, fn () => $new()->leftJoin('clients as c', 'c.id', '=', 'r.client_id')->leftJoin('consultants as k', 'k.id', '=', 'r.consultant_id')->leftJoin('users as u', 'u.id', '=', 'r.user_id')->leftJoin('referral_rewards as w', 'w.lead_id', '=', 'l.id')
            ->selectRaw("$who as name, r.type, count(*) as n, count(*) filter (where l.stage = 'won') as won, coalesce(sum(w.amount) filter (where w.status <> 'refused'), 0) as amount")->groupByRaw("r.id, r.type, $who")->orderByDesc('n')->orderBy('name'), null, true);
        $this->table('Benefits used', ['Benefit' => 'text', 'Times' => 'number', 'Points' => 'number'], [], fn () => DB::table('loyalty_entries as e')->join('loyalty_benefits as b', 'b.id', '=', 'e.loyalty_benefit_id')->where('e.kind', 'redeemed')->whereBetween('e.created_at', $this->times())->selectRaw('b.name, count(*) as n, -sum(e.points) as points')->groupBy('b.id', 'b.name')->orderByDesc('n'));
    }

    private function marketing(): void
    {
        $on = self::ON_CLIENT + ['consultant' => 'a.consultant_id'];
        $ids = $this->apply(DB::table('marketing_accounts as a')->leftJoin('clients as c', 'c.id', '=', 'a.client_id'), $on)->where('a.starts_on', '<=', $this->to->toDateString())->where(fn ($q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>=', $this->from->toDateString()))->pluck('a.id');
        $accounts = MarketingAccount::with('quotas', 'consultant', 'user')->whereKey($ids)->orderBy('name')->get();
        $results = DB::table('marketing_results')->whereIn('marketing_account_id', $ids)->whereBetween('ends_on', $this->days());
        $r = (clone $results)->selectRaw('marketing_account_id as id, '.self::MARKETING)->groupBy('marketing_account_id')->get()->keyBy('id');
        $t = (clone $results)->selectRaw(self::MARKETING)->first();
        $total = ['due' => 0, 'behind' => 0];
        $rows = $accounts->map(function ($a) use ($r, &$total) {
            $d = $this->marketing->delivery($a, $this->from, $this->to);
            $x = $r[$a->id] ?? null;
            $total['due'] += $d->sum('due');
            $total['behind'] += $d->sum('behind');

            return [$a->name, $a->consultant?->name ?? $a->user?->name, $d->sum('due'), $d->sum('due') - $d->sum('behind'), $d->sum('behind'), $x ? (int) $x->reach : null, $x ? (int) $x->leads : null, $x ? (int) $x->bookings : null, $x ? (float) $x->spend : null, $x && $x->spend > 0 ? round($x->income / $x->spend, 1) : null];
        });
        $this->group('Content');
        $this->fig('Promised so far', 'number', $on, fn () => $total['due']);
        $this->fig('Missing', 'number', $on, fn () => $total['behind']);
        $this->fig('Kept', 'percent', $on, fn () => self::share($total['due'] - $total['behind'], $total['due']));
        $this->fig('Waiting for approval today', 'number', $on, fn () => DB::table('content_items')->whereIn('marketing_account_id', $ids)->where('status', 'waiting')->count());
        $this->group('Results');
        foreach (['reach' => 'Reach', 'engagement' => 'Engagement', 'visits' => 'Website visits', 'leads' => 'Enquiries', 'bookings' => 'Bookings', 'sales' => 'Sales', 'reviews' => 'New Google reviews'] as $k => $name) {
            $this->fig($name, 'number', $on, fn () => (int) $t->$k);
        }
        $this->fig('Spent on adverts', 'money', $on, fn () => (float) $t->spend);
        $this->fig('Income for each shilling of adverts', 'decimal', $on, fn () => $t->spend > 0 ? round($t->income / $t->spend, 1) : null);
        $this->rows('Each account', ['Account' => 'text', 'Who does the work' => 'text', 'Promised so far' => 'number', 'Kept' => 'number', 'Missing' => 'number', 'Reach' => 'number', 'Enquiries' => 'number', 'Bookings' => 'number', 'Advert cost' => 'money', 'Income per shilling' => 'decimal'], $rows->all());
        $this->table('Each channel', ['Channel' => 'label', 'Reach' => 'number', 'Engagement' => 'number', 'Enquiries' => 'number', 'Bookings' => 'number', 'Advert cost' => 'money'], $on, fn () => (clone $results)->selectRaw('channel, sum(reach) as reach, sum(engagement) as engagement, sum(leads) as leads, sum(bookings) as bookings, sum(ad_spend) as spend')->groupBy('channel')->orderByDesc('reach'));
        $this->notes[] = 'Results are typed in from each platform and count in the period in which they end.';
    }

    private const MARKETING = 'coalesce(sum(reach), 0) as reach, coalesce(sum(engagement), 0) as engagement, coalesce(sum(website_visits), 0) as visits, coalesce(sum(leads), 0) as leads, coalesce(sum(bookings), 0) as bookings, coalesce(sum(sales), 0) as sales, coalesce(sum(reviews), 0) as reviews, coalesce(sum(ad_spend), 0) as spend, coalesce(sum(ad_income), 0) as income';

    // ---- Records, already narrowed to the filters and the period ----------------------------------

    private function visits(): Builder
    {
        return $this->apply(DB::table('visits as v')->join('clients as c', 'c.id', '=', 'v.client_id'), self::ON_VISIT)->whereNotIn('v.status', self::NOT_WORK)->whereBetween('v.starts_at', $this->times());
    }

    private function payments(): Builder
    {
        return $this->apply(DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')->join('clients as c', 'c.id', '=', 'i.client_id')->leftJoin('projects as pr', 'pr.id', '=', 'i.project_id'), self::ON_PROJECT)->whereBetween('p.paid_on', $this->days());
    }

    private const PAID = '(select coalesce(sum(x.amount), 0) from payments x where x.invoice_id = i.id)';

    private function unpaid(): Builder
    {
        return $this->apply(DB::table('invoices as i')->join('clients as c', 'c.id', '=', 'i.client_id')->leftJoin('projects as pr', 'pr.id', '=', 'i.project_id'), self::ON_PROJECT)->whereNull('i.voided_at')->whereRaw('i.total > '.self::PAID);
    }

    private function owed(bool $late = false): float
    {
        return (float) $this->unpaid()->when($late, fn ($q) => $q->where('i.due_date', '<', today()->toDateString()))->selectRaw('coalesce(sum(i.total - '.self::PAID.'), 0) as n')->value('n');
    }

    private function earnings(): Builder
    {
        return $this->apply(DB::table('earnings as e')->leftJoin('clients as c', 'c.id', '=', 'e.client_id')->leftJoin('projects as pr', 'pr.id', '=', 'e.project_id'), self::ON_EARNING)->whereBetween('e.earned_on', $this->days());
    }

    private function leads(string $on): Builder
    {
        return $this->apply(DB::table('leads as l')->leftJoin('users as u', 'u.id', '=', 'l.assigned_to'), self::ON_LEAD)->whereNull('l.deleted_at')->whereBetween("l.$on", $this->times());
    }

    private function contacts(): Builder
    {
        return $this->apply(DB::table('interactions as n')->leftJoin('users as u', 'u.id', '=', 'n.user_id'), self::ON_CONTACT)->whereBetween('n.created_at', $this->times());
    }

    private function consultations(): Builder
    {
        return $this->apply(DB::table('consultations as o')->leftJoin('users as u', 'u.id', '=', 'o.host_id'), self::ON_CONTACT)->whereBetween('o.scheduled_at', $this->times());
    }

    private function quotes(): Builder
    {
        return $this->apply(DB::table('quotations as q')->leftJoin('clients as c', 'c.id', '=', 'q.client_id')->leftJoin('leads as l', 'l.id', '=', 'q.lead_id')->leftJoin('users as u', 'u.id', '=', 'q.prepared_by'), self::ON_QUOTE)->whereBetween('q.sent_at', $this->times());
    }

    private function clients(bool $prospects = false): Builder
    {
        return $this->apply(DB::table('clients as c')->whereNull('c.deleted_at'), self::ON_CLIENT)->when(! $prospects, fn ($q) => $q->whereNotIn('c.status', Client::PROSPECT));
    }

    private function projects(): Builder
    {
        return $this->apply(DB::table('projects as pr')->join('clients as c', 'c.id', '=', 'pr.client_id')->leftJoin('service_categories as sc', 'sc.id', '=', 'pr.service_category_id')->whereNull('pr.deleted_at'), self::ON_PROJECT);
    }

    private function placements(bool $started = true): Builder
    {
        return $this->apply(DB::table('placements as p')->join('clients as c', 'c.id', '=', 'p.client_id'), self::ON_PLACEMENT)->when($started, fn ($q) => $q->whereBetween('p.started_on', $this->days()));
    }

    private function sessions(): Builder
    {
        return $this->apply(DB::table('training_sessions as s')->join('trainings as t', 't.id', '=', 's.training_id')->leftJoin('clients as c', 'c.id', '=', 't.client_id'), self::ON_TRAINING)->where('t.status', '!=', 'cancelled')->whereBetween('s.starts_at', $this->times());
    }

    private function learners(): Builder
    {
        return $this->apply(DB::table('enrolments as n')->leftJoin('trainings as t', 't.id', '=', 'n.training_id')->leftJoin('clients as c', 'c.id', '=', 't.client_id'), self::ON_TRAINING);
    }

    private function complaints(string $on, bool $filter = true): Builder
    {
        $q = DB::table('complaints as m')->join('clients as c', 'c.id', '=', 'm.client_id')->whereBetween("m.$on", $this->times());

        return $filter ? $this->apply($q, self::ON_COMPLAINT) : $q;
    }

    private function content(): Builder
    {
        return $this->apply(DB::table('content_items as i')->join('marketing_accounts as a', 'a.id', '=', 'i.marketing_account_id')->leftJoin('clients as c', 'c.id', '=', 'a.client_id'), self::ON_CLIENT + ['consultant' => 'a.consultant_id'])->where('i.status', '!=', 'skipped')->whereBetween('i.planned_at', $this->times());
    }

    private function narrowed(): Profit
    {
        return $this->profit->only(collect($this->f)->mapWithKeys(fn ($v, $k) => [self::ON_PROJECT[$k] => $v])->all());
    }

    private static function outcome(): string
    {
        $done = "'".implode("','", Visit::DONE)."'";
        $approved = "'".implode("','", Visit::CLIENT_APPROVED)."'";

        return "count(*) as planned, count(*) filter (where v.status in ($done)) as done, count(*) filter (where v.status not in ($done)) as open, count(*) filter (where v.status in ($approved)) as approved";
    }

    // ---- Putting the report together ---------------------------------------------------------------

    private function apply(Builder $q, array $on): Builder
    {
        foreach (array_intersect_key($this->f, $on) as $k => $v) {
            $q->whereRaw("{$on[$k]} = ?", [$v]);
        }

        return $q;
    }

    private function fits(array $on): bool
    {
        return ! array_diff_key($this->f, $on);
    }

    private function all(): array
    {
        return array_fill_keys(['county', 'consultant', 'client', 'department', 'tier', 'service'], '');
    }

    private function group(string $title): void
    {
        $this->parts[] = ['title' => $title, 'figures' => []];
    }

    private function fig(string $name, string $format, array $on, callable $value, ?string $can = null): void
    {
        if ($can && ! $this->user->can($can)) {
            return;
        }
        if (! $this->fits($on)) {
            $this->left[] = $name;

            return;
        }
        $this->parts[array_key_last($this->parts)]['figures'][] = compact('name', 'format') + ['value' => $value()];
    }

    /** $first names a selected column to move to the front. */
    private function table(string $title, array $columns, array $on, callable $query, ?string $can = null, bool $sum = false, ?string $first = null): void
    {
        if ($can && ! $this->user->can($can)) {
            return;
        }
        if (! $this->fits($on)) {
            $this->left[] = $title;

            return;
        }
        $rows = $query()->get()->map(fn ($r) => array_values($first ? [$first => $r->$first] + (array) $r : (array) $r))->all();
        $this->rows($title, $columns, $rows, $sum);
    }

    private function rows(string $title, array $columns, array $rows, bool $sum = false): void
    {
        $formats = array_values($columns);
        $rows = array_map(fn ($r) => array_map(fn ($v, $i) => $v === null || in_array($formats[$i], ['text', 'label', 'date', 'month'], true) ? $v : (float) $v, $r, array_keys($r)), $rows);
        $total = $sum && count($rows) > 1 ? array_map(fn ($i) => $i === 0 ? 'Total' : (in_array($formats[$i], ['number', 'money'], true) ? round(array_sum(array_column($rows, $i)), 2) : null), array_keys($formats)) : null;
        if (count($rows) > self::MOST) {
            $this->notes[] = "\"$title\" shows the first ".self::MOST.' of '.count($rows).' lines. Choose a shorter period to see them all.';
            $rows = array_slice($rows, 0, self::MOST);
        }
        $this->parts[] = ['title' => $title, 'columns' => array_map(null, array_keys($columns), $formats), 'rows' => $rows, 'total' => $total];
    }

    private static function share(int|float $part, int|float $whole): ?int
    {
        return $whole > 0 ? (int) round(100 * $part / $whole) : null;
    }

    /** @return array{string, string} */
    private function days(): array
    {
        return [$this->from->toDateString(), $this->to->toDateString()];
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function times(): array
    {
        return [$this->from, $this->to->endOfDay()];
    }

    /** The chosen filters in words. */
    private function names(): array
    {
        $tables = ['consultant' => 'consultants', 'client' => 'clients', 'department' => 'departments', 'tier' => 'business_tiers', 'service' => 'service_categories'];

        return collect($this->f)->map(fn ($v, $k) => ['name' => ucfirst($k), 'value' => $k === 'county' ? $v : DB::table($tables[$k])->where('id', $v)->value('name')])->values()->all();
    }
}
