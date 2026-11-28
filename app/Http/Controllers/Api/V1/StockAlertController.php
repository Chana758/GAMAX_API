<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\StockAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Product page > "Notify me" (sold-out products)
class StockAlertController extends Controller
{
    /** POST /products/{slug}/stock-alerts  { email, variant_id? } */
    public function store(Request $request, Product $product, StockAlertService $alerts): JsonResponse
    {
        abort_unless($product->is_active, 404);

        $data = $request->validate([
            'email'      => ['required', 'string', 'email', 'max:255'],
            'variant_id' => ['nullable', 'integer'],
        ]);

        $waiting = $alerts->subscribe($product, $data['email'], $data['variant_id'] ?? null, $request->user('sanctum')?->id);

        return response()->json([
            'success' => true,
            'message' => $waiting > 0
                ? "We'll email {$data['email']} as soon as it's back in stock."
                : "Good news: it's in stock now. You can order it.",
            'data'    => ['waiting' => $waiting],
        ], $waiting > 0 ? 201 : 200);
    }
}
