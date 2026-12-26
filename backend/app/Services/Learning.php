<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Consultant;
use App\Models\Course;
use App\Models\Enrolment;
use App\Models\SkillMark;
use App\Models\Training;
use App\Models\TrainingLink;
use App\Models\TrainingSession;
use App\Models\User;
use App\Notifications\TrainingMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Courses, classes, exams and certificates: what counts as finished, and who may say so. */
class Learning
{
    public const STAGES = ['before', 'after', 'follow_up'];

    public function __construct(private Inbox $inbox, private Onboarding $onboarding) {}

    // ---- Where one person stands ---------------------------------------------------

    public static function with(): array
    {
        return ['course.topics', 'course' => fn ($c) => $c->withCount('questions'), 'training.sessions', 'marks', 'attendances', 'attempts'];
    }

    /** What this person must do for a certificate. Needs the relations in with(). */
    public function steps(Enrolment $e): Collection
    {
        $c = $e->course;
        $steps = [];
        if ($e->training_id) {
            $held = $e->training->sessions->whereNotNull('held_at');
            $came = $e->attendances->whereIn('training_session_id', $held->pluck('id'))->where('status', '!=', 'absent')->count();
            $percent = $held->isEmpty() ? null : (int) round(100 * $came / $held->count());
            $steps[] = ['key' => 'attendance', 'name' => "Attend at least {$c->min_attendance}% of the sessions", 'value' => $percent, 'detail' => $percent === null ? 'No session held yet' : "Came to $came of the {$held->count()} sessions held so far",
                'done' => $held->isNotEmpty() && $held->count() === $e->training->sessions->count() && $percent >= $c->min_attendance];
            if ($c->topics->isNotEmpty()) {
                $good = $e->marks->filter(fn ($m) => $m->latest() >= SkillMark::STANDARD)->count();
                $steps[] = ['key' => 'skills', 'name' => 'Meet the standard in every topic', 'value' => (int) round(100 * $good / $c->topics->count()), 'detail' => "$good of {$c->topics->count()} topics", 'done' => $good >= $c->topics->count()];
            }
        }
        if ($c->questions_count) {
            $steps[] = ['key' => 'exam', 'name' => "Pass the exam with {$c->pass_mark}%", 'value' => $e->exam_score, 'detail' => $e->exam_score === null ? 'Not taken yet' : "Best score {$e->exam_score}%", 'done' => (bool) $e->exam_passed_at];
        }
        if ($c->assignment) {
            $steps[] = ['key' => 'assignment', 'name' => 'Have the assignment approved', 'value' => null, 'detail' => ['submitted' => 'Waiting for feedback', 'approved' => 'Approved', 'redo' => 'To be done again'][$e->assignment_status] ?? 'Not sent yet', 'done' => $e->assignment_status === 'approved'];
        }

        return collect($steps);
    }

    public function ready(Enrolment $e): bool
    {
        $steps = $this->steps($e);

        return $steps->isNotEmpty() && $steps->every('done');
    }

    public static function valid(Enrolment $e): bool
    {
        return $e->certified_at && ! $e->certificate_expires_on?->lt(today());
    }

    /** Average level from 1 to 4 for one stage, or null when nothing was marked. */
    public static function level(Collection $marks, string $stage): ?float
    {
        $all = $marks->pluck($stage)->filter();

        return $all->isEmpty() ? null : round($all->avg(), 1);
    }

    // ---- The class -------------------------------------------------------------------

    /** What was really taught and who came. */
    public function register(TrainingSession $s, array $d): void
    {
        DB::transaction(function () use ($s, $d) {
            $t = $this->open($s->training_id);
            $s->refresh();
            if ($s->starts_at->isFuture()) {
                $this->stop('This session has not started yet.');
            }
            $people = $t->enrolments->pluck('id');
            if ($people->isEmpty()) {
                $this->stop('Add the people on this class first.');
            }
            if ($people->diff(array_keys($d['attendance']))->isNotEmpty()) {
                $this->stop('Mark everyone as present, late or absent.', 'attendance');
            }
            foreach ($people as $id) {
                Attendance::updateOrCreate(['training_session_id' => $s->id, 'enrolment_id' => $id], ['status' => $d['attendance'][$id]]);
            }
            TrainingSession::withoutEvents(fn () => $s->update(['taught_ids' => $this->topics($t, $d['taught_ids'] ?? []), 'notes' => $d['notes'] ?? null, 'held_at' => $s->held_at ?? now()]));
            $absent = collect($d['attendance'])->only($people)->filter(fn ($x) => $x === 'absent')->count();
            ActivityLog::record('registered', $t, "Register saved for \"{$s->title}\" in {$t->title}: ".($people->count() - $absent)." came, $absent absent");
        });
    }

