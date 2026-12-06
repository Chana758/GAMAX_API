<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Admin > Activity log: who changed prices, stock, orders, money, coupons, settings... and when (admins only).
class ActivityAdminController extends Controller
{
    /** Filter value => the action prefixes it shows */
    private const GROUPS = [
        'orders'   => ['order.'],
        'money'    => ['payment.'],
        'products' => ['product.', 'variant.'],
        'catalog'  => ['category.', 'brand.'],
        'banners'  => ['banner.'],
        'coupons'  => ['coupon.'],
        'reviews'  => ['review.', 'question.'],
        'waiting'  => ['stock_alert.'],
        'users'    => ['user.'],
        'settings' => ['settings.'],
    ];

    /** GET /admin/activity?group=&user_id=&search=&from=&to=&page= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'group'    => ['nullable', Rule::in(array_keys(self::GROUPS))],
            'user_id'  => ['nullable', 'integer'],
            'search'   => ['nullable', 'string', 'max:100'],
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $tz = config('shop.timezone', 'Asia/Phnom_Penh');
        $search = trim((string) ($data['search'] ?? ''));

        $page = Activity::query()
            ->with('user:id,name')
            ->when($data['group'] ?? null, fn ($q, $group) => $q->where(function ($w) use ($group) {
                foreach (self::GROUPS[$group] as $prefix) {
                    $w->orWhere('action', 'like', $prefix.'%');
                }
            }))
            ->when($data['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(description) LIKE ?', [$like])->orWhereRaw('LOWER(subject_label) LIKE ?', [$like]));
            })
            ->when($data['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', CarbonImmutable::parse($from, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', CarbonImmutable::parse($to, $tz)->endOfDay()->utc()))
            ->latest('id')
            ->paginate($data['per_page'] ?? 30);

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (Activity $a) => [
                'id'            => $a->id,
                'action'        => $a->action,
                'type'          => $a->subject_type,
                'subject_id'    => $a->subject_id,
                'subject_label' => $a->subject_label,
                'description'   => $a->description,
                'changes'       => $a->changes,
                'user'          => $a->user ? ['id' => $a->user->id, 'name' => $a->user->name] : null,
                'ip'            => $a->ip,
                'created_at'    => $a->created_at,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                // everyone who appears in the log, for the "Who" filter
                'people'       => User::whereIn('id', Activity::query()->select('user_id')->whereNotNull('user_id')->distinct())
                    ->orderBy('name')->get(['id', 'name']),
            ],
        ]);
    }
}
