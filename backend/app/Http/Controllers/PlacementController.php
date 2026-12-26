<?php

namespace App\Http\Controllers;

use App\Models\Placement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** People hired by clients through the company. */
class PlacementController extends Controller
{
    public function index(Request $request)
    {
        $q = Placement::with('client', 'project', 'consultant')->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->state === 'employed', fn ($q) => $q->where(fn ($w) => $w->whereNull('left_on')->orWhere('left_on', '>', today()->toDateString())))
            ->when($request->state === 'left', fn ($q) => $q->where('left_on', '<=', today()->toDateString()));

        return $this->page($request, $this->search($q, $request->search, ['name', 'job_title', 'code'])->latest('started_on')->latest('id'));
    }

    public function store(Request $request)
    {
        return response()->json(Placement::create($this->input($request) + ['created_by' => $request->user()->id])->load('client', 'project', 'consultant'), 201);
    }

    public function update(Request $request, int $id)
    {
        $p = Placement::findOrFail($id);
        $p->update($this->input($request));

        return $p->load('client', 'project', 'consultant');
    }

    private function input(Request $request): array
    {
        return $request->validate(['client_id' => ['required', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('client_id', $request->integer('client_id'))->whereNull('deleted_at')],
            'consultant_id' => ['nullable', Rule::exists('consultants', 'id')->whereNull('deleted_at')->whereNull('erased_at')],
            'name' => 'required|string|max:255', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255', 'job_title' => 'required|string|max:255',
            'started_on' => 'required|date', 'left_on' => 'nullable|date|after_or_equal:started_on', 'note' => 'nullable|string|max:1000'], ['project_id.exists' => 'Choose a project of this client.']);
    }
}
