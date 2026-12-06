<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Search engines: every product and category page of the storefront
Route::get('/sitemap.xml', \App\Http\Controllers\SitemapController::class);
