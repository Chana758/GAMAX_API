<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/** Numbers for the admin home page (/api/v1/admin/dashboard). */
class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $this->authorize('viewAny', Order::class);

        // "This month" in Cambodia time, turned into the database timezone (UTC)
        $monthStart = now(config('shop.timezone', 'Asia/Phnom_Penh'))
            ->startOfMonth()
            ->setTimezone(config('app.timezone'));

        return response()->json([
            'success' => true,
            'data'    => [
                'totals' => $this->totals($monthStart),
            ],
        ]);
    }

    /** The 4 KPI cards at the top */
    private function totals(Carbon $monthStart): array
    {
        // Money received this month, minus refunds
        $revenue = Payment::query()
            ->where('created_at', '>=', $monthStart)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'refund' THEN -amount ELSE amount END), 0) AS net")
            ->value('net');

        return [
            'revenue'      => round((float) $revenue, 2),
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
}