    /** @param array<int, array<int, ?int>> $marks learner => topic => level */
    public function mark(Training $t, string $stage, array $marks): void
    {
        DB::transaction(function () use ($t, $stage, $marks) {
            $t = Training::lockForUpdate()->with('enrolments', 'course.topics')->findOrFail($t->id);
            if ($t->status === 'cancelled' || ($t->status === 'completed' && $stage !== 'follow_up')) {
                $this->stop('This class is closed, so only a follow-up can still be marked.');
            }
            if ($t->status !== 'completed' && $stage === 'follow_up') {
                $this->stop('The follow-up comes after the class is completed.');
            }
            $people = $t->enrolments->keyBy('id');
            $topics = $t->course->topics->pluck('id')->flip();
            foreach ($marks as $who => $levels) {
                foreach ($levels as $topic => $level) {
                    if (! isset($people[$who], $topics[$topic])) {
                        $this->stop('One of these people or topics is not part of this class.', 'marks');
                    }
                    SkillMark::updateOrCreate(['enrolment_id' => $who, 'course_topic_id' => $topic], [$stage => $level]);
                }
            }
            ActivityLog::record('marked', $t, 'Skills marked '.['before' => 'before', 'after' => 'after', 'follow_up' => 'at the follow-up of'][$stage]." {$t->title}");
        });
    }

    public function complete(Training $t, array $d, User $by): void
    {
        DB::transaction(function () use ($t, $d, $by) {
            $t = $this->open($t->id);
            $t->load('course.topics', 'enrolments.marks');
            if ($t->enrolments->isEmpty() || $t->sessions()->whereNull('held_at')->exists() || $t->sessions()->doesntExist()) {
                $this->stop('Save the register of every session first.');
            }
            $topics = $t->course->topics->count();
            if ($topics && $t->enrolments->contains(fn ($e) => $e->marks->whereNotNull('after')->count() < $topics)) {
                $this->stop('Mark every person on every topic after the training first. It must show whether they reached the standard.');
            }
            $t->update($d + ['status' => 'completed', 'completed_at' => now(), 'completed_by' => $by->id]);
            $this->inbox->tell($this->inbox->holders('training.manage'), ActivityLog::record('completed', $t, "Training \"{$t->title}\" is completed. Check the report and issue certificates"));
        });
    }

    /** Certificates for everyone in the class who has met every requirement. */
    public function certify(Training $t, User $by): int
    {
        return DB::transaction(function () use ($t, $by) {
            $t = Training::lockForUpdate()->findOrFail($t->id);
            if ($t->status !== 'completed') {
                $this->stop('Certificates come after the class is completed.');
            }
            $given = 0;
            foreach (Enrolment::with(self::with())->where('training_id', $t->id)->whereNull('certified_at')->whereNull('erased_at')->get() as $e) {
                if ($this->ready($e)) {
                    $this->issue($e, $by->id);
                    $given++;
                }
            }
            if (! $given) {
                $this->stop('Nobody else has met every requirement yet.');
            }

            return $given;
        });
    }

    private function issue(Enrolment $e, ?int $by): void
    {
        $months = $e->course->certificate_months;
        $e->update(['certificate_no' => sprintf('SA-%d-%05d', now()->year, $e->id), 'certified_at' => now(), 'certified_by' => $by, 'certificate_expires_on' => $months ? today()->addMonthsNoOverflow($months) : null]);
        if ($e->consultant_id && $e->consultant()->first()?->status !== 'rejected') {
            $this->standards($e->consultant()->first());
        }
    }

    // ---- What a learner does -----------------------------------------------------------

    /** @param array<int, int> $answers question => option */
    public function sit(Enrolment $e, array $answers): int
    {
        return DB::transaction(function () use ($e, $answers) {
            $e = Enrolment::lockForUpdate()->with('course.questions', 'attempts', 'training')->findOrFail($e->id);
            $questions = $e->course->questions;
            $this->studying($e);
            if ($questions->isEmpty()) {
                $this->stop('This course has no exam.');
            }
            if ($e->exam_passed_at) {
                $this->stop('You have already passed this exam.');
            }
            if ($e->attempts->count() >= $e->tries_allowed) {
                $this->stop('You have used every try. Ask your trainer to allow another one.');
            }
            if ($questions->pluck('id')->diff(array_keys($answers))->isNotEmpty()) {
                $this->stop('Answer every question.');
            }
            $right = $questions->filter(fn ($q) => (int) $answers[$q->id] === $q->answer)->count();
            $score = (int) floor(100 * $right / $questions->count()); // rounding up could turn a fail into a pass
            $passed = $score >= $e->course->pass_mark;
            $e->attempts()->create(compact('score', 'passed'));
            $e->update(['exam_score' => max($score, $e->exam_score ?? 0), 'exam_passed_at' => $passed ? now() : null]);
            $this->settle($e);

            return $score;
        });
    }

