<?php

namespace App\Models;

class Role extends BaseModel
{
    protected $casts = ['requires_two_factor' => 'boolean'];

    public function permissions()
    {
        return $this->belongsToMany(Permission::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
