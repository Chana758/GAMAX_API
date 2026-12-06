<?php

namespace App\Models\Concerns;

use App\Support\ActivityLog;

/**
 * Writes changes made in the admin to Admin > Activity log.
 * The model lists the fields worth recording in its LOGGED constant.
 */
trait LogsActivity
{
    public static function bootLogsActivity(): void
    {
        static::created(fn ($model) => ActivityLog::model($model, 'created'));
        static::updated(fn ($model) => ActivityLog::model($model, 'updated'));
        static::deleted(fn ($model) => ActivityLog::model($model, 'deleted'));
    }

    /** @return string[] */
    public function activityFields(): array
    {
        return static::LOGGED;
    }
}
