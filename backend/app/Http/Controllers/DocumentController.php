<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Consultant;
use App\Models\Document;
use App\Services\DocumentStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class DocumentController extends Controller
{
    private const WITH = ['client', 'project', 'consultant', 'latestVersion.uploader'];

    public function index(Request $request)
    {
        $q = Document::visibleTo($request->user())->with(self::WITH)
            ->when($request->category, fn ($q, $v) => $q->where('category', $v))
            ->when($request->client_id, fn ($q, $v) => $q->where('client_id', $v))
            ->when($request->project_id, fn ($q, $v) => $q->where('project_id', $v))
            ->when($request->consultant_id, fn ($q, $v) => $q->where('consultant_id', $v))
            ->when($request->boolean('expiring'), fn ($q) => $q->whereDate('expires_at', '<=', today()->addDays(30)));

        return $this->page($request, $this->search($q, $request->search, ['title'])->latest('id'));
    }

    public function show(Request $request, int $id)
    {
        return $this->find($request, $id)->load([...self::WITH, 'versions.uploader']);
    }

    public function store(Request $request, DocumentStore $store)
    {
        $data = $request->validate($this->meta() + [
            'client_id' => 'nullable|integer', 'project_id' => 'nullable|integer', 'consultant_id' => 'nullable|integer',
            'file' => ['required', ...DocumentStore::fileRules()],
        ]);
        $user = $request->user();
        $links = ['client_id' => null, 'project_id' => null, 'consultant_id' => null, 'owner_type' => null, 'owner_id' => null];

        if (! empty($data['consultant_id'])) {
            abort_unless($user->can('consultants.manage'), 403, 'You cannot add consultant documents.');
            $c = Consultant::findOrFail($data['consultant_id']);
            $links = ['consultant_id' => $c->id, 'owner_type' => 'consultant', 'owner_id' => $c->id] + $links;
        } elseif (! empty($data['project_id'])) {
            $p = $this->projectFor($request, $data['project_id']);
            $links = ['project_id' => $p->id, 'client_id' => $p->client_id, 'owner_type' => 'project', 'owner_id' => $p->id] + $links;
        } elseif (! empty($data['client_id'])) {
            $c = Client::visibleTo($user)->findOrFail($data['client_id']);
            $links = ['client_id' => $c->id, 'owner_type' => 'client', 'owner_id' => $c->id] + $links;
        }

        $doc = $store->transaction(function () use ($data, $links, $user, $request, $store) {
            $doc = Document::create(collect($data)->only('title', 'category', 'expires_at')->all() + $links + ['created_by' => $user->id]);
            $store->addVersion($doc, $request->file('file'));

            return $doc;
        });

        return response()->json($doc->load(self::WITH), 201);
    }

    public function update(Request $request, int $id)
    {
        $doc = $this->find($request, $id);
        $doc->update($request->validate($this->meta()));

        return $this->show($request, $id);
    }

    public function version(Request $request, int $id, DocumentStore $store)
    {
        $doc = $this->find($request, $id);
        if ($doc->owner_type === 'project_deliverable') {
            $this->refuse('Submit new versions of a deliverable from its project.');
        }
        $request->validate(['file' => ['required', ...DocumentStore::fileRules()]]);
        $store->transaction(fn () => $store->addVersion($doc, $request->file('file')));

        return $this->show($request, $id);
    }

    public function download(Request $request, int $id, ?int $version = null)
    {
        $doc = $this->find($request, $id);
        $v = $version ? $doc->versions()->where('version', $version)->firstOrFail() : $doc->versions()->firstOrFail();
        abort_unless(Storage::disk('local')->exists($v->path), 404, 'The stored file is missing.');
        ActivityLog::record('downloaded', $doc, "Document \"{$doc->title}\" v{$v->version} downloaded");

        return Storage::disk('local')->download($v->path, $v->original_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function destroy(Request $request, int $id)
    {
        $doc = $this->find($request, $id);
        if ($doc->owner_type === 'project_deliverable') {
            $this->refuse('Deliverable files are kept as part of the project record.');
        }
        if ($doc->owner_type === 'course') {
            $this->refuse('Remove course material from its course.');
        }
        if ($doc->owner_type === 'visit') {
            $this->refuse('Visit files are kept as part of the visit report.');
        }
        $doc->delete();

        return response()->noContent();
    }

    private function find(Request $request, int $id): Document
    {
        return Document::visibleTo($request->user())->findOrFail($id);
    }

    private function meta(): array
    {
        return ['title' => 'required|string|max:255', 'category' => ['required', Rule::in(config('sak.document_categories'))], 'expires_at' => 'nullable|date'];
    }
}
