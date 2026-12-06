<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductQuestion extends Model
{
    use LogsActivity;

    /** Changes to these fields made in the admin are written to Admin > Activity log. */
    public const LOGGED = ['answer', 'is_visible'];

    protected $fillable = ['product_id', 'user_id', 'question', 'answer', 'answered_by', 'answered_at', 'is_visible'];

    protected $casts = [
        'answered_at' => 'datetime',
        'is_visible'  => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }
}
