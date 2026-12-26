<?php

namespace App\Models;

class ProjectComment extends BaseModel
{
    public function user()
    {
        return $this->belongsTo(User::class)->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Comment on project #{$this->project_id}";
    }
}
