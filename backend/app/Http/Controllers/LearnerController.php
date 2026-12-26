<?php

namespace App\Http\Controllers;

use App\Models\Enrolment;
use App\Models\TrainingLink;
use App\Models\WorkplaceCheck;
use App\Services\Learning;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * What a learner sees and does: consultants after signing in, everybody else from a private link.
 * The owner of the business has a link to the same address, which shows the whole class.
 */
class LearnerController extends Controller
{
    /** Links stop working this many days after the class, or the certificate, whichever is later. */
    private const DAYS = 365;

    public function __construct(private Learning $learning) {}

    // ---- Signed in --------------------------------------------------------------------

    public function mine(Request $request)
    {
        $id = $request->user()->consultant?->id ?? 0;

        return Enrolment::with(Learning::with())->where('consultant_id', $id)->latest('id')->get()->map(fn ($e) => ['id' => $e->id, 'title' => $e->course->title, 'required' => $e->course->required, 'class' => (bool) $e->training_id, 'status' => $e->training?->status, 'starts_at' => $e->training?->sessions->first()?->starts_at,
            'steps' => $this->learning->steps($e), 'certified_at' => $e->certified_at, 'valid' => Learning::valid($e), 'expires_on' => $e->certificate_expires_on?->toDateString()]);
    }

    public function showMine(Request $request, int $id)
    {
        return $this->learner($this->own($request, $id));
    }

    public function examMine(Request $request, int $id)
    {
        return $this->exam($request, $this->own($request, $id));
    }

    public function assignmentMine(Request $request, int $id)
    {
        return $this->assignment($request, $this->own($request, $id));
    }

    public function fileMine(Request $request, int $id, int $link)
    {
        return CourseController::download($this->own($request, $id)->course, $link);
    }

    private function own(Request $request, int $id): Enrolment
    {
        return Enrolment::with('course', 'training')->where('consultant_id', $request->user()->consultant?->id ?? 0)->findOrFail($id);
    }

    // ---- From a private link -------------------------------------------------------------

    public function show(string $token)
    {
        $l = $this->find($token);
        if (! $l->opened_at && ! $this->isStaff()) {
            $l::whereKey($l->id)->toBase()->update(['opened_at' => now()]);
        }

        return $l instanceof TrainingLink ? $this->owner($l) : $this->learner($l);
    }

    public function answerExam(Request $request, string $token)
    {
        $e = $this->person($token);
        $this->clientOnly('Learners must take their own exam.');

        return $this->exam($request, $e);
    }

    public function sendAssignment(Request $request, string $token)
    {
        $e = $this->person($token);
        $this->clientOnly('Learners must send in their own work.');

        return $this->assignment($request, $e);
    }

    public function file(string $token, int $id)
    {
        return CourseController::download($this->person($token)->course, $id);
    }

    public function certificate(string $token)
    {
        return self::certificateFile($this->person($token)->load('training.client'));
    }

    public function check(Request $request, string $token, int $id)
    {
        $l = $this->find($token);
        abort_unless($l instanceof TrainingLink, 404);
        $this->clientOnly('Record what you saw yourself on the class page.');
        $d = $request->validate(TrainingController::checkRules());
        $e = $l->training->enrolments()->whereNull('erased_at')->findOrFail($id);
        WorkplaceCheck::create($d + ['enrolment_id' => $e->id, 'client_contact_id' => $l->client_contact_id]);

        return $this->owner($this->find($token));
    }

    private function find(string $token): Enrolment|TrainingLink
    {
        $hash = hash('sha256', $token);
        $l = Enrolment::where('token_hash', $hash)->whereNull('erased_at')->with('course', 'training.sessions')->first() ?? TrainingLink::where('token_hash', $hash)->with('contact', 'training.sessions', 'training.course')->first();
        $end = $l ? collect([$l->created_at, $l->certified_at ?? null, $l->training?->completed_at, $l->training?->sessions->max('ends_at')])->filter()->max() : null;
        abort_if(! $l || ($l instanceof TrainingLink && $l->contact->erased_at) || $end->lt(now()->subDays(self::DAYS)), 404, 'This link is not valid any more. Please contact Salons Assured.');

        return $l;
    }

    private function person(string $token): Enrolment
    {
        $l = $this->find($token);
        abort_unless($l instanceof Enrolment, 404);

        return $l;
    }

    // ---- Shared ----------------------------------------------------------------------------

    private function exam(Request $request, Enrolment $e): array
    {
        $d = $request->validate(['answers' => 'required|array|max:100', 'answers.*' => 'required|integer|min:0'], ['answers.required' => 'Answer every question.']);
        $score = $this->learning->sit($e, $d['answers']);

        return ['score' => $score] + $this->learner($e);
    }

