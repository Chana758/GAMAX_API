<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of Admin > Activity log. Written by App\Support\ActivityLog, never edited.
 * Rows older than a year are removed by the nightly model:prune (routes/console.php).
 */
class Activity extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $table = 'activity_logs';

    protected $fillable = ['user_id', 'action', 'subject_type', 'subject_id', 'subject_label', 'description', 'changes', 'ip'];

    protected $casts = ['changes' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subYear());
    }
}
