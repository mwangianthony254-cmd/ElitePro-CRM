<?php

namespace App\Models;

class SupportPackage extends BaseModel
{
    protected static ?string $codePrefix = 'PK';

    protected $attributes = ['active' => true];

    protected $casts = ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'active' => 'boolean', 'behind_alerted_on' => 'date:Y-m-d'];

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

    public function items()
    {
        return $this->hasMany(PackageItem::class)->orderBy('id');
    }
}