    public function hand(Enrolment $e, string $text): void
    {
        DB::transaction(function () use ($e, $text) {
            $e = Enrolment::lockForUpdate()->with('course', 'training.trainer')->findOrFail($e->id);
            $this->studying($e);
            if (! $e->course->assignment) {
                $this->stop('This course has no assignment.');
            }
            if ($e->assignment_status === 'approved') {
                $this->stop('Your assignment has already been approved.');
            }
            $e->update(['assignment_text' => $text, 'assignment_sent_at' => now(), 'assignment_status' => 'submitted']);
            $trainer = $e->training?->trainer?->user_id ? User::where('active', true)->whereKey($e->training->trainer->user_id)->get() : collect();
            $about = $e->training ?? $e->course;
            $this->inbox->tell($trainer->isNotEmpty() ? $trainer : $this->inbox->holders('training.manage'), ActivityLog::record('submitted', $about, "An assignment was sent in for \"{$about->title}\""));
        });
    }

    public function review(Enrolment $e, string $decision, ?string $feedback): void
    {
        DB::transaction(function () use ($e, $decision, $feedback) {
            $e = Enrolment::lockForUpdate()->with('course')->findOrFail($e->id);
            if ($e->assignment_status !== 'submitted') {
                $this->stop('There is no assignment waiting for feedback.');
            }
            $e->update(['assignment_status' => $decision, 'assignment_feedback' => $feedback]);
            $this->settle($e);
            $this->tellConsultant($e, $decision === 'approved' ? 'Your assignment was approved' : 'Your assignment needs more work');
        });
    }

    /** Self-study has no class to complete, so the certificate comes by itself. */
    private function settle(Enrolment $e): void
    {
        $e = Enrolment::with(self::with())->findOrFail($e->id);
        if (! $e->training_id && ! $e->certified_at && $this->ready($e)) {
            $this->issue($e, null);
        }
    }

    private function studying(Enrolment $e): void
    {
        if ($e->erased_at || $e->training?->status === 'cancelled') {
            $this->stop('This training is no longer running.');
        }
    }

    // ---- Consultants --------------------------------------------------------------------

    /** Courses every consultant must hold, which this one does not. */
    public function missing(Consultant $c): Collection
    {
        $held = Enrolment::where('consultant_id', $c->id)->whereNotNull('certified_at')->where(fn ($q) => $q->whereNull('certificate_expires_on')->orWhere('certificate_expires_on', '>=', today()->toDateString()))->pluck('course_id');

        return Course::where('required', true)->where('status', 'published')->whereNotIn('id', $held)->orderBy('id')->get(['id', 'title']);
    }

    /** Puts consultants on a course to study by themselves. People already on it, or already certified, are left alone. */
    public function assign(Course $course, Collection $consultants): int
    {
        if ($course->status !== 'published') {
            $this->stop('Publish the course first.');
        }
        if (! $course->questions()->exists() && ! $course->assignment) {
            $this->stop('Self-study needs an exam or an assignment, so that the system can tell when it is finished.');
        }

        return DB::transaction(function () use ($course, $consultants) {
            $added = 0;
            foreach ($consultants as $c) {
                // Certificates that run out within two months may be renewed early.
                $has = Enrolment::where(['course_id' => $course->id, 'consultant_id' => $c->id])->whereNull('training_id')->where(fn ($q) => $q->whereNull('certified_at')->orWhereNull('certificate_expires_on')->orWhere('certificate_expires_on', '>', today()->addMonths(2)->toDateString()))->exists();
                if ($has) {
                    continue;
                }
                $e = Enrolment::create(['course_id' => $course->id, 'consultant_id' => $c->id, 'name' => $c->name, 'email' => $c->email, 'phone' => $c->phone, 'job_title' => $c->title]);
                $this->tellConsultant($e, "You have a new course: {$course->title}");
                $added++;
            }

            return $added;
        });
    }

