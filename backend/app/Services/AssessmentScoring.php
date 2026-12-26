<?php

namespace App\Services;

use App\Models\Assessment;

/**
 * Answers run from 1 (not in place) to 5 (fully in place). A score is the
 * weighted share of the maximum, and a gap's urgency is severity x weight.
 */
class AssessmentScoring
{
    public function complete(Assessment $assessment): void
    {
        $responses = $assessment->responses()->get();

        $percent = function ($set) {
            $max = $set->sum(fn ($r) => 4 * $r->weight);

            return $max ? (int) round(100 * $set->sum(fn ($r) => ($r->score - 1) * $r->weight) / $max) : 0;
        };

        $assessment->update([
            'status' => 'completed',
            'completed_at' => now(),
            'scores' => [
                'overall' => $percent($responses),
                'categories' => $responses->groupBy('category')->map($percent)->all(),
            ],
        ]);

        $assessment->improvementPlans()->delete();
        foreach ($responses->where('score', '<=', 3) as $r) {
            $priority = $this->priority($r->score, $r->weight);
            $assessment->improvementPlans()->create([
                'category' => $r->category,
                'area' => $r->area,
                'gap' => $r->note ?: ($r->score === 1 ? 'Not in place: ' : 'Only partly in place: ').$r->prompt,
                'action' => $r->recommendation,
                'priority' => $priority,
                'target_date' => now()->addDays(['high' => 30, 'medium' => 60, 'low' => 90][$priority]),
            ]);
        }
    }

    public function priority(int $score, int $weight): string
    {
        $urgency = (5 - $score) * $weight;

        return $urgency >= 6 ? 'high' : ($urgency >= 4 ? 'medium' : 'low');
    }
}
