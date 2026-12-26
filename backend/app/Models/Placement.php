<?php

namespace App\Models;

/** A person hired by a client through the company. */
class Placement extends BaseModel
{
    protected static ?string $codePrefix = 'PL';

    protected $casts = ['started_on' => 'date:Y-m-d', 'left_on' => 'date:Y-m-d', 'erased_at' => 'datetime'];

    protected array $auditHidden = ['name', 'phone', 'email', 'note'];

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->withTrashed()->select('id', 'name', 'code');
    }

    public function consultant()
    {
        return $this->belongsTo(Consultant::class)->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Placement \"{$this->job_title}\"";
    }
}
