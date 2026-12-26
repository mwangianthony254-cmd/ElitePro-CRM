<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How well one person does one topic, before, after and at the follow-up. Saved in bulk with one audit entry. */
class SkillMark extends Model
{
    public const STANDARD = 3;

    protected $guarded = [];

    public function latest(): ?int
    {
        return $this->follow_up ?? $this->after;
    }
}