    private function tellConsultant(Enrolment $e, string $text): void
    {
        $user = $e->consultant_id ? User::where('active', true)->whereHas('consultant', fn ($c) => $c->whereKey($e->consultant_id))->get() : collect();
        if ($user->isNotEmpty()) {
            $this->inbox->tell($user, ActivityLog::record('told', $e, $text));
        }
    }

    /** The onboarding step "standards training" is done once every required course is. */
    private function standards(Consultant $c): void
    {
        $before = $c->onboardingSteps()->where('position', '<', fn ($q) => $q->from('onboarding_steps')->select('position')->where(['subject_type' => 'consultant', 'subject_id' => $c->id, 'key' => 'orientation'])->limit(1))->whereNull('completed_at')->exists();
        if (! $before && $this->missing($c)->isEmpty()) {
            $this->onboarding->complete($c, 'orientation', 'Every required course passed');
        }
    }

    // ---- Links and reminders ---------------------------------------------------------------

    /** Sends after the person has their answer, so a slow mail server delays nobody. */
    public function mail(Enrolment|TrainingLink $link): void
    {
        $to = $link instanceof TrainingLink ? $link->contact->email : $link->email;
        if (! $to) {
            $this->stop('There is no email address. Copy the link and send it another way.');
        }
        $class = $link::class;
        $save = fn (string $status) => $class::whereKey($link->id)->toBase()->update(['email_status' => $status]);
        $save('pending');
        DB::afterCommit(fn () => app()->terminating(function () use ($link, $to, $save) {
            try {
                $link->load($link instanceof TrainingLink ? ['contact', 'training.sessions'] : ['course', 'training.sessions']);
                Notification::route('mail', $to)->notifyNow(new TrainingMail($link));
                $save(ProjectAlerts::emailReady() ? 'sent' : 'logged');
            } catch (Throwable $x) {
                report($x);
                $save('failed');
            }
        }));
    }

    /** Once each: registers not saved, follow-ups due and certificates about to run out. */
    public function remind(): int
    {
        $sent = 0;
        $tell = function ($about, string $action, Collection $who, string $text, $since) use (&$sent) {
            if (! ActivityLog::where('subject_type', $about->getMorphClass())->where('subject_id', $about->id)->where('action', $action)->where('created_at', '>=', $since)->exists()) {
                $this->inbox->tell($who, ActivityLog::record($action, $about, $text));
                $sent++;
            }
        };
        $trainer = fn (Training $t) => $t->trainer?->user_id ? User::where('active', true)->whereKey($t->trainer->user_id)->get() : collect();
        $team = $this->inbox->holders('training.manage');
        foreach (TrainingSession::with('training.trainer')->whereNull('held_at')->where('ends_at', '<', now()->subDay())->whereHas('training', fn ($t) => $t->where('status', 'planned'))->orderBy('ends_at')->get()->unique('training_id') as $s) {
            $tell($s->training, 'register_due', $trainer($s->training)->merge($team), "The register for \"{$s->title}\" in {$s->training->title} has not been saved", $s->ends_at);
        }
        foreach (Training::with('trainer')->where('status', 'completed')->where('follow_up_on', '<=', today()->toDateString())->whereDoesntHave('enrolments.marks', fn ($m) => $m->whereNotNull('follow_up'))->get() as $t) {
            $tell($t, 'follow_up_due', $trainer($t)->merge($team), "The follow-up for \"{$t->title}\" is due", $t->follow_up_on);
        }
        foreach (Enrolment::with('course')->whereNotNull('consultant_id')->whereNull('erased_at')->whereBetween('certificate_expires_on', [today()->toDateString(), today()->addDays(30)->toDateString()])->get() as $e) {
            $tell($e, 'certificate_ending', $team->merge(User::where('active', true)->whereHas('consultant', fn ($c) => $c->whereKey($e->consultant_id))->get()), "{$e->name}'s certificate for \"{$e->course->title}\" runs out on {$e->certificate_expires_on->format('j F')}", $e->certified_at);
        }

        return $sent;
    }

    private function open(int $id): Training
    {
        $t = Training::lockForUpdate()->with('enrolments')->findOrFail($id);
        if ($t->status !== 'planned') {
            $this->stop('This class is '.$t->status.', so it can no longer be changed.');
        }

        return $t;
    }

    public function topics(Training $t, array $ids): array
    {
        return DB::table('course_topics')->where('course_id', $t->course_id)->whereIn('id', $ids)->orderBy('position')->pluck('id')->all();
    }

    private function stop(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
