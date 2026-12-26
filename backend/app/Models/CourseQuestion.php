<?php

namespace App\Models;

class CourseQuestion extends BaseModel
{
    protected array $auditHidden = ['answer'];

    protected $casts = ['options' => 'array'];

    public function auditLabel(): string
    {
        return "Exam question #{$this->id}";
    }
}
