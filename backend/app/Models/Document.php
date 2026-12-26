<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends BaseModel
{
    use SoftDeletes;

    protected $casts = ['expires_at' => 'date:Y-m-d'];

    public function owner()
    {
        return $this->morphTo();
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->select('id', 'name', 'code');
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->select('id', 'name', 'code');
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->select('id', 'name', 'code');
    }

    public function versions()
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('version');
    }

    public function latestVersion()
    {
        return $this->hasOne(DocumentVersion::class)->ofMany('version', 'max');
    }

    /**
     * Consultants see files of projects they are on, plus their own file.
     * Consultant files (CVs, IDs, contracts) and billing files need extra rights.
     */
    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('projects.view_all')) {
            $own = $user->consultant?->id ?? 0;
            $q->where(fn ($w) => $w
                ->where(fn ($p) => $p->whereNull('consultant_id')->whereHas('project', fn ($x) => $x->visibleTo($user)))
                ->orWhere('consultant_id', $own)
                ->orWhere(fn ($v) => $v->where('owner_type', 'visit')->whereIn('owner_id', Visit::where('consultant_id', $own)->select('id'))));
        } elseif (! $user->hasPermission('consultants.view_sensitive')) {
            $q->where(fn ($w) => $w->whereNull('consultant_id')->when($user->hasPermission('finance.view'), fn ($x) => $x->orWhere('owner_type', 'payout')));
        }
        if (! $user->hasPermission('finance.view')) {
            $q->whereNotIn('category', ['invoice', 'client_contract', 'finance_record']);
        }
    }
}
