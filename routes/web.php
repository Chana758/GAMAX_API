<?php

use Illuminate\Support\Facades\Route;

// The shop itself is the React app; this address is only the API
Route::get('/', fn () => response()->json([
    'name'       => config('app.name').' API',
    'status'     => 'ok',
    'api'        => url('/api/v1'),
    'storefront' => config('app.frontend_url'),
]));

// Search engines: every product and category page of the storefront
Route::get('/sitemap.xml', \App\Http\Controllers\SitemapController::class);

// Demo pictures ("/images/...") are files of the storefront: send image links there
Route::get('/images/{path}', fn (string $path) => redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/images/'.$path))
    ->where('path', '[\w-]+(/[\w-]+)*\.(png|jpe?g|webp)');
