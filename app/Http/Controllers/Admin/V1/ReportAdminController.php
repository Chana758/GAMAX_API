<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Admin > Sales report. A sale = an order the shop confirmed (confirmed, processing, shipped, delivered).
class ReportAdminController extends Controller
{

    /** GET /admin/reports/sales?from=2026-11-01&to=2026-11-30&group=day|month  (shop time, Asia/Phnom_Penh) */
    public function sales(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from'  => ['nullable', 'date'],
            'to'    => ['nullable', 'date'],
            'group' => ['nullable', 'in:day,month'],
        ]);

        $tz = config('shop.timezone', 'Asia/Phnom_Penh');
        $to = CarbonImmutable::parse($data['to'] ?? 'today', $tz)->endOfDay();
        $from = CarbonImmutable::parse($data['from'] ?? $to->subDays(29)->toDateString(), $tz)->startOfDay();
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to->startOfDay(), $from->endOfDay()]; // dates the wrong way round
        }
        $group = $data['group'] ?? ($from->diffInDays($to) > 62 ? 'month' : 'day');

        $orders = Order::query()
            ->whereIn('status', Order::SOLD)
            ->whereBetween('created_at', [$from->utc(), $to->utc()])
            ->get(['id', 'total', 'payment_method', 'created_at']);

        // One point per day or month, empty ones too (so the chart has no gaps)
        $fmt = $group === 'month' ? 'Y-m' : 'Y-m-d';
        $series = [];
        $start = $group === 'month' ? $from->startOfMonth() : $from; // month steps from the 1st (no Jan 31 + 1 month = Mar 3)
        foreach (CarbonPeriod::create($start, $group === 'month' ? '1 month' : '1 day', $to) as $d) {
            $series[$d->format($fmt)] = ['date' => $d->format($fmt), 'revenue' => 0.0, 'orders' => 0];
        }
        foreach ($orders as $o) {
            $k = $o->created_at->copy()->setTimezone($tz)->format($fmt);
            $series[$k] ??= ['date' => $k, 'revenue' => 0.0, 'orders' => 0];
            $series[$k]['revenue'] += (float) $o->total;
            $series[$k]['orders']++;
        }

        $ids = $orders->pluck('id');
        $top = OrderItem::query()
            ->whereIn('order_id', $ids)
            ->selectRaw('product_id, MAX(product_name) AS name, MAX(image) AS image, SUM(quantity) AS quantity, SUM(line_total) AS revenue')
            ->groupBy('product_id')
            ->orderByDesc('quantity')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'product_id' => $r->product_id,
                'name'       => $r->name,
                'image'      => $r->image,
                'quantity'   => (int) $r->quantity,
                'revenue'    => round((float) $r->revenue, 2),
            ]);

        $revenue = (float) $orders->sum('total');
        $count = $orders->count();

        return response()->json([
            'success' => true,
            'data'    => [
                'from'   => $from->toDateString(),
                'to'     => $to->toDateString(),
                'group'  => $group,
                // The same number of days just before: the cards show the change
                'previous' => $this->totals($from->subDays(max(1, (int) round($from->diffInDays($to->addSecond())))), $from->subSecond()),
                'totals' => [
                    'revenue'     => round($revenue, 2),
                    'orders'      => $count,
                    'average'     => $count ? round($revenue / $count, 2) : 0,
                    'items'       => (int) OrderItem::whereIn('order_id', $ids)->sum('quantity'),
                    'cancelled'   => Order::where('status', Order::CANCELLED)->whereBetween('created_at', [$from->utc(), $to->utc()])->count(),
                ],
                'series'       => array_values(array_map(fn ($p) => ['revenue' => round($p['revenue'], 2)] + $p, $series)),
                'top_products' => $top,
                'by_payment'   => $orders->groupBy('payment_method')->map(fn ($g, $m) => [
                    'method'  => $m,
                    'orders'  => $g->count(),
                    'revenue' => round((float) $g->sum('total'), 2),
                ])->values(),
            ],
        ]);
    }

    /** revenue, orders, average, items, cancelled between two moments (shop time) */
    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->utc(), $to->utc()];
        $sold = Order::query()->whereIn('status', Order::SOLD)->whereBetween('created_at', $range);
        $revenue = (float) (clone $sold)->sum('total');
        $count = (clone $sold)->count();

        return [
            'from'      => $from->toDateString(),
            'to'        => $to->toDateString(),
            'revenue'   => round($revenue, 2),
            'orders'    => $count,
            'average'   => $count ? round($revenue / $count, 2) : 0,
            'items'     => (int) OrderItem::whereIn('order_id', (clone $sold)->select('id'))->sum('quantity'),
            'cancelled' => Order::where('status', Order::CANCELLED)->whereBetween('created_at', $range)->count(),
        ];
    }
}
