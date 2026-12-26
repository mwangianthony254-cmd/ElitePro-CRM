<?php

namespace App\Http\Controllers;

use App\Services\DirectUploads;
use App\Services\Timetable;
use Illuminate\Http\Request;

/** Things that depend on where the application is hosted. */
class HostController extends Controller
{
    public function upload(Request $request, DirectUploads $uploads)
    {
        $d = $request->validate(['name' => 'required|string|max:255', 'type' => ['present', 'nullable', 'string', 'max:150', 'regex:#^[\w.+-]+/[\w.+-]+$#'], 'size' => 'required|integer|min:1|max:'.config('sak.upload_max_kb') * 1024], ['size.max' => 'The file is too large. The limit is '.intdiv(config('sak.upload_max_kb'), 1024).' MB.']);

        return ['upload' => $uploads->ticket($d['name'], $d['type'] ?? 'application/octet-stream')];
    }

    /** Called by the host's own timer where there is no server that can run the Laravel scheduler. */
    public function cron(Request $request, Timetable $timetable)
    {
        $secret = (string) config('sak.cron_secret');
        abort_unless(strlen($secret) >= 16 && hash_equals($secret, (string) $request->bearerToken()), 404);
        set_time_limit(280);

        return ['ran' => $timetable->catchUp()];
    }
}