    private function assignment(Request $request, Enrolment $e): array
    {
        $this->learning->hand($e, $request->validate(['text' => 'required|string|min:20|max:10000'], ['text.min' => 'Write at least a few sentences.'])['text']);

        return $this->learner($e);
    }

    public static function certificateFile(Enrolment $e)
    {
        abort_unless($e->certified_at && ! $e->erased_at, 404, 'There is no certificate yet.');

        return Pdf::loadView('pdf.certificate', ['e' => $e])->setPaper('a4', 'landscape')->download("{$e->certificate_no}.pdf");
    }

    /** The trainer's guide, right answers and other people on the class stay out of this. */
    private function learner(Enrolment $e): array
    {
        $e = Enrolment::with([...Learning::with(), 'training.trainer', 'training.client', 'course.questions', 'course.documents.latestVersion'])->findOrFail($e->id);
        $c = $e->course;
        $t = $e->training;
        $left = max(0, $e->tries_allowed - $e->attempts->count());
        $open = $t?->status !== 'cancelled';

        return ['kind' => 'learner', 'name' => $e->name, 'title' => $t?->title ?? $c->title, 'summary' => $c->summary, 'objectives' => $c->objectives, 'equipment' => $c->equipment, 'cancelled' => ! $open, 'business' => $t?->client?->name, 'trainer' => $t?->trainer?->name, 'place' => $t?->place, 'mode' => $t?->mode,
            'sessions' => $t?->sessions->map(fn ($s) => $s->only('id', 'title', 'starts_at', 'ends_at') + ['attendance' => $e->attendances->firstWhere('training_session_id', $s->id)?->status, 'topics' => $c->topics->whereIn('id', $s->taught_ids ?? $s->topic_ids ?? [])->pluck('name')->values()]) ?? [],
            'topics' => $c->topics->map(fn ($x) => $x->only('id', 'name', 'content', 'standard', 'practical') + ['level' => $e->marks->firstWhere('course_topic_id', $x->id)?->latest(), 'before' => $e->marks->firstWhere('course_topic_id', $x->id)?->before]),
            'links' => $c->links ?? [], 'files' => CourseController::files($c), 'steps' => $this->learning->steps($e), 'improve' => $e->improve,
            'exam' => $c->questions->isEmpty() ? null : ['passed' => (bool) $e->exam_passed_at, 'score' => $e->exam_score, 'pass_mark' => $c->pass_mark, 'tries_left' => $left, 'questions' => $open && ! $e->exam_passed_at && $left ? $c->questions->map->only('id', 'question', 'options') : null],
            'assignment' => $c->assignment ? ['text' => $c->assignment, 'mine' => $e->assignment_text, 'status' => $e->assignment_status, 'feedback' => $e->assignment_feedback] : null,
            'certificate' => $e->certified_at ? ['id' => $e->id, 'no' => $e->certificate_no, 'on' => $e->certified_at, 'expires_on' => $e->certificate_expires_on?->toDateString()] : null];
    }

    /** Owners see progress and results, but not phone numbers, exam answers or assignments. */
    private function owner(TrainingLink $l): array
    {
        $t = $l->training->load(['client', 'trainer', 'course.topics', 'course' => fn ($c) => $c->withCount('questions'), 'enrolments' => fn ($e) => $e->whereNull('erased_at')->with('marks', 'attendances', 'checks')]);

        return ['kind' => 'owner', 'name' => $l->contact->name, 'title' => $t->title, 'business' => $t->client?->name, 'trainer' => $t->trainer?->name, 'place' => $t->place, 'status' => $t->status, 'objectives' => $t->course->objectives,
            'recommendations' => $t->status === 'completed' ? $t->recommendations : null, 'sessions' => $t->sessions->map(fn ($s) => $s->only('id', 'title', 'starts_at', 'ends_at') + ['held' => (bool) $s->held_at, 'topics' => $t->course->topics->whereIn('id', $s->taught_ids ?? $s->topic_ids ?? [])->pluck('name')->values()]),
            'people' => $t->enrolments->map(function ($e) use ($t, $l) {
                $e->setRelation('course', $t->course)->setRelation('training', $t);
                $mine = $e->checks->firstWhere('client_contact_id', $l->client_contact_id);

                return $e->only('id', 'name', 'job_title', 'improve') + ['certified' => (bool) $e->certified_at, 'steps' => $this->learning->steps($e), 'before' => Learning::level($e->marks, 'before'), 'after' => Learning::level($e->marks, 'follow_up') ?? Learning::level($e->marks, 'after'), 'check' => $mine?->only('applying', 'note', 'created_at')];
            })];
    }
}
