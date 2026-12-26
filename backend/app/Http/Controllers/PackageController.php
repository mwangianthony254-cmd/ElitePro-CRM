<?php

namespace App\Http\Controllers;

use App\Models\PackageItem;
use App\Models\SupportPackage;
use App\Services\Packages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PackageController extends Controller
{
    private const WITH = ['client', 'project', 'consultant', 'items'];

    public function __construct(private Packages $packages) {}

    public function index(Request $request)
    {
        $q = SupportPackage::with(self::WITH)->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))->when($request->open, fn ($q, $v) => $q->whereKey((int) $v))
            ->when($request->state === 'current', fn ($q) => $q->where('active', true)->whereDate('ends_on', '>=', today()))
            ->when($request->state === 'ended', fn ($q) => $q->where(fn ($w) => $w->where('active', false)->orWhereDate('ends_on', '<', today())));
        $page = $this->page($request, $this->search($q, $request->search, ['name', 'code'])->orderByDesc('active')->orderByDesc('ends_on')->orderByDesc('id'));
        $this->packages->measure($page->getCollection());

        return $page;
    }

    public function store(Request $request)
    {
        [$data, $items] = $this->rules($request);
        $p = DB::transaction(function () use ($data, $items) {
            $p = SupportPackage::create($data);
            $this->saveItems($p, $items);

            return $p;
        });

        return response()->json($this->one($p->id), 201);
    }

    public function update(Request $request, int $id)
    {
        $p = SupportPackage::findOrFail($id);
        [$data, $items] = $this->rules($request);
        if ($data['client_id'] !== $p->client_id) {
            $this->refuse('A package cannot move to another client. Create a new one.', 'client_id');
        }
        DB::transaction(function () use ($p, $data, $items, $request) {
            $p->update($data + $request->validate(['active' => 'sometimes|boolean']));
            $this->saveItems($p, $items);
        });

        return $this->one($id);
    }

    /** The same package for the period straight after this one. */
    public function renew(int $id)
    {
        $p = SupportPackage::with('items')->findOrFail($id);
        $start = $p->ends_on->copy()->addDay();
        // Whole calendar months stay whole calendar months.
        $months = $p->starts_on->day === 1 && $p->ends_on->isLastOfMonth() ? (int) round($p->starts_on->diffInMonths($start)) : 0;
        $end = $months ? $start->copy()->addMonths($months)->subDay() : $start->copy()->addDays((int) $p->starts_on->diffInDays($p->ends_on));
        if (SupportPackage::where('client_id', $p->client_id)->where('name', $p->name)->whereDate('starts_on', $start)->exists()) {
            $this->refuse('The next period has already been created.');
        }
        $new = DB::transaction(function () use ($p, $start, $end) {
            $new = SupportPackage::create($p->only('client_id', 'project_id', 'consultant_id', 'name', 'notes') + ['starts_on' => $start, 'ends_on' => $end]);
            foreach ($p->items as $i) {
                $new->items()->create($i->only('kind', 'quantity'));
            }

            return $new;
        });

        return response()->json($this->one($new->id), 201);
    }

    private function one(int $id): SupportPackage
    {
        return $this->packages->measure(SupportPackage::with(self::WITH)->whereKey($id)->get())->first();
    }

    private function rules(Request $request): array
    {
        $d = $request->validate(['client_id' => ['required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')], 'name' => 'required|string|max:255', 'starts_on' => 'required|date', 'ends_on' => 'required|date|after_or_equal:starts_on',
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('client_id', $request->client_id)->whereNull('deleted_at')], 'consultant_id' => 'nullable|exists:consultants,id', 'notes' => 'nullable|string|max:5000',
            'items' => 'required|array'] + collect(PackageItem::KINDS)->mapWithKeys(fn ($k) => ["items.$k" => 'nullable|integer|between:0,1000'])->all());
        $items = array_filter(array_intersect_key($d['items'], array_flip(PackageItem::KINDS)));
        if (! $items) {
            $this->refuse('Enter how many of at least one item the client bought.', 'items.management_visit');
        }
        if (isset($items['document']) && empty($d['project_id'])) {
            $this->refuse('Choose the project whose deliverables are these documents.', 'project_id');
        }
        $d['client_id'] = (int) $d['client_id'];
        unset($d['items']);

        return [$d, $items];
    }

    private function saveItems(SupportPackage $p, array $items): void
    {
        foreach (PackageItem::KINDS as $kind) {
            $row = $p->items()->where('kind', $kind)->first();
            if (isset($items[$kind])) {
                $row ? $row->update(['quantity' => $items[$kind]]) : $p->items()->create(['kind' => $kind, 'quantity' => $items[$kind]]);
            } elseif ($row) {
                if ($row->visits()->exists()) {
                    $this->refuse('Visits are already counted against this item, so it cannot be removed.', "items.$kind");
                }
                $row->delete();
            }
        }
    }
}
