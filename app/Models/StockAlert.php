<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockAlert extends Model
{
    protected $fillable = ['product_variant_id', 'user_id', 'email', 'notified_at'];

    protected $casts = ['notified_at' => 'datetime'];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /** The signed-in customer who asked (null for guests) */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
