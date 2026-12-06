<?php

namespace App\Models;

use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A home page slide (see the create_banners_table migration). */
class Banner extends Model
{
    use LogsActivity;

    /** Changes to these fields made in the admin are written to Admin > Activity log. */
    public const LOGGED = ['title', 'subtitle', 'badge', 'button_text', 'link', 'image', 'mobile_image', 'is_active', 'starts_at', 'ends_at'];

    /** The storefront never shows more slides than this. */
    public const MAX_VISIBLE = 5;

    public const STATUS_LIVE      = 'live';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_ENDED     = 'ended';
    public const STATUS_HIDDEN    = 'hidden';

    protected $fillable = [
        'title',
        'subtitle',
        'badge',
        'button_text',
        'link',
        'image',
        'mobile_image',
        'sort_order',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
            'starts_at'  => 'datetime',
            'ends_at'    => 'datetime',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** Switched on, already started and not ended yet. */
    public function scopeLive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    /** What the admin list shows next to each banner. */
    public function status(): string
    {
        return match (true) {
            ! $this->is_active                        => self::STATUS_HIDDEN,
            $this->starts_at?->isFuture() === true    => self::STATUS_SCHEDULED,
            $this->ends_at !== null && ! $this->ends_at->isFuture() => self::STATUS_ENDED,
            default                                   => self::STATUS_LIVE,
        };
    }
}
