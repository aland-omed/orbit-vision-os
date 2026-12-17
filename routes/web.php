<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// The UI is the React SPA in frontend/. Laravel serves /api/v1, /internal/v1 and /up.
Route::get('/', fn () => response()->json([
    'app' => 'orbit-vision-os',
    'api' => '/api/v1',
    'health' => '/up',
]));
