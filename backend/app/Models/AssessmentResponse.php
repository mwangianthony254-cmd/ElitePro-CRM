<?php

namespace App\Models;

class AssessmentResponse extends BaseModel
{
    public static function bootAudited(): void
    {
        // Individual answers are covered by the assessment's own audit entries.
    }
}
