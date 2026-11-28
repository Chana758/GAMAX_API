<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Key → value settings changed from the admin. Read through Setting::get(), which is
 * cached; Setting::put() clears the cache. Before the table exists (fresh install,
 * migration not run yet) every key falls back to its default.
 */
class Setting extends Model
{
    public const KHR_PER_USD = 'khr_per_usd';
    public const DEFAULT_PAY_CURRENCY = 'default_pay_currency';

    private const CACHE_KEY = 'shop-settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by'];

    protected $casts = ['value' => 'json'];

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::stored()[$key] ?? $default;
    }

    public static function put(string $key, mixed $value, ?User $by = null): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $by?->id]);
        Cache::forget(self::CACHE_KEY);
    }

    /** [key => value] of every saved setting. */
    private static function stored(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, fn () => static::query()->get()
                ->mapWithKeys(fn (Setting $s) => [$s->key => $s->value])
                ->all());
        } catch (QueryException) {
            return [];
        }
    }
}
