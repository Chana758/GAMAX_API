<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Reads config/shop.php. Every price and fee here is in cents (integers),
 * so totals never pick up floating-point rounding errors.
 */
class ShopRules
{
    public static function provinces(): array
    {
        return array_keys(config('shop.provinces', []));
    }

    public static function hasProvince(?string $province): bool
    {
        return $province !== null && array_key_exists($province, config('shop.provinces', []));
    }

    public static function zone(string $province): array
    {
        $zone = config("shop.provinces.{$province}");

        return config("shop.zones.{$zone}", ['shipping_fee' => 0, 'cod_fee' => 0, 'delivery_days' => null]);
    }

    public static function paymentMethods(): array
    {
        return config('shop.payment_methods', ['cod']);
    }

    public static function codAllowed(string $province): bool
    {
        return in_array('cod', self::paymentMethods(), true)
            && ! in_array($province, config('shop.cod_excluded_provinces', []), true);
    }

    public static function freeShippingOverCents(): int
    {
        return self::cents(config('shop.free_shipping_over', 0));
    }

    /** Delivery fee for an order whose items cost $itemsCents. */
    public static function shippingFeeCents(int $itemsCents, string $province, string $paymentMethod = 'cod'): int
    {
        $freeOver = self::freeShippingOverCents();
        if ($freeOver > 0 && $itemsCents >= $freeOver) {
            return 0;
        }
        if ($paymentMethod !== 'cod' && config('shop.free_shipping_for_prepaid', false)) {
            return 0;
        }

        return self::cents(self::zone($province)['shipping_fee']);
    }

    public static function codFeeCents(string $paymentMethod, string $province): int
    {
        return $paymentMethod === 'cod' ? self::cents(self::zone($province)['cod_fee']) : 0;
    }

    public static function codMaxTotalCents(): ?int
    {
        $max = config('shop.cod_max_total');

        return $max === null ? null : self::cents($max);
    }

    public static function maxQuantityPerItem(): int
    {
        return (int) config('shop.max_quantity_per_item', 10);
    }

    /**
     * What the customer must transfer for a KHQR order: [amount, currency, exchange rate].
     * Riel is rounded UP to the next 100 riel (the smallest note in use); the rate is
     * returned so it can be stored with the order.
     */
    public static function khqrAmount(int $totalCents): array
    {
        if (self::khqrCurrency() !== 'KHR') {
            return [self::dollars($totalCents), 'USD', null];
        }

        $rate = self::khrPerUsd();

        return [self::rielFor($totalCents, $rate), 'KHR', $rate];
    }

    /** Riel per dollar: set by staff in Admin → Settings, else config/shop.php. */
    public static function khrPerUsd(): float
    {
        $rate = (float) Setting::get(Setting::KHR_PER_USD, config('shop.khqr.khr_per_usd', 4100));

        return $rate > 0 ? $rate : 4100.0;
    }

    /** Bakong set up: a QR per order with the amount, and the customer picks the currency. */
    public static function bakongEnabled(): bool
    {
        return filled(config('bakong.token')) && filled(config('bakong.account_id'));
    }

    /**
     * Currencies the customer can pay in, dollars first. With Bakong: what the shop's
     * account takes (BAKONG_CURRENCIES). Without: the one of the shop's printed QR.
     */
    public static function payCurrencies(): array
    {
        if (! self::bakongEnabled()) {
            return [strtoupper((string) config('shop.khqr.currency', 'USD'))];
        }

        $list = array_values(array_intersect(['USD', 'KHR'], (array) config('bakong.currencies', ['USD', 'KHR'])));

        return $list ?: ['USD'];
    }

    /** Dollars (in cents) to riel, rounded UP to 100 riel: the smallest note in use. */
    public static function rielFor(int $cents, float $rate): float
    {
        // round() first: 19.99 x 4100 must not become 81,959.0000001 and round up one step too far
        $riel = round($cents * $rate / 100, 4);

        return (float) (ceil($riel / 100) * 100);
    }

    /**
     * The currency a new KHQR order asks first (the customer can switch on the payment
     * page). With Bakong: chosen in Admin → Settings (dollars if never chosen).
     */
    public static function khqrCurrency(): string
    {
        $currencies = self::payCurrencies();
        if (! self::bakongEnabled()) {
            return $currencies[0];
        }

        $chosen = strtoupper((string) Setting::get(Setting::DEFAULT_PAY_CURRENCY, 'USD'));

        return in_array($chosen, $currencies, true) ? $chosen : $currencies[0];
    }

    public static function payWithinHours(): int
    {
        return max((int) config('shop.khqr.pay_within_hours', 24), 1);
    }

    public static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function dollars(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /** What the storefront needs to show fees before the customer orders. */
    public static function forStorefront(): array
    {
        return [
            'currency'               => config('shop.currency', 'USD'),
            'free_shipping_over'     => (float) config('shop.free_shipping_over', 0),
            'payment_methods'        => self::paymentMethods(),
            'cod_max_total'          => config('shop.cod_max_total') === null ? null : (float) config('shop.cod_max_total'),
            'max_quantity_per_item'  => self::maxQuantityPerItem(),
            'free_shipping_for_prepaid' => (bool) config('shop.free_shipping_for_prepaid', false),
            'khqr'                   => [
                'account_name'     => config('shop.khqr.account_name'),
                'bank'             => config('shop.khqr.bank'),
                'currency'         => self::khqrCurrency(),          // asked first
                'khr_per_usd'      => self::khrPerUsd(),
                'pay_within_hours' => self::payWithinHours(),
                // Bakong set up: a QR per order with the amount, paid orders confirm by themselves
                'dynamic'          => self::bakongEnabled(),
                'currencies'       => self::payCurrencies(),         // the customer can switch between these
                'merchant_name'    => config('bakong.merchant_name', 'GAMMAX'),
            ],
            // Contact page and footer (empty = not shown)
            'contact'                => array_map(fn ($v) => filled($v) ? $v : null, (array) config('shop.contact', [])),
            'policy'                 => (array) config('shop.policy', []),
            'max_addresses'          => (int) config('shop.max_addresses', 10),
            'provinces'              => collect(self::provinces())->map(function (string $name) {
                $zone = self::zone($name);

                return [
                    'name'          => $name,
                    'zone'          => config("shop.provinces.{$name}"),
                    'shipping_fee'  => (float) $zone['shipping_fee'],
                    'cod_fee'       => (float) $zone['cod_fee'],
                    'cod_allowed'   => self::codAllowed($name),
                    'delivery_days' => $zone['delivery_days'],
                ];
            })->values()->all(),
        ];
    }
}
