<?php

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BannerController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\KhqrController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\TelegramController;
use App\Http\Controllers\Api\V1\FavoriteController;
use Illuminate\Support\Facades\Route;

/*
|-------------------------------
| Public Routes (no token)
|-------------------------------
*/
Route::get('categories',                 [CategoryController::class, 'index']);
Route::get('categories/{category:slug}', [CategoryController::class, 'show']);
Route::get('products',                   [ProductController::class, 'index']);
Route::get('brands',                     [ProductController::class, 'brands']);
Route::get('products/{product:slug}',    [ProductController::class, 'show']);
Route::get('settings',                   [SettingsController::class, 'show']); // delivery fees, payment methods
Route::get('banners',                    [BannerController::class, 'index']);  // home page slides shown now
Route::post('contact',                   [ContactController::class, 'store'])->middleware('throttle:5,60'); // Contact page form
Route::post('telegram/webhook/{secret}', [TelegramController::class, 'webhook']); // Telegram calls this (webhook mode)

/*
|-----------------------------------------
| Auth routes (Customer) — /api/v1/auth/*
|-----------------------------------------
*/
Route::prefix('auth')->group(function () {

    // Guest-only. throttle: max 10 attempts per minute per IP (slows down password guessing)
    Route::middleware(['guest.only', 'throttle:10,1'])->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword']); // emails a link
        Route::post('/reset-password', [AuthController::class, 'resetPassword']);   // token from that link
    });

    // Requires Bearer token
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

/*
|-----------------------------------------------------------
| Customer account — login required (Bearer token)
|-----------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('addresses', AddressController::class)->except('show');

    Route::get('orders',                        [OrderController::class, 'index']);
    Route::post('orders/quote',                 [OrderController::class, 'quote'])->middleware('throttle:60,1');
    Route::post('orders',                       [OrderController::class, 'store'])->middleware('throttle:10,1');
    Route::get('orders/{order:number}',         [OrderController::class, 'show']);
    Route::post('orders/{order:number}/cancel', [OrderController::class, 'cancel'])->middleware('throttle:10,1');
    Route::post('orders/{order:number}/payment', [OrderController::class, 'reportPayment'])->middleware('throttle:10,1'); // "I've paid" (KHQR)
    Route::post('orders/{order:number}/khqr',       [KhqrController::class, 'store'])->middleware('throttle:20,1');  // Bakong QR for this order
    Route::post('orders/{order:number}/khqr/check', [KhqrController::class, 'check'])->middleware('throttle:40,1');  // paid yet? (asked every few seconds)

    // Notifications (the bell) and the Telegram bot link
    Route::get('notifications',               [NotificationController::class, 'index']);
    Route::get('notifications/unread-count',  [NotificationController::class, 'unreadCount']);
    Route::post('notifications/read-all',     [NotificationController::class, 'markAllRead']);
    Route::post('notifications/{id}/read',    [NotificationController::class, 'markRead']);
    Route::get('telegram',                    [TelegramController::class, 'show'])->middleware('throttle:60,1');
    Route::post('telegram/link',              [TelegramController::class, 'link'])->middleware('throttle:10,1');
    Route::delete('telegram/link',            [TelegramController::class, 'unlink']);

    Route::get('favorites',              [FavoriteController::class, 'index']);
    Route::post('favorites/{product}',   [FavoriteController::class, 'store']);
    Route::delete('favorites/{product}', [FavoriteController::class, 'destroy']);
});