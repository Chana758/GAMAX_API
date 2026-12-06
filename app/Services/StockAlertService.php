<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockAlert;
use App\Notifications\BackInStock;
use Illuminate\Support\Facades\Notification;

// "Notify me when it's back": save the request, and email everyone once stock returns.
class StockAlertService
{
    /**
     * Save "tell me" for the product options that are sold out (the one picked, or all of them).
     * Returns how many options the email is now waiting for (0 = everything is in stock).
     */
    public function subscribe(Product $product, string $email, ?int $variantId, ?int $userId): int
    {
        $email = mb_strtolower(trim($email));

        $variants = $product->variants()->active()
            ->when($variantId, fn ($q) => $q->whereKey($variantId))
            ->get()
            ->filter(fn (ProductVariant $v) => ! $this->available($v));

        foreach ($variants as $variant) {
            $alert = StockAlert::firstOrNew(['product_variant_id' => $variant->id, 'email' => $email]);
            $alert->user_id ??= $userId;
            $alert->notified_at = null; // asked again: tell them again next time
            $alert->save();
        }

        return $variants->count();
    }

    /**
     * Email the people waiting for options that are in stock again (all options, or the ones given).
     * Safe to run any time: each request is emailed once.
     */
    public function sendAvailable(?array $variantIds = null): int
    {
        $sent = 0;

        StockAlert::query()
            ->whereNull('notified_at')
            ->when($variantIds !== null, fn ($q) => $q->whereIn('product_variant_id', $variantIds))
            ->whereHas('variant', fn ($v) => $v->where('is_active', true)->where('in_stock', true)->where('stock_quantity', '>', 0)
                ->whereHas('product', fn ($p) => $p->where('is_active', true)))
            ->with('variant.product')
            ->orderBy('id')
            ->chunkById(200, function ($alerts) use (&$sent) {
                foreach ($alerts as $alert) {
                    Notification::route('mail', $alert->email)->notify(new BackInStock($alert->variant));
                    $alert->forceFill(['notified_at' => now()])->save();
                    $sent++;
                }
            });

        return $sent;
    }

    private function available(ProductVariant $v): bool
    {
        return $v->in_stock && $v->stock_quantity > 0;
    }
}
