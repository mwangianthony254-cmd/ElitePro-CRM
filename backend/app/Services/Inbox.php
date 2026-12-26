<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Puts an audit entry under the bell of the people who should act on it. */
class Inbox
{
    /** People whose role allows the work; the super administrator only when there is nobody else. */
    public function holders(string $permission): Collection
    {
        $all = User::where('active', true)->with('role.permissions')->whereHas('role.permissions', fn ($p) => $p->where('key', $permission))->get();
        $staff = $all->reject(fn ($u) => $u->role->key === 'super_admin');

        return $staff->isNotEmpty() ? $staff : $all;
    }

    /** The active people in one role, or the super administrators when it is empty. */
    public function role(string $key): Collection
    {
        $people = fn ($k) => User::where('active', true)->whereHas('role', fn ($r) => $r->where('key', $k))->get();

        return ($found = $people($key))->isNotEmpty() ? $found : $people('super_admin');
    }

    /** Nobody is told about their own actions. */
    public function tell(iterable $users, ActivityLog $log, ?int $project = null): void
    {
        DB::table('alerts')->insertOrIgnore(collect($users)->filter()->unique('id')->where('id', '!=', auth()->id())
            ->map(fn ($u) => ['user_id' => $u->id, 'project_id' => $project, 'activity_log_id' => $log->id, 'created_at' => $log->created_at])->values()->all());
    }
}
