<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\ProductVariant;
use App\Models\StockAlert;
use App\Support\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Admin > Waiting list: which sold-out options customers asked to be told about ("Notify me").
// The emails go out by themselves when stock comes back; this page shows what to restock first.
class StockAlertAdminController extends Controller
{
    private const WAITING = 'SUM(CASE WHEN stock_alerts.notified_at IS NULL THEN 1 ELSE 0 END)';

    /** GET /admin/stock-alerts?status=waiting|all&search=  One row per product option, most wanted first. */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'waiting');
        $search = trim((string) $request->query('search', ''));

        $page = StockAlert::query()
            ->join('product_variants as v', 'v.id', '=', 'stock_alerts.product_variant_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->groupBy('stock_alerts.product_variant_id')
            ->selectRaw('stock_alerts.product_variant_id AS variant_id, '.self::WAITING.' AS waiting, '
                .'SUM(CASE WHEN stock_alerts.notified_at IS NOT NULL THEN 1 ELSE 0 END) AS notified, '
                .'MAX(stock_alerts.created_at) AS last_asked_at')
            ->when($status === 'waiting', fn ($q) => $q->havingRaw(self::WAITING.' > 0'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(p.name) LIKE ?', [$like])->orWhereRaw('LOWER(v.title) LIKE ?', [$like]));
            })
            ->orderByDesc('waiting')
            ->orderByDesc('last_asked_at')
            ->paginate(min($request->integer('per_page', 20), 50));

        $variants = ProductVariant::with('product:id,name,slug,image,is_active')
            ->whereIn('id', $page->getCollection()->pluck('variant_id'))
            ->get()
            ->keyBy('id');

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(function ($row) use ($variants) {
                $v = $variants->get($row->variant_id);

                return [
                    'variant_id'     => (int) $row->variant_id,
                    'title'          => $v?->title,
                    'product'        => $v?->product ? [
                        'id' => $v->product->id, 'name' => $v->product->name, 'slug' => $v->product->slug,
                        'image' => $v->product->image, 'is_active' => (bool) $v->product->is_active,
                    ] : null,
                    'stock_quantity' => (int) ($v?->stock_quantity ?? 0),
                    'available'      => (bool) ($v && $v->is_active && $v->in_stock && $v->stock_quantity > 0),
                    'waiting'        => (int) $row->waiting,
                    'notified'       => (int) $row->notified,
                    'last_asked_at'  => $row->last_asked_at,
                ];
            })->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'people'       => StockAlert::whereNull('notified_at')->count(),
                'options'      => StockAlert::whereNull('notified_at')->distinct()->count('product_variant_id'),
            ],
        ]);
    }

    /** GET /admin/stock-alerts/variants/{variant}  The emails waiting for one option (newest first). */
    public function show(ProductVariant $variant): JsonResponse
    {
        $alerts = StockAlert::where('product_variant_id', $variant->id)
            ->with('user:id,name')
            ->orderByRaw('CASE WHEN notified_at IS NULL THEN 0 ELSE 1 END')
            ->latest('id')
            ->limit(500)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $alerts->map(fn (StockAlert $a) => [
                'id'          => $a->id,
                'email'       => $a->email,
                'name'        => $a->user?->name,
                'created_at'  => $a->created_at,
                'notified_at' => $a->notified_at,
            ])->values(),
        ]);
    }

    /** DELETE /admin/stock-alerts/{alert}  Remove one request (a fake or mistyped email). */
    public function destroy(Request $request, StockAlert $alert): JsonResponse
    {
        $alert->loadMissing('variant');
        $alert->delete();

        ActivityLog::record('stock_alert.deleted', $alert->variant, "Removed {$alert->email} from the waiting list", ['email' => [$alert->email, null]]);

        return response()->json(['success' => true, 'message' => 'Removed from the waiting list.']);
    }
}
