<?php

namespace App\Models;

class DocumentVersion extends BaseModel
{
    protected $hidden = ['path'];

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by')->select('id', 'name');
    }
}
