<?php

namespace App\Models;

class Expense extends BaseModel
{
    public const CATEGORIES = ['salaries', 'marketing', 'transport', 'administration', 'rent', 'equipment', 'software', 'training_materials', 'professional_fees', 'bank_charges', 'referral', 'other'];

    protected static ?string $codePrefix = 'EX';

    protected $attributes = ['status' => 'pending'];

    protected $casts = ['amount' => 'float', 'spent_on' => 'date:Y-m-d', 'decided_at' => 'datetime'];

    public function client()
    {
        return $this->belongsTo(Client::class)->withTrashed()->select('id', 'name');
    }

    public function project()
    {
        return $this->belongsTo(Project::class)->withTrashed()->select('id', 'name');
    }

    public function documents()
    {
        return $this->morphMany(Document::class, 'owner')->orderBy('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed()->select('id', 'name');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed()->select('id', 'name');
    }
}
