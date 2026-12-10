<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => 'arena-api',
        'phase' => '00',
        'docs' => '/docs/architecture/ARCHITECTURE-PACK-v1.0.md',
    ]);
});
