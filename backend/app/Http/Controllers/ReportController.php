<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\ReportRun;
use App\Services\ReportFile;
use App\Services\Reports;
use App\Support\Kenya;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(private Reports $reports) {}

    /** The reports this person may open, the filters of each, and the latest ones the system announced. */
    public function index(Request $request)
    {
        $mine = collect(Reports::LIST)->filter(fn ($x, $key) => Reports::allowed($request->user(), $key));

        return [
            'reports' => $mine->map(fn ($x, $key) => ['key' => $key, 'title' => $x[0], 'about' => $x[1], 'filters' => $x[3], 'from' => Reports::period($key)[0]->toDateString(), 'to' => Reports::period($key)[1]->toDateString()])->values(),
            'runs' => ReportRun::whereIn('key', $mine->keys())->latest('from_on')->latest('id')->limit(12)->get(['id', 'key', 'from_on', 'to_on'])->map(fn ($r) => $r->toArray() + ['title' => Reports::LIST[$r->key][0]]),
            'options' => ['client' => DB::table('clients')->whereNull('deleted_at')->whereNotIn('status', \App\Models\Client::PROSPECT)->orderBy('name')->get(['id', 'name']), 'consultant' => DB::table('consultants')->whereNull('deleted_at')->whereNull('erased_at')->whereIn('status', ['approved', 'active', 'inactive', 'suspended'])->orderBy('name')->get(['id', 'name'])],
        ];
    }

    public function run(Request $request, int $id)
    {
        $run = ReportRun::findOrFail($id);
        abort_unless(Reports::allowed($request->user(), $run->key), 404);

        return ['id' => $run->id, 'key' => $run->key, 'from_on' => $run->from_on->toDateString(), 'to_on' => $run->to_on->toDateString()];
    }

    public function show(Request $request, string $key)
    {
        return $this->build($request, $key);
    }

    public function pdf(Request $request, string $key)
    {
        $r = $this->build($request, $key);
        $this->log($r, 'PDF');

        return Pdf::loadView('pdf.report', ['r' => $r])->setPaper('a4', 'landscape')->download($this->name($r).'.pdf');
    }

    public function excel(Request $request, string $key)
    {
        $r = $this->build($request, $key);
        $file = ReportFile::excel($r);
        $this->log($r, 'Excel');

        return response($file, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="'.$this->name($r).'.xlsx"', 'Cache-Control' => 'private, no-store']);
    }

    private function build(Request $request, string $key): array
    {
        abort_unless(Reports::allowed($request->user(), $key), 404);
        $d = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
            'county' => ['nullable', Rule::in(Kenya::COUNTIES)], 'client' => 'nullable|integer|exists:clients,id', 'consultant' => 'nullable|integer|exists:consultants,id', 'department' => 'nullable|integer|exists:departments,id', 'tier' => 'nullable|integer|exists:business_tiers,id', 'service' => 'nullable|integer|exists:service_categories,id']);
        [$from, $to] = Reports::period($key);
        $from = isset($d['from']) ? CarbonImmutable::parse($d['from']) : $from;
        $to = isset($d['to']) ? CarbonImmutable::parse($d['to']) : ($key === 'daily' ? $from : $to->max($from));
        if ($to->lt($from)) {
            $this->refuse('The end date must be on or after the start date.', 'to');
        }
        if ($from->diffInYears($to) >= 5) {
            $this->refuse('Choose a period shorter than five years.', 'to');
        }

        return $this->reports->build($key, $from, $to, array_intersect_key($d, array_flip(Reports::LIST[$key][3])), $request->user());
    }

    private function log(array $r, string $as): void
    {
        $only = collect($r['filters'])->map(fn ($f) => ", {$f['name']} {$f['value']}")->join('');
        ActivityLog::record('exported', null, mb_substr("{$r['title']} report for {$r['from']} to {$r['to']}$only downloaded as $as", 0, 255));
    }

    private function name(array $r): string
    {
        return str($r['title'])->slug().'-'.$r['from'].($r['from'] === $r['to'] ? '' : '-to-'.$r['to']);
    }
}
