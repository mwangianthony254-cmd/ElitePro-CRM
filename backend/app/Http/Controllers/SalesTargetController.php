<?php

namespace App\Http\Controllers;

use App\Models\SalesTarget;
use App\Services\SalesTargets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesTargetController extends Controller
{
    public function index(Request $request, SalesTargets $targets)
    {
        $year = (int) ($request->validate(['year' => 'nullable|integer|between:2000,2100'])['year'] ?? today()->year);

        return [
            'year' => $year,
            'years' => SalesTarget::distinct()->pluck('year')
                ->merge(DB::table('payments')->selectRaw('distinct extract(year from paid_on)::int as year')->pluck('year'))
                ->push($year, today()->year, today()->year + 1)->unique()->sortDesc()->values(),
            'company' => $targets->company($year),
            'staff' => $targets->staff($year),
        ];
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'year' => 'required|integer|between:2000,2100',
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('active', true)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNotIn('role_id', fn ($r) => $r->select('id')->from('roles')->where('key', 'consultant')))],
            'amount' => 'required|numeric|min:1|max:999999999999',
        ]);

        return SalesTarget::updateOrCreate(['year' => $data['year'], 'user_id' => $data['user_id'] ?? null],
            ['amount' => $data['amount'], 'set_by' => $request->user()->id]);
    }

    public function destroy(SalesTarget $target)
    {
        $target->delete();

        return response()->noContent();
    }
}