<?php

namespace App\Services;

use App\Models\BusinessTier;
use App\Models\Client;

/**
 * Suggests a tier from what is known about a business. Staff always make the final choice.
 * Each answer is worth 0 to 4 and the average becomes a score out of 100.
 */
class TierSuggestion
{
    /** Below this many known facts a suggestion would be a guess. */
    private const NEEDED = 3;

    public const ANSWERS = [
        'revenue_range' => ['under_100k' => 0, '100k_500k' => 1, '500k_1m' => 2, '1m_3m' => 3, 'over_3m' => 4],
        'price_level' => ['budget' => 0, 'mid_range' => 2, 'premium' => 3, 'luxury' => 4],
        'investment_range' => ['under_500k' => 0, '500k_2m' => 1, '2m_5m' => 2, '5m_15m' => 3, 'over_15m' => 4],
        'management_structure' => ['owner_only' => 0, 'supervisor' => 1, 'manager' => 3, 'management_team' => 4],
        'maturity' => ['no_procedures' => 0, 'some_procedures' => 1, 'most_procedures' => 3, 'full_procedures' => 4],
    ];

    /** The highest count that still earns 0, 1, 2 and 3 points. */
    private const COUNTS = ['employees' => [2, 5, 12, 25], 'branches' => [1, 1, 2, 4]];

    public function for(Client $c): array
    {
        $points = [];
        foreach (self::ANSWERS as $field => $answers) {
            $points[$field] = $answers[$c->$field] ?? null;
        }
        foreach (self::COUNTS as $field => $limits) {
            $points[$field] = $c->$field === null ? null : count(array_filter($limits, fn ($max) => $c->$field > $max));
        }
        $known = array_filter($points, fn ($p) => $p !== null);
        $score = count($known) >= self::NEEDED ? (int) round(25 * array_sum($known) / count($known)) : null;

        return [
            'score' => $score,
            'tier' => $score === null ? null : BusinessTier::where('active', true)->where('min_score', '<=', $score)->orderByDesc('min_score')->first(['id', 'name']),
            'missing' => array_keys(array_diff_key($points, $known)),
        ];
    }
}