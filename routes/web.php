<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Search engines: every product and category page of the storefront
Route::get('/sitemap.xml', \App\Http\Controllers\SitemapController::class);

// Demo pictures ("/images/...") are files of the storefront: send image links there
Route::get('/images/{path}', fn (string $path) => redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/images/'.$path))
    ->where('path', '[\w-]+(/[\w-]+)*\.(png|jpe?g|webp)');
