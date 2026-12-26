<?php

namespace App\Services;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs the scheduled commands that became due since the last call. A host's timer can be late, skip a call or
 * call twice, so this looks at what was missed instead of at the current minute. Every command is safe to repeat.
 */
class Timetable
{
    /** @return array<string, string> */
    public function catchUp(): array
    {
        $lock = Cache::lock('timetable', 300);
        if (! $lock->get()) {
            return [];
        }
        $ran = [];
        try {
            app(Kernel::class)->bootstrap();
            Artisan::all(); // reads routes/console.php, which holds the timetable
            foreach (app(Schedule::class)->events() as $event) {
                if (! preg_match('/artisan[\'"]?\s+(\S.*)$/', (string) $event->command, $m)) {
                    continue;
                }
                $due = (new CronExpression($event->expression))->getPreviousRunDate(now(), 0, true, $event->timezone ?: config('app.timezone'))->getTimestamp();
                if ((int) Cache::get("timetable:$m[1]") >= $due) {
                    continue;
                }
                try {
                    Artisan::call($m[1]);
                    $ran[$m[1]] = trim(Artisan::output());
                    Cache::forever("timetable:$m[1]", $due);
                } catch (Throwable $e) {
                    report($e); // tried again at the next call
                    $ran[$m[1]] = 'failed';
                }
            }
        } finally {
            $lock->release();
        }

        return $ran;
    }
}
