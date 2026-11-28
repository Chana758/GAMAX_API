<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message sent from the Contact page. */
class ContactMessage extends Model
{
    protected $fillable = ['user_id', 'name', 'email', 'phone', 'message', 'ip', 'handled_at'];

    protected $casts = ['handled_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
