<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    protected function search(Builder $q, ?string $term, array $columns): Builder
    {
        $term = trim((string) $term);
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => collect($columns)->each(fn ($c) => $w->orWhere($c, 'ilike', $like)));
        }

        return $q;
    }

    protected function page(Request $request, $query)
    {
        return $query->paginate(min(max((int) $request->integer('per_page', 25), 1), 200))->withQueryString();
    }

    /** Projects outside a person's reach look exactly like ones that do not exist. */
    protected function projectFor(Request $request, int|string $id): Project
    {
        return Project::visibleTo($request->user())->findOrFail($id);
    }

    /** On a client's private page: is a signed-in member of staff looking at it? */
    protected function isStaff(): bool
    {
        return auth('web')->check();
    }

    /** Staff must never answer in the client's name. $instead says where they record what the client told them. */
    protected function clientOnly(string $instead): void
    {
        if ($this->isStaff()) {
            $this->refuse("You are signed in as staff, so you cannot answer for the client here. $instead");
        }
    }

    protected function refuse(string $message, string $field = 'form'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
