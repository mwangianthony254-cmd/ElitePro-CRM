<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Assessment;
use App\Models\AssessmentQuestion;
use App\Services\AssessmentScoring;
use App\Services\Onboarding;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssessmentController extends Controller
{
    public function index(Request $request)
    {
        $q = Assessment::with('client:id,code,name', 'assessor')
            ->withCount(['responses', 'responses as answered_count' => fn ($r) => $r->whereNotNull('score')])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->search, fn ($q, $v) => $q->where(fn ($w) => $w->where('title', 'ilike', "%$v%")
                ->orWhere('code', 'ilike', "%$v%")->orWhereHas('client', fn ($c) => $c->where('name', 'ilike', "%$v%"))));

        return $this->page($request, $q->latest('id'));
    }

    public function show(Assessment $assessment)
    {
        return $assessment->load('client:id,code,name,category,county', 'assessor', 'responses', 'improvementPlans');
    }

    public function store(Request $request)
    {
        $data = $request->validate(['client_id' => 'required|exists:clients,id', 'title' => 'required|string|max:255']);
        $questions = AssessmentQuestion::where('active', true)->orderBy('position')->orderBy('id')->get();
        if ($questions->isEmpty()) {
            $this->refuse('Add at least one active question in Settings first.');
        }

        return DB::transaction(function () use ($request, $data, $questions) {
            $assessment = Assessment::create($data + ['assessor_id' => $request->user()->id]);
            foreach ($questions as $q) {
                $assessment->responses()->create(['assessment_question_id' => $q->id]
                    + $q->only('category', 'area', 'prompt', 'recommendation', 'weight', 'position'));
            }

            return response()->json($this->show($assessment->refresh()), 201);
        });
    }

    public function update(Request $request, Assessment $assessment)
    {
        $this->mustBeOpen($assessment);
        $data = $request->validate([
            'summary' => 'nullable|string|max:5000',
            'responses' => 'array', 'responses.*.id' => 'required|integer',
            'responses.*.score' => 'nullable|integer|between:1,5', 'responses.*.note' => 'nullable|string|max:1000',
        ]);
        DB::transaction(function () use ($assessment, $data) {
            if (array_key_exists('summary', $data)) {
                $assessment->update(['summary' => $data['summary']]);
            }
            $rows = $assessment->responses()->get()->keyBy('id');
            foreach ($data['responses'] ?? [] as $r) {
                $rows->get($r['id'])?->update(['score' => $r['score'] ?? null, 'note' => $r['note'] ?? null]);
            }
        });

        return $this->show($assessment->fresh());
    }

    public function complete(Assessment $assessment, AssessmentScoring $scoring, Onboarding $onboarding)
    {
        $this->mustBeOpen($assessment);
        $left = $assessment->responses()->whereNull('score')->count();
        if ($left) {
            $this->refuse("Answer the remaining $left question(s) before completing the assessment.");
        }
        DB::transaction(function () use ($assessment, $scoring, $onboarding) {
            $scoring->complete($assessment);
            $onboarding->complete($assessment->client, 'assessment');
        });

        return $this->show($assessment->fresh());
    }

    public function pdf(Assessment $assessment)
    {
        abort_unless($assessment->status === 'completed', 409, 'Complete the assessment first.');
        ActivityLog::record('exported', $assessment, "Assessment report {$assessment->code} downloaded");

        return Pdf::loadView('pdf.assessment', ['a' => $this->show($assessment)])->setPaper('a4')
            ->download("assessment-{$assessment->code}.pdf");
    }

    private function mustBeOpen(Assessment $assessment): void
    {
        if ($assessment->status === 'completed') {
            $this->refuse('This assessment is complete and can no longer be changed.');
        }
    }
}
