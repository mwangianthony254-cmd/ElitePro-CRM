<?php

namespace App\Models;

class ExamAttempt extends BaseModel
{
    protected $casts = ['passed' => 'boolean'];

    public function auditLabel(): string
    {
        return "Exam attempt, {$this->score}%,";
    }
}
