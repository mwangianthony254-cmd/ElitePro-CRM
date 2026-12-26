<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/** One class: a course taught to a group of people. */
class Training extends BaseModel
{
    protected static ?string $codePrefix = 'TR';

    protected $attributes = ['status' => 'planned'];

    protected $casts = ['completed_at' => 'datetime', 'follow_up_on' => 'date:Y-m-d'];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function trainer()
    {
        return $this->belongsTo(Consultant::class, 'trainer_id')->withTrashed()->select('id', 'user_id', 'name');
    }

    public function sessions()
    {
        return $this->hasMany(TrainingSession::class)->orderBy('starts_at')->orderBy('id');
    }

    public function enrolments()
    {
        return $this->hasMany(Enrolment::class)->orderBy('name')->orderBy('id');
    }

    public function links()
    {
        return $this->hasMany(TrainingLink::class)->orderBy('id');
    }

    /** Consultants see the classes they teach. */
    public function scopeVisibleTo(Builder $q, User $user): void
    {
        if (! $user->hasPermission('projects.view_all')) {
            $q->whereHas('trainer', fn ($c) => $c->where('user_id', $user->id));
        }
    }
}
