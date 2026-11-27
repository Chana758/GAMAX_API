<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use App\Http\Resources\ProductResource;
/** The logged-in customer's favorite products (/api/v1/favorites). */
class FavoriteController extends Controller
{
    // Get the logged-in customer's favorite products
    public function index(Request $request) :JsonResponse
    {
       $products = $request->user()->favoriteProducts() // call Relationship favoriteProducts() in User Model
       ->where('is_active', true)
       ->with(['category', 'brand', 'images', 'variants' => fn ($v) => $v->active()])
       ->orderByPivot('created_at', 'desc')
       ->get();

       return response()->json([
            'success' => true,
            'data' => ProductResource::collection($products),
       ]);
    }

    // Add a product to the logged-in customer's favorites
    public function store(Request $request, Product $product):JsonResponse
    {
        abort_unless($product->is_active, 404);
        $request->user()->favoriteProducts()->syncWithoutDetaching($product->id);
        return response()->json([
            'success' => true,
            'message' => 'Product added to favorites.',
        ]);
    }

    // Remove a product from the logged-in customer's favorites
    public function destroy(Request $request, Product $product):JsonResponse
    {
        $request->user()->favoriteProducts()->detach($product->id);
        return response()->json([
            'success' => true,
            'message' => 'Product removed from favorites.',
        ]);
    }
}
