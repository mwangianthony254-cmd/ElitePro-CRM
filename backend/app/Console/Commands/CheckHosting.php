<?php

namespace App\Console\Commands;

use App\Services\DocumentStore;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class CheckHosting extends Command
{
    protected $signature = 'sak:check';

    protected $description = 'Check the settings of a new installation: database, file storage, addresses and email';

    public function handle(): int
    {
        $good = true;
        $try = function (string $what, Closure $test) use (&$good) {
            try {
                $problem = $test();
            } catch (Throwable $e) {
                $problem = $e->getMessage();
            }
            $good = $good && ! $problem;
            $this->line(($problem ? '<error>PROBLEM</error> ' : '<info>ok</info>      ').$what.($problem ? ": $problem" : ''));
        };
        $address = rtrim((string) config('app.frontend_url'), '/');
        $try('Encryption key', fn () => config('app.key') ? null : 'APP_KEY is empty');
        $try('Debug pages are off', fn () => config('app.debug') ? 'APP_DEBUG must be false' : null);
        $try('Address people open', fn () => str_starts_with($address, 'https://') ? null : 'FRONTEND_URL must start with https://');
        $try('Sign-in cookies', fn () => in_array(Str::after($address, '://'), config('sanctum.stateful'), true) && config('session.secure') ? null : 'SANCTUM_STATEFUL_DOMAINS must hold the address without https://, and SESSION_SECURE_COOKIE must be true');
        $try('Database', fn () => DB::table('roles')->exists() ? null : 'The tables are empty. Run db:seed --class=ReferenceSeeder');
        $try('Private file storage', function () {
            $disk = DocumentStore::disk();
            $disk->put($f = 'incoming/check-'.Str::uuid(), 'private');
            $same = $disk->get($f) === 'private';
            $disk->delete($f);

            return $same && ! $disk->exists($f) ? null : 'A file did not come back as it was stored';
        });
        if (config('sak.files_disk') !== 'local') {
            $try('Large uploads from the browser', function () use ($address) {
                $disk = DocumentStore::disk();
                $f = 'incoming/check-'.Str::uuid();
                $url = $disk->temporaryUploadUrl($f, now()->addMinutes(5), ['ContentType' => 'text/plain'])['url'];
                $ask = Http::withHeaders(['Origin' => $address, 'Access-Control-Request-Method' => 'PUT', 'Access-Control-Request-Headers' => 'content-type'])->send('OPTIONS', $url);
                if (! in_array($ask->header('Access-Control-Allow-Origin'), ['*', $address], true)) {
                    return "The storage must allow PUT requests from $address (its CORS setting)";
                }
                $sent = Http::withBody('large', 'text/plain')->put($url)->successful() && $disk->get($f) === 'large';
                $open = Http::get(Str::before($url, '?'))->successful();
                $disk->delete($f);

                return ! $sent ? 'The storage refused the upload' : ($open ? 'The bucket is public. It must be private' : null);
            });
        }
        $try('Email', fn () => in_array(config('mail.default'), ['log', 'array'], true) ? 'MAIL_MAILER is not set up, so nobody gets password links' : null);

        return $good ? self::SUCCESS : self::FAILURE;
    }
}
