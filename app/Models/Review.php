<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    use LogsActivity;

    /** Changes to these fields made in the admin are written to Admin > Activity log. */
    public const LOGGED = ['is_visible'];

    protected $fillable = ['product_id', 'user_id', 'rating', 'title', 'comment', 'is_visible'];

    protected $casts = [
        'rating'     => 'integer',
        'is_visible' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_visible', true);
    }

    /** Only customers with a delivered order that contains this product may review it. */
    public static function canWrite(User $user, Product $product): bool
    {
        return OrderItem::query()
            ->where('product_id', $product->id)
            ->whereHas('order', fn ($o) => $o->where('user_id', $user->id)->where('status', Order::DELIVERED))
            ->exists();
    }

    /** "Sok Dara" -> "Sok D." (customers' full names are not shown publicly) */
    public static function shortName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $first = $parts[0] ?? '';
        if ($first === '') {
            return 'Customer';
        }
        $last = count($parts) > 1 ? ' '.mb_strtoupper(mb_substr(end($parts), 0, 1)).'.' : '';

        return $first.$last;
    }
}
