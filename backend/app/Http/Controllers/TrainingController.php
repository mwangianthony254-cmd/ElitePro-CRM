<?php

namespace App\Http\Controllers;

use App\Models\ClientContact;
use App\Models\Consultant;
use App\Models\Course;
use App\Models\Enrolment;
use App\Models\Training;
use App\Models\TrainingLink;
use App\Models\TrainingSession;
use App\Models\Visit;
use App\Models\WorkplaceCheck;
use App\Services\Learning;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Classes: sessions, people, registers, marks and certificates. */
class TrainingController extends Controller
{
    public function __construct(private Learning $learning) {}

    public function index(Request $request)
    {
        $q = Training::visibleTo($request->user())->with('course:id,title,audience', 'client', 'trainer')->withCount('enrolments', 'sessions')
            ->withCount(['sessions as held_count' => fn ($s) => $s->whereNotNull('held_at'), 'enrolments as certified_count' => fn ($e) => $e->whereNotNull('certified_at')])
            ->withMin('sessions as starts_at', 'starts_at')->withMax('sessions as ends_at', 'ends_at')
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))->when($request->audience, fn ($q, $v) => $q->whereHas('course', fn ($c) => $c->where('audience', $v)));

        return $this->page($request, $this->search($q, $request->search, ['title', 'code', 'place'])->orderByRaw("case status when 'planned' then 0 else 1 end")->orderByDesc('starts_at')->orderByDesc('id'));
    }

    public function show(Request $request, int $id)
    {
        $t = $this->find($request, $id)->load(['client', 'trainer', 'course.topics', 'course' => fn ($c) => $c->withCount('questions'), 'course.documents.latestVersion', 'sessions.attendances', 'sessions.visit:id,code,title,status', 'enrolments' => fn ($e) => $e->with('marks', 'attendances', 'attempts', 'checks.contact', 'checks.user')]);
        $manage = $request->user()->can('training.manage');
        $people = $t->enrolments->map(function (Enrolment $e) use ($t, $manage) {
            $e->setRelation('course', $t->course)->setRelation('training', $t);

            return $e->only('id', 'consultant_id', 'name', 'job_title', 'phone', 'email', 'email_status', 'opened_at', 'assignment_text', 'assignment_status', 'assignment_feedback', 'assignment_sent_at', 'exam_score', 'tries_allowed', 'improve', 'certificate_no', 'certified_at', 'erased_at')
                + ['certificate_expires_on' => $e->certificate_expires_on?->toDateString(), 'steps' => $this->learning->steps($e), 'ready' => $this->learning->ready($e), 'tries' => $e->attempts->count(), 'passed' => (bool) $e->exam_passed_at,
                    'marks' => $e->marks->map->only('course_topic_id', 'before', 'after', 'follow_up'), 'before' => Learning::level($e->marks, 'before'), 'after' => Learning::level($e->marks, 'after'), 'follow_up' => Learning::level($e->marks, 'follow_up'),
                    'checks' => $e->checks->map(fn ($c) => $c->only('id', 'applying', 'note', 'created_at') + ['by' => $c->contact?->name ?? $c->user?->name ?? 'Unknown']), 'url' => $manage ? $e->url() : null];
        });
        $out = $t->only('id', 'code', 'title', 'mode', 'place', 'status', 'report', 'recommendations', 'completed_at', 'client_id', 'course_id', 'trainer_id') + ['follow_up_on' => $t->follow_up_on?->toDateString(), 'client' => $t->client?->only('id', 'name'), 'trainer' => $t->trainer?->only('id', 'name'),
            'course' => $t->course->only('id', 'title', 'audience', 'objectives', 'equipment', 'trainer_guide', 'assignment', 'questions_count', 'pass_mark', 'min_attendance', 'links') + ['topics' => $t->course->topics->map->only('id', 'name', 'content', 'standard', 'practical'), 'files' => CourseController::files($t->course)],
            'sessions' => $t->sessions->map(fn ($s) => $s->only('id', 'title', 'starts_at', 'ends_at', 'topic_ids', 'taught_ids', 'notes', 'held_at', 'visit_id') + ['visit' => $s->visit?->only('id', 'title', 'status'), 'attendance' => $s->attendances->pluck('status', 'enrolment_id')]), 'people' => $people];
        if ($manage) {
            $out['links'] = $t->links()->with('contact:id,name,email')->get()->map(fn ($l) => $l->only('id', 'client_contact_id', 'email_status', 'opened_at') + ['name' => $l->contact->name, 'url' => $l->url()]);
            $out['contacts'] = $t->client_id ? ClientContact::where('client_id', $t->client_id)->whereNull('erased_at')->orderByDesc('is_primary')->orderBy('id')->get(['id', 'name', 'email']) : [];
        }

        return $out;
    }

    public function store(Request $request)
    {
        $d = $this->rules($request);
        if (Course::findOrFail($d['course_id'])->status !== 'published') {
            $this->refuse('Publish the course first.', 'course_id');
        }

        return response()->json($this->show($request, Training::create($d + ['created_by' => $request->user()->id])->id), 201);
    }

    public function update(Request $request, int $id)
    {
        $t = $this->planned($request, $id);
        $d = $this->rules($request);
        if ((int) $d['course_id'] !== $t->course_id && $t->enrolments()->exists()) {
            $this->refuse('People are already on this class, so its course cannot change.', 'course_id');
        }
        if (($d['client_id'] ?? null) != $t->client_id && ($t->links()->exists() || $t->sessions()->whereNotNull('visit_id')->exists())) {
            $this->refuse('This class already has an owner\'s page or a visit for its client, so the client cannot change.', 'client_id');
        }
        $t->update($d);

        return $this->show($request, $id);
    }

    private function rules(Request $request): array
    {
        return $request->validate(['course_id' => 'required|exists:courses,id', 'title' => 'required|string|max:200', 'client_id' => ['nullable', Rule::exists('clients', 'id')->whereNull('deleted_at')], 'mode' => 'required|in:on_site,online,blended', 'place' => 'nullable|string|max:255',
            'trainer_id' => ['nullable', Rule::exists('consultants', 'id')->where('status', 'active')]]);
    }

    public function cancel(Request $request, int $id)
    {
        $this->planned($request, $id)->update(['status' => 'cancelled']);

        return $this->show($request, $id);
    }

    // ---- Sessions -------------------------------------------------------------------------

    public function saveSession(Request $request, int $id, ?int $link = null)
    {
        $t = $this->planned($request, $id);
        $s = $link ? $t->sessions()->findOrFail($link) : new TrainingSession(['training_id' => $t->id]);
        if ($s->held_at) {
            $this->refuse('The register for this session is already saved.');
        }
        $d = $request->validate(['title' => 'required|string|max:200', 'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at', 'topic_ids' => 'nullable|array', 'topic_ids.*' => 'integer', 'visit_id' => 'nullable|integer']);
        $d['starts_at'] = Carbon::parse($d['starts_at'])->setTimezone(config('app.timezone'));
        $d['ends_at'] = Carbon::parse($d['ends_at'])->setTimezone(config('app.timezone'));
        if ($d['starts_at']->diffInHours($d['ends_at']) > 14) {
            $this->refuse('A session cannot be longer than 14 hours. Add one for each day.', 'ends_at');
        }
        if ($t->trainer_id && TrainingSession::where('id', '!=', $s->id ?? 0)->where('starts_at', '<', $d['ends_at'])->where('ends_at', '>', $d['starts_at'])->whereHas('training', fn ($q) => $q->where('trainer_id', $t->trainer_id)->where('status', 'planned'))->exists()) {
            $this->refuse('The trainer has another session at this time.', 'starts_at');
        }
        if ($d['visit_id'] ?? null) {
            $v = Visit::where('client_id', $t->client_id)->where('consultant_id', $t->trainer_id)->find($d['visit_id']) ?? $this->refuse('Choose a visit to this client by this trainer.', 'visit_id');
            if (TrainingSession::where('visit_id', $v->id)->where('id', '!=', $s->id ?? 0)->exists()) {
                $this->refuse('Another session already belongs to this visit.', 'visit_id');
            }
        }
        $s->fill(['topic_ids' => $this->learning->topics($t, $d['topic_ids'] ?? [])] + $d)->save();

        return $this->show($request, $id);
    }

    /** Visits this class could belong to, so attendance on site and the trainer's fee stay in one place. */
    public function visits(Request $request, int $id)
    {
        $t = $this->find($request, $id);

        return $t->client_id && $t->trainer_id ? Visit::where(['client_id' => $t->client_id, 'consultant_id' => $t->trainer_id])->whereNotIn('status', ['cancelled', 'missed'])->orderByDesc('starts_at')->limit(50)->get(['id', 'title', 'starts_at', 'ends_at', 'status', 'checked_in_at', 'checked_out_at', 'confirmed_at', 'mode', 'outside_site', 'check_in_distance', 'attendance_recorded_by'])->map->only('id', 'title', 'starts_at', 'ends_at') : [];
    }

    public function removeSession(Request $request, int $id, int $link)
    {
        $s = $this->planned($request, $id)->sessions()->findOrFail($link);
        if ($s->held_at) {
            $this->refuse('This session was held, so it stays on record.');
        }
        $s->delete();

        return $this->show($request, $id);
    }

    public function register(Request $request, int $id, int $link)
    {
        $s = $this->teach($request, $id)->sessions()->findOrFail($link);
        $this->learning->register($s, $request->validate(['taught_ids' => 'nullable|array', 'taught_ids.*' => 'integer', 'notes' => 'nullable|string|max:5000', 'attendance' => 'required|array', 'attendance.*' => 'required|in:present,late,absent']));

        return $this->show($request, $id);
    }

    // ---- People -----------------------------------------------------------------------------

    public function enrol(Request $request, int $id)
    {
        $t = $this->planned($request, $id);
        $d = $request->validate(['people' => 'nullable|array|max:100|required_without:consultant_ids', 'people.*.name' => 'required|string|max:255', 'people.*.job_title' => 'nullable|string|max:255', 'people.*.phone' => 'nullable|string|max:30', 'people.*.email' => 'nullable|email|max:255',
            'consultant_ids' => 'nullable|array', 'consultant_ids.*' => ['integer', 'distinct', Rule::exists('consultants', 'id')->whereNull('erased_at')]]);
        DB::transaction(function () use ($t, $d) {
            $on = $t->enrolments()->whereNotNull('consultant_id')->pluck('consultant_id')->all();
            foreach (Consultant::whereIn('id', array_diff($d['consultant_ids'] ?? [], $on, [$t->trainer_id]))->get() as $c) {
                Enrolment::create(['course_id' => $t->course_id, 'training_id' => $t->id, 'consultant_id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'phone' => $c->phone, 'job_title' => $c->title]);
            }
            foreach ($d['people'] ?? [] as $p) {
                Enrolment::create($p + ['course_id' => $t->course_id, 'training_id' => $t->id]);
            }
        });

        return $this->show($request, $id);
    }

    public function updatePerson(Request $request, int $id, int $link)
    {
        $e = $this->teach($request, $id)->enrolments()->findOrFail($link);
        $manage = $request->user()->can('training.manage');
        $e->update($request->validate(['improve' => 'nullable|string|max:3000'] + ($manage && ! $e->consultant_id ? ['name' => 'sometimes|required|string|max:255', 'job_title' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255'] : [])));

        return $this->show($request, $id);
    }

    public function removePerson(Request $request, int $id, int $link)
    {
        $e = $this->planned($request, $id)->enrolments()->findOrFail($link);
        if ($e->attendances()->exists() || $e->marks()->exists() || $e->attempts()->exists()) {
            $this->refuse('This person already has results on this class, so they stay on record.');
        }
        $e->delete();

        return $this->show($request, $id);
    }

    public function mark(Request $request, int $id)
    {
        $t = $this->teach($request, $id);
        $d = $request->validate(['stage' => ['required', Rule::in(Learning::STAGES)], 'marks' => 'required|array', 'marks.*' => 'array', 'marks.*.*' => 'nullable|integer|between:1,4']);
        $this->learning->mark($t, $d['stage'], $d['marks']);

        return $this->show($request, $id);
    }

    public function check(Request $request, int $id, int $link)
    {
        $e = $this->teach($request, $id)->enrolments()->findOrFail($link);
        WorkplaceCheck::create($request->validate(self::checkRules()) + ['enrolment_id' => $e->id, 'user_id' => $request->user()->id]);

        return $this->show($request, $id);
    }

    public static function checkRules(): array
    {
        return ['applying' => 'required|integer|between:1,5', 'note' => 'nullable|string|max:1000'];
    }

    public function review(Request $request, int $id, int $link)
    {
        $e = $this->teach($request, $id)->enrolments()->findOrFail($link);
        $this->learning->review($e, ...array_values($this->decision($request)));

        return $this->show($request, $id);
    }

    private function decision(Request $request): array
    {
        $d = $request->validate(['decision' => 'required|in:approved,redo', 'feedback' => 'required_if:decision,redo|nullable|string|max:3000']);

        return [$d['decision'], $d['feedback'] ?? null];
    }

    public function retry(Request $request, int $id, int $link)
    {
        $this->allow($this->teach($request, $id)->enrolments()->findOrFail($link));

        return $this->show($request, $id);
    }

    private function allow(Enrolment $e): void
    {
        if ($e->exam_passed_at || $e->attempts()->count() < $e->tries_allowed) {
            $this->refuse('This person has passed, or still has a try left.');
        }
        $e->update(['tries_allowed' => $e->tries_allowed + 1]);
    }

    public function complete(Request $request, int $id)
    {
        $t = $this->teach($request, $id);
        $this->learning->complete($t, $request->validate(['report' => 'required|string|max:10000', 'recommendations' => 'required|string|max:10000', 'follow_up_on' => 'nullable|date|after:today']), $request->user());

        return $this->show($request, $id);
    }

    public function certify(Request $request, int $id)
    {
        $this->learning->certify($this->find($request, $id), $request->user());

        return $this->show($request, $id);
    }

    public function certificate(Request $request, int $link)
    {
        $user = $request->user();
        $e = Enrolment::with('course', 'training.client')->when(! $user->can('projects.view_all'), fn ($q) => $q->where(fn ($w) => $w->where('consultant_id', $user->consultant?->id ?? 0)->orWhereHas('training', fn ($t) => $t->visibleTo($user))))->findOrFail($link);

        return LearnerController::certificateFile($e);
    }

    // ---- Private pages --------------------------------------------------------------------------

    public function mailPerson(Request $request, int $id, int $link)
    {
        $this->learning->mail($this->find($request, $id)->enrolments()->whereNull('erased_at')->findOrFail($link));

        return $this->show($request, $id);
    }

    public function invite(Request $request, int $id)
    {
        $t = $this->find($request, $id);
        $d = $request->validate(['client_contact_id' => ['required', Rule::exists('client_contacts', 'id')->where('client_id', $t->client_id ?? 0)->whereNull('erased_at')], 'email' => 'required|boolean']);
        $link = TrainingLink::firstOrCreate(['training_id' => $t->id, 'client_contact_id' => $d['client_contact_id']], ['email_status' => 'not_emailed']);
        if ($d['email']) {
            $this->learning->mail($link->load('contact'));
        }

        return $this->show($request, $id);
    }

    public function closeLink(Request $request, int $id, int $link)
    {
        $this->find($request, $id)->links()->findOrFail($link)->delete();

        return $this->show($request, $id);
    }

    // ---- Self-study by consultants ----------------------------------------------------------------

    /** Assignments from consultants who study by themselves. */
    public function assignments()
    {
        return Enrolment::with('course:id,title,assignment')->whereNull('training_id')->where(fn ($q) => $q->where('assignment_status', 'submitted')->orWhere(fn ($w) => $w->whereNull('exam_passed_at')->whereRaw('tries_allowed <= (select count(*) from exam_attempts a where a.enrolment_id = enrolments.id)')))
            ->orderBy('assignment_sent_at')->get()->map(fn ($e) => $e->only('id', 'name', 'consultant_id', 'assignment_text', 'assignment_sent_at', 'assignment_status', 'exam_score') + ['course' => $e->course->only('id', 'title', 'assignment'), 'out_of_tries' => $e->exam_score !== null && ! $e->exam_passed_at && $e->attempts()->count() >= $e->tries_allowed]);
    }

    public function reviewAlone(Request $request, int $link)
    {
        $this->learning->review(Enrolment::whereNull('training_id')->findOrFail($link), ...$this->decision($request));

        return $this->assignments();
    }

    public function retryAlone(int $link)
    {
        $this->allow(Enrolment::whereNull('training_id')->findOrFail($link));

        return $this->assignments();
    }

    private function find(Request $request, int $id): Training
    {
        return Training::visibleTo($request->user())->findOrFail($id);
    }

    private function planned(Request $request, int $id): Training
    {
        $t = $this->find($request, $id);
        if ($t->status !== 'planned') {
            $this->refuse('This class is '.$t->status.', so it can no longer be changed.');
        }

        return $t;
    }

    /** The trainer of the class, or someone who manages training. */
    private function teach(Request $request, int $id): Training
    {
        $t = $this->find($request, $id)->load('trainer');
        abort_unless($request->user()->can('training.manage') || $t->trainer?->user_id === $request->user()->id, 403, 'Only the trainer or a training manager can do this.');

        return $t;
    }
}
