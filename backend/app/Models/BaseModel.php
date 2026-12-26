<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;

/**
 * Controllers only ever pass validated input or explicit values, so mass
 * assignment is open here. Never pass $request->all() to a model.
 */
abstract class BaseModel extends Model
{
    use Audited;

    protected $guarded = [];

    /** Prefix for the human-readable code, e.g. CL-0001. Null when unused. */
    protected static ?string $codePrefix = null;

    protected static function booted(): void
    {
        static::created(function (self $model) {
            if (static::$codePrefix && ! $model->getAttribute('code')) {
                $model->code = sprintf('%s-%04d', static::$codePrefix, $model->getKey());
                $model->saveQuietly();
            }
        });
    }
}
