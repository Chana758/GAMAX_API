<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A KHQR shown to a customer for one order (see the create_khqr_codes_table migration). */
class KhqrCode extends Model
{
    protected $fillable = [
        'order_id',
        'currency',
        'amount',
        'exchange_rate',
        'account_id',
        'qr',
        'md5',
        'expires_at',
        'checked_at',
        'paid_at',
        'transaction_hash',
        'payer_account',
        'problem',
    ];

    protected $casts = [
        'amount'        => 'decimal:2',
        'exchange_rate' => 'decimal:4',
        'expires_at'    => 'datetime',
        'checked_at'    => 'datetime',
        'paid_at'       => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Not paid yet (expired ones included: a slow customer may still have paid in time). */
    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->whereNull('paid_at')->whereNull('problem');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
