<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use App\Support\ShopRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A promo code (see the create_coupons_table migration and CouponService). */
class Coupon extends Model
{
    use LogsActivity;

    /** Changes to these fields made in the admin are written to Admin > Activity log. */
    public const LOGGED = ['code', 'description', 'type', 'value', 'max_discount', 'min_subtotal', 'free_shipping', 'starts_at', 'ends_at', 'usage_limit', 'per_customer_limit', 'is_active','show_on_home',];

    public const PERCENT = 'percent';
    public const FIXED = 'fixed';
    public const TYPES = [self::PERCENT, self::FIXED];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_USED_UP = 'used_up';
    public const STATUS_OFF = 'off';

    protected $fillable = [
        'code',
        'description',
        'type',
        'value',
        'max_discount',
        'min_subtotal',
        'free_shipping',
        'starts_at',
        'ends_at',
        'usage_limit',
        'per_customer_limit',
        'is_active',
        'show_on_home',
    ];

    protected $casts = [
        'value'              => 'decimal:2',
        'max_discount'       => 'decimal:2',
        'min_subtotal'       => 'decimal:2',
        'free_shipping'      => 'boolean',
        'starts_at'          => 'datetime',
        'ends_at'            => 'datetime',
        'usage_limit'        => 'integer',
        'per_customer_limit' => 'integer',
        'is_active'          => 'boolean',
        'show_on_home' => 'boolean',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** Orders that count as a use: every order with this code except cancelled ones. */
    public function scopeWithUses(Builder $query): Builder
    {
        return $query->withCount(['orders as uses_count' => fn ($q) => $q->where('status', '!=', Order::CANCELLED)]);
    }

    public function usesCount(): int
    {
        return array_key_exists('uses_count', $this->attributes)
            ? (int) $this->attributes['uses_count']
            : $this->orders()->where('status', '!=', Order::CANCELLED)->count();
    }

    public function status(): string
    {
        return match (true) {
            ! $this->is_active                                     => self::STATUS_OFF,
            $this->starts_at?->isFuture() === true                 => self::STATUS_SCHEDULED,
            $this->ends_at !== null && ! $this->ends_at->isFuture() => self::STATUS_EXPIRED,
            $this->usage_limit !== null && $this->usesCount() >= $this->usage_limit => self::STATUS_USED_UP,
            default                                                => self::STATUS_ACTIVE,
        };
    }

    /** Money off the items (in cents): never more than the items cost. */
    public function discountCents(int $itemsCents): int
    {
        if ($this->type === self::PERCENT) {
            $cents = intdiv($itemsCents * (int) round((float) $this->value * 100), 10000);
            if ($this->max_discount !== null) {
                $cents = min($cents, ShopRules::cents($this->max_discount));
            }
        } else {
            $cents = ShopRules::cents($this->value);
        }

        return max(0, min($cents, $itemsCents));
    }

    /** "10% off", "$5.00 off", "10% off (up to $20.00) + free delivery" */
    public function label(): string
    {
        $parts = [];
        if ((float) $this->value > 0) {
            $parts[] = $this->type === self::PERCENT
                ? rtrim(rtrim(number_format((float) $this->value, 2), '0'), '.') . '% off'
                    . ($this->max_discount !== null ? ' (up to $' . number_format((float) $this->max_discount, 2) . ')' : '')
                : '$' . number_format((float) $this->value, 2) . ' off';
        }
        if ($this->free_shipping) {
            $parts[] = 'free delivery';
        }

        return implode(' + ', $parts);
    }

    public static function normalize(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $code));
    }
}
