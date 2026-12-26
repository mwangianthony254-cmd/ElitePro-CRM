<?php

namespace App\Models;

class Course extends BaseModel
{
    public const AUDIENCES = ['consultants', 'technical', 'contractors', 'managers', 'owners'];

    protected static ?string $codePrefix = 'CR';

    protected $attributes = ['status' => 'draft', 'required' => false, 'pass_mark' => 70, 'min_attendance' => 80];

    protected $casts = ['links' => 'array', 'required' => 'boolean', 'hours' => 'float'];

    public function topics()
    {
        return $this->hasMany(CourseTopic::class)->orderBy('position')->orderBy('id');
    }

    public function questions()
    {
        return $this->hasMany(CourseQuestion::class)->orderBy('position')->orderBy('id');
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
    }

    public function trainings()
    {
        return $this->hasMany(Training::class);
    }

    public function enrolments()
    {
        return $this->hasMany(Enrolment::class);
    }
}
