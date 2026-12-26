<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentVersion;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Files live on the private disk under random names and are only served after an access check. */
class DocumentStore
{
    private array $written = [];

    public static function disk(): Filesystem
    {
        return Storage::disk(config('sak.files_disk'));
    }

    public static function download(?DocumentVersion $v): StreamedResponse
    {
        abort_unless($v && self::disk()->exists($v->path), 404, 'This file is not available.');

        return self::disk()->download($v->path, $v->original_name, ['Content-Type' => $v->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function fileRules(): array
    {
        return ['file', 'mimes:'.config('sak.upload_mimes'), 'max:'.config('sak.upload_max_kb')];
    }

    /** Runs the work in a transaction and removes stored files if it fails. */
    public function transaction(Closure $work): mixed
    {
        $this->written = [];
        try {
            return DB::transaction($work);
        } catch (Throwable $e) {
            rescue(fn () => self::disk()->delete($this->written));
            throw $e;
        }
    }

    public function addVersion(Document $document, UploadedFile $file): DocumentVersion
    {
        Document::whereKey($document->id)->lockForUpdate()->first();
        $name = Str::uuid().'.'.$file->extension();
        $path = self::disk()->putFileAs('documents/'.now()->format('Y/m'), $file, $name);
        abort_unless($path, 503, 'The file could not be stored. Please try again.');
        $this->written[] = $path;

        return $document->versions()->create([
            'version' => (int) $document->versions()->max('version') + 1,
            'path' => $path,
            'original_name' => Str::limit(basename($file->getClientOriginalName()), 200, ''),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => auth()->id(),
        ]);
    }
}
