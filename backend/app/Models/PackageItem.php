<?php

namespace App\Models;

class PackageItem extends BaseModel
{
    public const KINDS = ['management_visit', 'virtual_meeting', 'coaching', 'training', 'document'];

    public function package()
    {
        return $this->belongsTo(SupportPackage::class, 'support_package_id');
    }

    public function visits()
    {
        return $this->hasMany(Visit::class);
    }

    public function auditLabel(): string
    {
        return 'Package item "'.str_replace('_', ' ', $this->kind).'"';
    }
}
