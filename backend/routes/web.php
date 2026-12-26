<?php

use Illuminate\Support\Facades\Route;

// In production Laravel serves the built React app; the app handles its own routes.
Route::get('/{any?}', function () {
    $index = public_path('app/index.html');
    abort_unless(is_file($index), 404, 'The frontend has not been built. Run "npm run build" in the frontend folder.');

    return response()->file($index, ['Cache-Control' => 'no-cache']);
})->where('any', '^(?!api|sanctum|app/|up$).*');
