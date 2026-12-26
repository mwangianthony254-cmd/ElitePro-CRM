<?php

namespace App\Http\Controllers;

use App\Models\Consultant;
use App\Models\Course;
use App\Models\Document;
use App\Models\Enrolment;
use App\Services\DocumentStore;
use App\Services\Learning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** What is taught, and which consultants have been trained to the company's standards. */
class CourseController extends Controller
{
    public function __construct(private Learning $learning) {}

    public function index(Request $request)
    {
        $q = Course::withCount('topics', 'questions', 'trainings', 'enrolments')->when($request->status, fn ($q, $v) => $q->where('status', $v))->when($request->audience, fn ($q, $v) => $q->where('audience', $v));
        $q->withCount(['enrolments as certified_count' => fn ($e) => $e->whereNotNull('certified_at')]);
        $this->mine($request, $q);

        return $this->page($request, $this->search($q, $request->search, ['title', 'code', 'summary'])->orderBy('title'));
    }

    public function show(Request $request, int $id)
    {
        $c = $this->find($request, $id)->load('topics', 'documents.latestVersion');
        if ($request->user()->can('training.manage')) {
            $c->load('questions');
        }

        return $c->loadCount('questions')->setAttribute('files', self::files($c))->makeHidden('documents');
    }

    public static function files(Course $c)
    {
        return $c->documents->filter->latestVersion->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'name' => $d->latestVersion->original_name, 'size' => $d->latestVersion->size])->values();
    }

    public function store(Request $request)
    {
        return response()->json($this->show($request, $this->save($request, null)->id), 201);
    }

    public function update(Request $request, int $id)
    {
        $this->save($request, Course::findOrFail($id));

        return $this->show($request, $id);
    }

    private function save(Request $request, ?Course $c): Course
    {
        $d = $request->validate(['title' => 'required|string|max:200', 'audience' => ['required', Rule::in(Course::AUDIENCES)], 'summary' => 'nullable|string|max:3000', 'objectives' => 'nullable|string|max:5000', 'equipment' => 'nullable|string|max:5000', 'trainer_guide' => 'nullable|string|max:20000',
            'hours' => 'nullable|numeric|between:0.5,2000', 'pass_mark' => 'required|integer|between:1,100', 'min_attendance' => 'required|integer|between:0,100', 'certificate_months' => 'nullable|integer|between:1,120', 'required' => 'boolean', 'assignment' => 'nullable|string|max:5000',
            'links' => 'nullable|array|max:20', 'links.*.title' => 'required|string|max:200', 'links.*.url' => 'required|url:http,https|max:500',
            'topics' => 'present|array|max:60', 'topics.*.id' => 'nullable|integer', 'topics.*.name' => 'required|string|max:200', 'topics.*.content' => 'nullable|string|max:20000', 'topics.*.standard' => 'nullable|string|max:1000', 'topics.*.practical' => 'boolean',
            'questions' => 'present|array|max:100', 'questions.*.id' => 'nullable|integer', 'questions.*.question' => 'required|string|max:1000', 'questions.*.options' => 'required|array|between:2,6', 'questions.*.options.*' => 'required|string|max:500|distinct:strict', 'questions.*.answer' => 'required|integer|min:0'],
            ['questions.*.options.between' => 'Give each question between 2 and 6 options.', 'links.*.url.url' => 'Each link must start with http:// or https://.']);
        foreach ($d['questions'] as $i => $q) {
            if ($q['answer'] >= count($q['options'])) {
                $this->refuse('Choose the right answer for question '.($i + 1).'.', 'questions');
            }
        }
        if (($d['required'] ?? false) && $d['audience'] !== 'consultants') {
            $this->refuse('Only a course for consultants can be required of every consultant.', 'required');
        }

        return DB::transaction(function () use ($request, $c, $d) {
            $facts = collect($d)->except('topics', 'questions')->all();
            $c = $c ? tap(Course::lockForUpdate()->findOrFail($c->id))->update($facts) : Course::create($facts + ['created_by' => $request->user()->id]);
            $this->sync($c->topics(), $d['topics'], fn ($gone) => DB::table('skill_marks')->whereIn('course_topic_id', $gone)->exists() && $this->refuse('A topic that people were marked on cannot be removed. Rename it, or start a new course.', 'topics'));
            $this->sync($c->questions(), $d['questions']);
            if ($c->status === 'published') {
                $this->complete($c);
            }

            return $c;
        });
    }

    private function sync($relation, array $rows, ?callable $check = null): void
    {
        $old = $relation->get()->keyBy('id');
        $gone = $old->keys()->diff(array_filter(array_column($rows, 'id')));
        if ($gone->isNotEmpty() && $check) {
            $check($gone);
        }
        $old->only($gone->all())->each->delete();
        foreach (array_values($rows) as $i => $row) {
            $data = collect($row)->except('id')->all() + ['position' => $i + 1];
            $known = $old->get($row['id'] ?? 0);
            $known ? $known->update($data) : $relation->create($data);
        }
    }

    public function status(Request $request, int $id)
    {
        $d = $request->validate(['status' => 'required|in:published,retired,draft']);
        DB::transaction(function () use ($id, $d) {
            $c = Course::lockForUpdate()->findOrFail($id);
            if ($d['status'] === 'published') {
                $this->complete($c);
            }
            if ($d['status'] === 'draft' && ($c->trainings()->exists() || $c->enrolments()->exists())) {
                $this->refuse('People have already been on this course. Retire it instead.');
            }
            $c->update($d);
        });

        return $this->show($request, $id);
    }

    /** A course cannot be offered without saying what is taught and how success is seen. */
    private function complete(Course $c): void
    {
        if (! $c->objectives || $c->topics()->doesntExist()) {
            $this->refuse('Add the objectives and at least one topic before publishing.');
        }
        if ($c->required && $c->questions()->doesntExist() && ! $c->assignment) {
            $this->refuse('A required course needs an exam or an assignment, so that consultants can finish it.');
        }
    }

    public function addFile(Request $request, int $id, DocumentStore $store)
    {
        $c = Course::findOrFail($id);
        $d = $request->validate(['title' => 'required|string|max:255', 'file' => ['required', ...DocumentStore::fileRules()]]);
        $store->transaction(fn () => $store->addVersion(Document::create(['title' => $d['title'], 'category' => 'training_material', 'owner_type' => 'course', 'owner_id' => $c->id, 'created_by' => $request->user()->id]), $request->file('file')));

        return $this->show($request, $id);
    }

    public function removeFile(Request $request, int $id, int $link)
    {
        Document::where(['owner_type' => 'course', 'owner_id' => $id])->findOrFail($link)->delete();

        return $this->show($request, $id);
    }

    public function file(Request $request, int $id, int $link)
    {
        return self::download($this->find($request, $id), $link);
    }

    public static function download(Course $c, int $id)
    {
        $v = Document::where(['owner_type' => 'course', 'owner_id' => $c->id])->with('latestVersion')->findOrFail($id)->latestVersion;
        abort_unless($v && Storage::disk('local')->exists($v->path), 404, 'This file is not available.');

        return Storage::disk('local')->download($v->path, $v->original_name, ['Content-Type' => $v->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    // ---- Consultants ------------------------------------------------------------------

    public function consultants(Request $request)
    {
        $required = Course::where('required', true)->where('status', 'published')->orderBy('id')->get(['id', 'title']);
        $people = Consultant::whereIn('status', ['approved', 'active'])->whereNull('erased_at')->orderBy('name')->get(['id', 'name', 'title', 'status', 'county']);
        $all = Enrolment::with('course:id,title')->whereIn('consultant_id', $people->pluck('id'))->orderBy('id')->get()->groupBy('consultant_id');

        return ['required' => $required, 'people' => $people->map(function ($p) use ($required, $all) {
            $mine = $all[$p->id] ?? collect();
            $held = $mine->filter(fn ($e) => Learning::valid($e));

            return $p->only('id', 'name', 'title', 'status', 'county') + ['missing' => $required->whereNotIn('id', $held->pluck('course_id'))->values(),
                'certificates' => $held->map(fn ($e) => ['id' => $e->id, 'course' => $e->course->title, 'expires_on' => $e->certificate_expires_on?->toDateString()])->values(),
                'studying' => $mine->whereNull('certified_at')->map(fn ($e) => ['id' => $e->id, 'course' => $e->course->title, 'url' => request()->user()->can('training.manage') ? $e->url() : null])->values()];
        })];
    }

    public function assign(Request $request)
    {
        $d = $request->validate(['course_id' => 'required|exists:courses,id', 'consultant_ids' => 'required|array|min:1', 'consultant_ids.*' => ['integer', 'distinct', Rule::exists('consultants', 'id')->whereIn('status', ['approved', 'active'])->whereNull('erased_at')]]);

        return ['added' => $this->learning->assign(Course::findOrFail($d['course_id']), Consultant::whereIn('id', $d['consultant_ids'])->get())];
    }

    private function find(Request $request, int $id): Course
    {
        return $this->mine($request, Course::query())->findOrFail($id);
    }

    /** Consultants see the courses they teach. Those they study are under their own learning. */
    private function mine(Request $request, $q)
    {
        return $q->when(! $request->user()->can('projects.view_all'), fn ($q) => $q->whereHas('trainings', fn ($t) => $t->visibleTo($request->user())));
    }
}
