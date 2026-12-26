<?php

namespace App\Models;

use App\Models\Concerns\PrivateLink;

/** One person on one course, in a class or by self-study. */
class Enrolment extends BaseModel
{
    use PrivateLink;

    private const PATH = '/t/';

    protected array $auditHidden = ['token', 'token_hash', 'phone', 'email', 'assignment_text', 'assignment_feedback', 'improve'];

    protected $casts = ['assignment_sent_at' => 'datetime', 'exam_passed_at' => 'datetime', 'certified_at' => 'datetime', 'certificate_expires_on' => 'date:Y-m-d'];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed();
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function marks()
    {
        return $this->hasMany(SkillMark::class);
    }

    public function attempts()
    {
        return $this->hasMany(ExamAttempt::class)->orderBy('id');
    }

    public function checks()
    {
        return $this->hasMany(WorkplaceCheck::class)->latest('id');
    }

    public function auditLabel(): string
    {
        return "Learner #{$this->id}";
    }
}
