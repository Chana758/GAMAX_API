<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Arr;

/**
 * Shop rules the admin changes in Admin > Settings (delivery, orders, shop info, promises).
 *
 * config/shop.php keeps the defaults. What the admin saved is stored as one setting ("shop")
 * and laid over the config at the start of every request and queued job, so all the code
 * that reads config('shop.…') follows Admin > Settings without knowing about it.
 */
class ShopSettings
{
    public const KEY = 'shop';

    /** The config('shop.…') keys Admin > Settings may change. */
    public const EDITABLE = [
        'free_shipping_over', 'free_shipping_for_prepaid', 'zones', 'provinces', 'cod_excluded_provinces',
        'payment_methods', 'cod_max_total', 'max_quantity_per_item', 'max_addresses', 'khqr.pay_within_hours',
        'contact', 'low_stock_at', 'policy',
    ];

    public const ZONES = ['capital', 'near', 'mid', 'far'];

    public const METHODS = ['khqr', 'cod'];

    /** The provinces as written in config/shop.php (the admin moves them between zones, never renames them). */
    private static ?array $provinceNames = null;

    public static function provinceNames(): array
    {
        return self::$provinceNames ??= array_keys(config('shop.provinces', []));
    }

    /** Lay the saved values over config/shop.php. Safe to call often (the setting is cached). */
    public static function apply(): void
    {
        self::provinceNames(); // remember the file's province list before anything changes it

        $saved = Setting::get(self::KEY, []);
        if (! is_array($saved) || $saved === []) {
            return;
        }

        foreach (self::EDITABLE as $key) {
            if (Arr::has($saved, $key)) {
                config(["shop.{$key}" => Arr::get($saved, $key)]);
            }
        }
    }

    /** Save some of the editable values (the rest stay as they are) and use them at once. */
    public static function save(array $changes, ?User $by = null): void
    {
        $before = self::inUse();
        $saved = Setting::get(self::KEY, []);
        $saved = is_array($saved) ? $saved : [];

        foreach (self::EDITABLE as $key) {
            if (Arr::has($changes, $key)) {
                Arr::set($saved, $key, Arr::get($changes, $key));
            }
        }

        Setting::put(self::KEY, $saved, $by);
        self::apply();

        ActivityLog::settings('shop', $before, self::inUse());
    }

    /** The editable values in use right now: [key => value] */
    private static function inUse(): array
    {
        $values = [];
        foreach (self::EDITABLE as $key) {
            $values[$key] = config("shop.{$key}");
        }

        return $values;
    }

    /** What Admin > Settings shows: the values in use now. */
    public static function current(): array
    {
        $out = [];
        foreach (self::EDITABLE as $key) {
            Arr::set($out, $key, config("shop.{$key}"));
        }
        $out['zone_names'] = self::ZONES;
        $out['province_names'] = self::provinceNames();

        return $out;
    }
}
