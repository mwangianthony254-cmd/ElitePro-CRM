<?php

namespace App\Http\Middleware;

use App\Services\DirectUploads;
use App\Services\DocumentStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Puts files that went straight to storage back into the request, so forms need not know the difference. */
class ReceiveDirectUploads
{
    public function __construct(private DirectUploads $uploads) {}

    public function handle(Request $request, Closure $next)
    {
        if (! $request->request->has('direct')) {
            return $next($request);
        }
        // Read without $request->all(), after which Laravel no longer notices new files.
        $d = Validator::make(['direct' => $request->request->all()['direct']], ['direct' => 'array|max:12', 'direct.*.field' => ['required', 'string', 'regex:/^[a-z_]{1,40}(\[\])?$/'], 'direct.*.ticket' => 'required|string|max:4000'])->validate();
        $request->request->remove('direct');
        $files = $request->files->all();
        $used = [];
        try {
            foreach ($d['direct'] as $x) {
                [$file, $path] = $this->uploads->fetch($x['ticket']);
                $used[$file->getPathname()] = $path;
                if (str_ends_with($x['field'], '[]')) {
                    $files[substr($x['field'], 0, -2)][] = $file;
                } else {
                    $files[$x['field']] = $file;
                }
            }
            $request->files->replace($files);

            return $next($request);
        } finally {
            array_map(fn ($local) => @unlink($local), array_keys($used));
            rescue(fn () => DocumentStore::disk()->delete(array_values($used)));
        }
    }
}
