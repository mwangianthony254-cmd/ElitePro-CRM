<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Some hosts refuse large requests. Then the browser puts a file straight into private storage and sends us
 * a sealed ticket for it. The file is fetched and checked exactly like one that came with the form.
 */
class DirectUploads
{
    private const FOLDER = 'incoming';

    /** Null when files are kept on this server, which takes them with the form. */
    public function ticket(string $name, string $type): ?array
    {
        if (config('sak.files_disk') === 'local') {
            return null;
        }
        $path = self::FOLDER.'/'.Str::uuid();
        $to = DocumentStore::disk()->temporaryUploadUrl($path, now()->addMinutes(15), ['ContentType' => $type]);

        return ['url' => $to['url'], 'ticket' => Crypt::encryptString(json_encode(['path' => $path, 'name' => $name, 'user' => auth('web')->id(), 'until' => now()->addHour()->timestamp]))];
    }

    /** @return array{0: UploadedFile, 1: string} the file and where it waits in storage */
    public function fetch(string $ticket): array
    {
        try {
            $t = json_decode(Crypt::decryptString($ticket), true);
        } catch (DecryptException) {
            $t = null;
        }
        $disk = DocumentStore::disk();
        if (! $t || $t['until'] < time() || $t['user'] !== auth('web')->id() || ! $disk->exists($t['path'])) {
            $this->stop('The file did not arrive. Please choose it again.');
        }
        if ($disk->size($t['path']) > config('sak.upload_max_kb') * 1024) {
            $disk->delete($t['path']);
            $this->stop('The file is too large. The limit is '.intdiv(config('sak.upload_max_kb'), 1024).' MB.');
        }
        $local = tempnam(sys_get_temp_dir(), 'sak');
        file_put_contents($local, $disk->readStream($t['path']));

        return [new UploadedFile($local, $t['name'], null, null, true), $t['path']];
    }

    /** Files that were sent but never used, for example because the form was closed. */
    public function clean(): int
    {
        $disk = DocumentStore::disk();
        $old = array_filter($disk->files(self::FOLDER), fn ($f) => $disk->lastModified($f) < now()->subDay()->timestamp);
        $disk->delete($old);

        return count($old);
    }

    private function stop(string $text): never
    {
        throw ValidationException::withMessages(['file' => $text]);
    }
}
