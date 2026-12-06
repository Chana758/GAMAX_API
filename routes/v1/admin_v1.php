<?php

use App\Http\Controllers\Admin\V1\ActivityAdminController;
use App\Http\Controllers\Admin\V1\BannerAdminController;
use App\Http\Controllers\Admin\V1\BrandAdminController;
use App\Http\Controllers\Admin\V1\CategoryAdminController;
use App\Http\Controllers\Admin\V1\ContactMessageAdminController;
use App\Http\Controllers\Admin\V1\ReportAdminController;
use App\Http\Controllers\Admin\V1\UserAdminController;
use App\Http\Controllers\Admin\V1\CouponAdminController;
use App\Http\Controllers\Admin\V1\ImageUploadController;
use App\Http\Controllers\Admin\V1\OrderAdminController;
use App\Http\Controllers\Admin\V1\ProductAdminController;
use App\Http\Controllers\Admin\V1\ProductVariantAdminController;
use App\Http\Controllers\Admin\V1\QuestionAdminController;
use App\Http\Controllers\Admin\V1\ReviewAdminController;
use App\Http\Controllers\Admin\V1\SettingsAdminController;
use App\Http\Controllers\Admin\V1\StockAlertAdminController;
use App\Http\Controllers\Admin\V1\DashboardController;
use Illuminate\Support\Facades\Route;

// /api/v1/admin/... (role check here, permissions in Policies)
Route::prefix('admin')
->middleware(['auth:sanctum', 'role:admin|staff'])
    ->group(function () {

        Route::get('dashboard', DashboardController::class);

        Route::prefix('uploads')
            ->middleware([
                'permission:product.create|product.update|banner.create|banner.update|category.create|category.update|brand.create|brand.update',
                'throttle:30,1',
            ])
            ->group(function () {
                Route::post('image',   [ImageUploadController::class, 'store']);
                Route::delete('image', [ImageUploadController::class, 'destroy']);
            });

        Route::apiResource('categories', CategoryAdminController::class);
        Route::apiResource('brands', BrandAdminController::class);
        Route::post('banners/reorder', [BannerAdminController::class, 'reorder']);
        Route::apiResource('banners', BannerAdminController::class);
        Route::apiResource('coupons', CouponAdminController::class);

        // Reviews: staff hide/show, admins delete. Questions: staff answer.
        Route::get('reviews',               [ReviewAdminController::class, 'index'])->middleware('permission:review.view');
        Route::patch('reviews/{review}',    [ReviewAdminController::class, 'update'])->middleware('permission:review.update');
        Route::delete('reviews/{review}',   [ReviewAdminController::class, 'destroy'])->middleware('permission:review.delete');
        Route::get('questions',             [QuestionAdminController::class, 'index'])->middleware('permission:question.view');
        Route::patch('questions/{question}',  [QuestionAdminController::class, 'update'])->middleware('permission:question.update');
        Route::delete('questions/{question}', [QuestionAdminController::class, 'destroy'])->middleware('permission:question.delete');

        // Contact page messages, accounts, sales report
        Route::get('contact-messages',             [ContactMessageAdminController::class, 'index'])->middleware('permission:message.view');
        Route::patch('contact-messages/{message}', [ContactMessageAdminController::class, 'update'])->middleware('permission:message.update');
        Route::get('users',                        [UserAdminController::class, 'index'])->middleware('permission:user.view');
        Route::patch('users/{user}',               [UserAdminController::class, 'update'])->middleware('permission:user.update');
        Route::get('reports/sales',                [ReportAdminController::class, 'sales'])->middleware('permission:report.view');

        // "Notify me when it's back" requests, and who changed what in the admin
        Route::get('stock-alerts',                    [StockAlertAdminController::class, 'index'])->middleware('permission:stock_alert.view');
        Route::get('stock-alerts/variants/{variant}', [StockAlertAdminController::class, 'show'])->middleware('permission:stock_alert.view');
        Route::delete('stock-alerts/{alert}',         [StockAlertAdminController::class, 'destroy'])->middleware('permission:stock_alert.delete');
        Route::get('activity',                        [ActivityAdminController::class, 'index'])->middleware('permission:activity.view');

        // Riel rate and the payment currency asked first
        Route::get('settings/payments', [SettingsAdminController::class, 'payments']);
        Route::put('settings/payments', [SettingsAdminController::class, 'updatePayments']);
        // Delivery, orders, shop info, low-stock alert, promises
        Route::get('settings/shop', [SettingsAdminController::class, 'shop']);
        Route::put('settings/shop', [SettingsAdminController::class, 'updateShop']);
        Route::apiResource('products', ProductAdminController::class);
        Route::apiResource('products.variants', ProductVariantAdminController::class)->shallow();

        // Orders: no create/delete for staff (orders come from customers and are kept for records)
        Route::get('orders',                  [OrderAdminController::class, 'index']);
        Route::get('orders/summary',          [OrderAdminController::class, 'summary']); // before {order}
        Route::get('orders/stats',            [OrderAdminController::class, 'stats']);   // before {order}
        Route::get('orders/{order:number}',   [OrderAdminController::class, 'show']);
        Route::patch('orders/{order:number}', [OrderAdminController::class, 'update']);

        // Money: every amount received or given back is one row (permissions payment.record / payment.refund)
        Route::post('orders/{order:number}/payments', [OrderAdminController::class, 'storePayment'])
            ->name('admin.orders.payments');
        Route::post('orders/{order:number}/refunds', [OrderAdminController::class, 'storeRefund'])
            ->name('admin.orders.refunds');
    });