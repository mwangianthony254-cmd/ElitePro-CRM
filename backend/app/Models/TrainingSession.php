<?php

namespace App\Models;

class TrainingSession extends BaseModel
{
    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'held_at' => 'datetime', 'topic_ids' => 'array', 'taught_ids' => 'array'];

    public function training()
    {
        return $this->belongsTo(Training::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function visit()
    {
        return $this->belongsTo(Visit::class);
    }
}
