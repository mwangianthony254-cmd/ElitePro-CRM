<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class ProjectTask extends BaseModel
{
    use SoftDeletes;

    protected $casts = ['start_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'completed_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assignee_id')->select('id', 'name');
    }
}
