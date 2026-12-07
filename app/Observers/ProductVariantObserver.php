<?php

namespace App\Observers;

use App\Models\ProductVariant;
use App\Models\StockAlert;
use App\Services\StockAlertService;
use App\Support\ActivityLog;
use Illuminate\Support\Facades\DB;

class ProductVariantObserver
{
    public function saved(ProductVariant $variant): void
    {
        if (! $variant->wasChanged(['stock_quantity', 'in_stock', 'is_active']) && ! $variant->wasRecentlyCreated) {
            return;
        }
        if (! $variant->is_active || ! $variant->in_stock || $variant->stock_quantity <= 0) {
            return;
        }

        $id = $variant->id;
        DB::afterCommit(function () use ($id, $variant) {
            $waiting = StockAlert::where('product_variant_id', $id)->whereNull('notified_at')->count();

            app(StockAlertService::class)->sendAvailable([$id]);

            if ($waiting > 0) {
                ActivityLog::record(
                    'stock_alert.sent',
                    $variant,
                    "Back in stock: emailed {$waiting} waiting " . ($waiting === 1 ? 'person' : 'people'),
                    ['waiting_emailed' => [0, $waiting]]
                );
            }
        });
    }
}