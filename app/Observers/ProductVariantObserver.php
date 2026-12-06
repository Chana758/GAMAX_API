<?php

namespace App\Observers;

use App\Models\ProductVariant;
use App\Services\StockAlertService;
use Illuminate\Support\Facades\DB;

// Staff saved a product option with stock again: email the people waiting for it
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
        DB::afterCommit(fn () => app(StockAlertService::class)->sendAvailable([$id]));
    }
}
