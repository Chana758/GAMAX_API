<?php

namespace App\Support;

use App\Models\Activity;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\StockAlert;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admin > Activity log: who changed what, and when.
 *
 * Only changes made through the admin API (/api/v1/admin/...) by a signed-in person are written.
 * Customers' own actions (placing orders, reviews) and background jobs are not.
 * A row is written only once the change is saved (after the transaction commits),
 * and a logging problem never stops the change itself.
 */
class ActivityLog
{
    /** Model class => the short name kept in activity_logs.subject_type */
    public const TYPES = [
        Product::class         => 'product',
        ProductVariant::class  => 'variant',
        Category::class        => 'category',
        Brand::class           => 'brand',
        Banner::class          => 'banner',
        Coupon::class          => 'coupon',
        Order::class           => 'order',
        Review::class          => 'review',
        ProductQuestion::class => 'question',
        User::class            => 'user',
        StockAlert::class      => 'stock_alert',
    ];

    private const NAMES = [
        'variant'     => 'product option',
        'stock_alert' => 'waiting-list request',
    ];

    private const VERBS = ['created' => 'Added', 'updated' => 'Changed', 'deleted' => 'Deleted'];

    private const MAX_TEXT = 300;

    public static function enabled(): bool
    {
        if (! app()->bound('request')) {
            return false;
        }

        $request = app('request');

        return $request->is('api/v1/admin/*') && $request->user() !== null;
    }

    /** Write one line. $changes = [field => [old, new]] */
    public static function record(string $action, ?Model $subject, string $description, array $changes = []): void
    {
        if (! static::enabled()) {
            return;
        }

        $request = app('request');
        $row = [
            'user_id'       => $request->user()->getKey(),
            'action'        => $action,
            'subject_type'  => $subject ? static::typeOf($subject) : null,
            'subject_id'    => $subject?->getKey(),
            'subject_label' => $subject ? Str::limit(static::labelOf($subject), 190, '…') : null,
            'description'   => Str::limit($description, 250, '…'),
            'changes'       => $changes === [] ? null : $changes,
            'ip'            => $request->ip(),
        ];

        DB::afterCommit(function () use ($row) {
            try {
                Activity::create($row);
            } catch (Throwable $e) {
                report($e); // e.g. table not migrated yet: the change itself is already saved
            }
        });
    }

    /** From the LogsActivity trait: created / updated / deleted. */
    public static function model(Model $model, string $event): void
    {
        if (! static::enabled()) {
            return;
        }

        $changes = [];
        foreach ($model->activityFields() as $field) {
            if ($event === 'updated' && $model->wasChanged($field)) {
                $old = static::value($model->getOriginal($field));
                $new = static::value($model->getAttribute($field));
                if (! static::same($old, $new)) {
                    $changes[$field] = [$old, $new];
                }
            } elseif ($event === 'created') {
                $new = static::value($model->getAttribute($field));
                if ($new !== null && $new !== '' && $new !== []) {
                    $changes[$field] = [null, $new];
                }
            }
        }

        if ($event === 'updated' && $changes === []) {
            return; // only fields we don't track changed (stock reserved, sort order...)
        }

        $type = static::typeOf($model);
        $description = static::VERBS[$event].' '.(static::NAMES[$type] ?? $type).' “'.static::labelOf($model).'”';
        if ($event === 'updated') {
            $description .= ': '.static::fieldList(array_keys($changes));
        }

        static::record("{$type}.{$event}", $model, $description, $changes);
    }

    /** Settings are one JSON value each: write the parts that changed. */
    public static function settings(string $section, array $before, array $after): void
    {
        if (! static::enabled()) {
            return;
        }

        $old = static::flatten($before);
        $new = static::flatten($after);

        $changes = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            $a = static::value($old[$key] ?? null);
            $b = static::value($new[$key] ?? null);
            if (! static::same($a, $b)) {
                $changes[$key] = [$a, $b];
            }
        }

        if ($changes === []) {
            return;
        }

        $changes = array_slice($changes, 0, 40, true);
        static::record('settings.updated', null, "Changed {$section} settings: ".static::fieldList(array_keys($changes)), $changes);
    }

    public static function typeOf(Model $model): string
    {
        return static::TYPES[$model::class] ?? Str::snake(class_basename($model));
    }

    private static function labelOf(Model $m): string
    {
        $label = match (true) {
            $m instanceof Order           => $m->number,
            $m instanceof Coupon          => $m->code,
            $m instanceof StockAlert      => $m->email,
            $m instanceof ProductVariant  => static::variantLabel($m),
            $m instanceof Review          => "{$m->rating}★ on ".(Product::whereKey($m->product_id)->value('name') ?? 'a product'),
            $m instanceof ProductQuestion => Str::limit((string) $m->question, 60, '…'),
            default                       => $m->getAttribute('name') ?? $m->getAttribute('title'),
        };

        $label = trim(strip_tags((string) $label));

        return $label !== '' ? $label : '#'.$m->getKey();
    }

    private static function variantLabel(ProductVariant $v): string
    {
        $product = $v->relationLoaded('product') ? $v->product?->name : Product::whereKey($v->product_id)->value('name');
        $title = (string) $v->title;

        if (! $product || Str::contains(Str::lower($title), Str::lower($product))) {
            return $title;
        }

        return $title !== '' ? "{$product} · {$title}" : $product;
    }

    /** "price, stock quantity" (first six, then …) */
    private static function fieldList(array $fields): string
    {
        $names = array_map(fn ($f) => str_replace(['.', '_'], [' › ', ' '], (string) $f), array_slice($fields, 0, 6));

        return implode(', ', $names).(count($fields) > 6 ? ', …' : '');
    }

    /** A value small enough to keep: dates as text, long text cut, big lists as cut JSON. */
    private static function value(mixed $v): mixed
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d H:i');
        }
        if ($v instanceof BackedEnum) {
            return $v->value;
        }
        if (is_array($v)) {
            $json = json_encode($v, JSON_UNESCAPED_UNICODE);

            return mb_strlen((string) $json) > self::MAX_TEXT ? mb_substr((string) $json, 0, self::MAX_TEXT).'…' : $v;
        }
        if (is_string($v)) {
            $text = trim(strip_tags($v));

            return mb_strlen($text) > self::MAX_TEXT ? mb_substr($text, 0, self::MAX_TEXT).'…' : $text;
        }

        return $v;
    }

    /** 2, "2", 2.0 and true/"1" count as the same (values come back from JSON and forms in different types). */
    private static function same(mixed $a, mixed $b): bool
    {
        $norm = function (mixed $v) use (&$norm) {
            if (is_bool($v)) {
                return (float) $v;
            }
            if (is_numeric($v)) {
                return (float) $v;
            }
            if (is_array($v)) {
                return json_encode(array_map($norm, $v));
            }

            return $v === '' ? null : $v;
        };

        return $norm($a) === $norm($b);
    }

    /** ['zones' => ['capital' => ['fee' => 2]]] -> ['zones.capital.fee' => 2]. Lists stay whole. */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $out += static::flatten($value, $path);
            } else {
                $out[$path] = $value;
            }
        }

        return $out;
    }
}
