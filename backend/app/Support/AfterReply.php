<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Work such as sending email that nobody should wait for. It starts only once the change is saved. */
class AfterReply
{
    public static function run(callable $work): void
    {
        DB::afterCommit(function () use ($work) {
            // Some hosts stop the application as soon as it has answered, so there the work is done first.
            if (! config('sak.work_before_reply')) {
                app()->terminating($work);

                return;
            }
            try {
                $work();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
