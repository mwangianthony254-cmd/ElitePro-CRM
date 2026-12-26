<?php

namespace App\Models;

use App\Services\ProjectAlerts;
use Illuminate\Database\Eloquent\Model;

/** Append-only: entries cannot be changed or removed through the application. */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['changes' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed()->select('id', 'name');
    }

    public static function record(string $action, ?Model $subject, string $description, ?array $changes = null): self
    {
        $log = static::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'description' => mb_substr($description, 0, 255),
            'changes' => $changes,
            'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
        ]);
        app(ProjectAlerts::class)->handle($log, $subject);

        return $log;
    }
}
