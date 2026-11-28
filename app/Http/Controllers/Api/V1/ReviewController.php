<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Product page > Customer Reviews
class ReviewController extends Controller
{
    /** GET /products/{slug}/reviews?page=  (visible reviews, the star summary, and what the visitor may do) */
    public function index(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->is_active, 404);

        $byStars = $product->reviews()->visible()
            ->selectRaw('rating, COUNT(*) AS total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $count = (int) $byStars->sum();
        $average = $count ? round($byStars->map(fn ($n, $stars) => $n * $stars)->sum() / $count, 1) : null;

        $page = $product->reviews()->visible()->with('user:id,name')->latest('id')->paginate(10);

        // Logged-in visitor (the token is sent when there is one): may they write, and their own review
        $user = $request->user('sanctum');
        $mine = $user ? $product->reviews()->where('user_id', $user->id)->first() : null;

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (Review $r) => self::present($r))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
            'summary' => [
                'average' => $average,
                'count'   => $count,
                'stars'   => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [$s => (int) ($byStars[$s] ?? 0)]),
            ],
            'me' => $user ? [
                'can_review' => Review::canWrite($user, $product),
                'review'     => $mine ? self::present($mine->setRelation('user', $user)) + ['is_visible' => $mine->is_visible] : null,
            ] : null,
        ]);
    }

    /** POST /products/{slug}/reviews  { rating, title?, comment }  (writes or edits the customer's one review) */
    public function store(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->is_active, 404);

        $data = $request->validate([
            'rating'  => ['required', 'integer', 'between:1,5'],
            'title'   => ['nullable', 'string', 'max:120'],
            'comment' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $user = $request->user();
        if (! Review::canWrite($user, $product)) {
            return response()->json([
                'success' => false,
                'message' => 'Only customers who received this product can review it.',
            ], 403);
        }

        // One review per customer and product: writing again edits it.
        // A review hidden by staff stays hidden after an edit.
        $review = Review::firstOrNew(['product_id' => $product->id, 'user_id' => $user->id]);
        $isNew = ! $review->exists;
        $review->fill($data);
        if ($isNew) {
            $review->is_visible = true;
        }
        $review->save();

        return response()->json([
            'success' => true,
            'message' => $isNew ? 'Thanks for your review!' : 'Your review was updated.',
            'data'    => self::present($review->setRelation('user', $user)),
        ], $isNew ? 201 : 200);
    }

    public static function present(Review $r): array
    {
        return [
            'id'         => $r->id,
            'rating'     => $r->rating,
            'title'      => $r->title,
            'comment'    => $r->comment,
            'author'     => Review::shortName($r->user?->name),
            'verified'   => true, // only buyers who received the product can write one
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
