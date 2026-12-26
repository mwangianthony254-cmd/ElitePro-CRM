<?php

namespace App\Models;

class ClientUpdate extends BaseModel
{
    protected $attributes = ['status' => 'pending'];

    protected $casts = ['sent_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function contact()
    {
        return $this->belongsTo(ClientContact::class, 'client_contact_id');
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function auditLabel(): string
    {
        return "Client update on project #{$this->project_id}";
    }
}