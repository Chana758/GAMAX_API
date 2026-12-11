<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Numbers for the admin home page (/api/v1/admin/dashboard). */
class DashboardController extends Controller
{
    /** Variants with this many or fewer left show in "Low stock" */
    private const LOW_STOCK = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Order::class);

        // Money figures (revenue, sales chart, sales by category) are for admins only (report.view)
        $money = $request->user()->can('report.view');

        // "This month" in Cambodia time, turned into the database timezone (UTC)
        $monthStart = now(config('shop.timezone', 'Asia/Phnom_Penh'))
            ->startOfMonth()
            ->setTimezone(config('app.timezone'));

        return response()->json([
            'success' => true,
            'data'    => [
                'can_see_money'   => $money,
                'totals'          => $this->totals($monthStart, $money),
                'sales'           => $money ? $this->sales() : null,
                'order_status'    => $this->orderStatus($monthStart),
                'recent_orders'   => $this->recentOrders(),
                'low_stock'       => $this->lowStock(),
                'top_categories'  => $money ? $this->topCategories($monthStart) : [],
                'payment_methods' => $this->paymentMethods($monthStart),
            ],
        ]);
    }

    /** The 4 KPI cards at the top (revenue only for admins) */
    private function totals(Carbon $monthStart, bool $money): array
    {
        $revenue = null;

        if ($money) {
            // Money received this month, minus refunds
            $revenue = round((float) Payment::query()
                ->where('created_at', '>=', $monthStart)
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'refund' THEN -amount ELSE amount END), 0) AS net")
                ->value('net'), 2);
        }

        return [
            'revenue'      => $revenue,
            'orders'       => Order::query()
                ->where('status', '!=', Order::CANCELLED)
                ->where('created_at', '>=', $monthStart)
                ->count(),
            'customers'    => User::role('customer')->count(),
            'out_of_stock' => ProductVariant::query()
                ->active()
                ->where('in_stock', false)
                ->whereHas('product', fn ($q) => $q->where('is_active', true))
                ->count(),
        ];
    }

    /** Area chart: money received per day (7 and 30 days) and per month (12 months) */
    private function sales(): array
    {
        $tz = config('shop.timezone', 'Asia/Phnom_Penh');
        $today = now($tz)->startOfDay();
        $yearStart = $today->copy()->startOfMonth()->subMonths(11);

        // One query for the whole year. Grouping is done here, in Cambodia time.
        $payments = Payment::query()
            ->where('created_at', '>=', $yearStart->copy()->setTimezone(config('app.timezone')))
            ->get(['type', 'amount', 'created_at']);

        $net = fn ($p) => $p->type === 'refund' ? -(float) $p->amount : (float) $p->amount;
        $local = fn ($p) => $p->created_at->copy()->setTimezone($tz);

        $byDay = $payments->groupBy(fn ($p) => $local($p)->toDateString())
            ->map(fn ($list) => $list->sum($net));
        $byMonth = $payments->groupBy(fn ($p) => $local($p)->format('Y-m'))
            ->map(fn ($list) => $list->sum($net));

        // The last $count days, oldest first, with 0 for days without money
        $days = fn (int $count, string $label) => collect(range($count - 1, 0))
            ->map(function ($ago) use ($today, $byDay, $label) {
                $day = $today->copy()->subDays($ago);

                return ['label' => $day->format($label), 'revenue' => round($byDay[$day->toDateString()] ?? 0, 2)];
            })
            ->all();

        return [
            'week'  => $days(7, 'D'),        // Mon, Tue...
            'month' => $days(30, 'j M'),     // 27 Nov
            'year'  => collect(range(11, 0))
                ->map(function ($ago) use ($today, $byMonth) {
                    $month = $today->copy()->startOfMonth()->subMonths($ago);

                    return ['label' => $month->format('M'), 'revenue' => round($byMonth[$month->format('Y-m')] ?? 0, 2)];
                })
                ->all(),
        ];
    }

    /** Pie chart: how many orders of each status this month */
    private function orderStatus(Carbon $monthStart): array
    {
        return Order::query()
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('status, COUNT(*) AS orders_count')
            ->groupBy('status')
            ->orderByDesc('orders_count')
            ->get()
            ->map(fn ($row) => ['status' => $row->status, 'count' => (int) $row->orders_count])
            ->all();
    }

    /** The 5 newest orders (staff see these in Orders anyway) */
    private function recentOrders(): array
    {
        return Order::query()
            ->latest('id')
            ->limit(5)
            ->get(['id', 'number', 'ship_name', 'total', 'status', 'created_at'])
            ->map(fn (Order $o) => [
                'number'     => $o->number,
                'customer'   => $o->ship_name,
                'total'      => (float) $o->total,
                'status'     => $o->status,
                'created_at' => $o->created_at->toIso8601String(),
            ])
            ->all();
    }

    /** Sold out or almost sold out, lowest stock first */
    private function lowStock(): array
    {
        return ProductVariant::query()
            ->active()
            ->where('stock_quantity', '<=', self::LOW_STOCK)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->with(['product:id,name,image,category_id', 'product.category:id,name'])
            ->orderBy('stock_quantity')
            ->limit(5)
            ->get()
            ->map(fn (ProductVariant $v) => [
                'id'         => $v->id,
                'product_id' => $v->product_id,
                'title'      => $v->title,
                'category'   => $v->product->category?->name,
                'stock'      => $v->stock_quantity,
                'image'      => $v->product->image ? url($v->product->image) : null,
            ])
            ->all();
    }

    /** Sales by category this month (order lines, cancelled orders left out) */
    private function topCategories(Carbon $monthStart): array
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->where('orders.status', '!=', Order::CANCELLED)
            ->where('orders.created_at', '>=', $monthStart)
            ->groupBy('categories.id', 'categories.name')
            ->selectRaw('categories.name AS name, SUM(order_items.line_total) AS sales')
            ->orderByDesc('sales')
            ->limit(4)
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'sales' => round((float) $row->sales, 2)])
            ->all();
    }

    /** How customers pay: orders this month per payment method */
    private function paymentMethods(Carbon $monthStart): array
    {
        return Order::query()
            ->where('status', '!=', Order::CANCELLED)
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('payment_method, COUNT(*) AS orders_count')
            ->groupBy('payment_method')
            ->orderByDesc('orders_count')
            ->get()
            ->map(fn ($row) => ['method' => $row->payment_method, 'orders' => (int) $row->orders_count])
            ->all();
    }
}