<?php

namespace App\Http\Controllers;

use App\Models\BusinessTier;
use App\Models\Client;
use App\Models\Consultant;
use App\Support\Kenya;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessController extends Controller
{
    /** How far the national database reaches, county by county. */
    public function coverage()
    {
        $prospect = "status in ('prospect', 'lead')";
        $rows = Client::selectRaw("county, count(*) filter (where $prospect) as prospects, count(*) filter (where not $prospect) as clients, count(*) filter (where status = 'active') as active")
            ->groupBy('county')->get()->keyBy('county');
        $reach = Consultant::where('status', 'active')->get(['id', 'county', 'counties_served'])
            ->flatMap(fn ($c) => array_unique(array_filter([$c->county, ...($c->counties_served ?? [])])))->countBy();
        $counties = collect(Kenya::COUNTIES)->map(fn ($name) => ['name' => $name, 'prospects' => (int) ($rows[$name]->prospects ?? 0),
            'clients' => (int) ($rows[$name]->clients ?? 0), 'consultants' => (int) ($reach[$name] ?? 0)])
            ->map(fn ($c) => $c + ['businesses' => $c['prospects'] + $c['clients']]);
        $tiers = Client::selectRaw('tier_id, count(*) as value')->groupBy('tier_id')->pluck('value', 'tier_id');

        return [
            'totals' => ['businesses' => (int) $rows->sum(fn ($r) => $r->prospects + $r->clients), 'prospects' => (int) $rows->sum('prospects'), 'clients' => (int) $rows->sum('clients'),
                'active' => (int) $rows->sum('active'), 'counties' => $counties->where('businesses', '>', 0)->count(),
                'elsewhere' => (int) $rows->reject(fn ($r) => in_array($r->county, Kenya::COUNTIES, true))->sum(fn ($r) => $r->prospects + $r->clients)],
            'counties' => $counties,
            'tiers' => BusinessTier::orderByDesc('min_score')->get(['id', 'name', 'active'])->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'active' => $t->active, 'value' => (int) ($tiers[$t->id] ?? 0)])
                ->filter(fn ($t) => $t['active'] || $t['value'])->values(),
            'untiered' => (int) ($tiers[''] ?? 0),
        ];
    }

    public function tiers()
    {
        return BusinessTier::orderByDesc('min_score')->get();
    }

    public function saveTier(Request $request, ?int $id = null)
    {
        $row = $id ? BusinessTier::findOrFail($id) : new BusinessTier;
        $row->fill($request->validate(['name' => ['required', 'string', 'max:255', Rule::unique('business_tiers')->ignore($id)], 'description' => 'nullable|string|max:255',
            'min_score' => ['required', 'integer', 'between:0,100', Rule::unique('business_tiers')->ignore($id)], 'active' => 'required|boolean'],
            ['min_score.unique' => 'Another tier already starts at this score.']))->save();

        return $this->tiers();
    }
}