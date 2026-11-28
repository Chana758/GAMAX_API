<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Review;
use App\Services\OrderNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Product page > Questions & Answers. Only real answers from the shop are shown.
class ProductQuestionController extends Controller
{
    /** GET /products/{slug}/questions  (answered questions + the visitor's own questions still waiting) */
    public function index(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->is_active, 404);

        $page = $product->questions()
            ->where('is_visible', true)
            ->whereNotNull('answered_at')
            ->with('user:id,name')
            ->latest('answered_at')
            ->paginate(10);

        $user = $request->user('sanctum');
        $waiting = $user
            ? $product->questions()->where('user_id', $user->id)->whereNull('answered_at')->latest('id')->get()
            : collect();

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (ProductQuestion $q) => self::present($q))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
            'waiting' => $waiting->map(fn (ProductQuestion $q) => self::present($q->setRelation('user', $user)))->values(),
        ]);
    }

    /** POST /products/{slug}/questions  { question } */
    public function store(Request $request, Product $product, OrderNotifier $notifier): JsonResponse
    {
        abort_unless($product->is_active, 404);

        $data = $request->validate(['question' => ['required', 'string', 'min:10', 'max:1000']]);

        $question = $product->questions()->create([
            'user_id'  => $request->user()->id,
            'question' => trim($data['question']),
        ]);

        $notifier->staffQuestion($question->setRelation('product', $product));

        return response()->json([
            'success' => true,
            'message' => "Thanks! We'll answer soon and let you know.",
            'data'    => self::present($question->setRelation('user', $request->user())),
        ], 201);
    }

    public static function present(ProductQuestion $q): array
    {
        return [
            'id'          => $q->id,
            'question'    => $q->question,
            'answer'      => $q->answered_at ? $q->answer : null,
            'author'      => Review::shortName($q->user?->name),
            'asked_at'    => $q->created_at,
            'answered_at' => $q->answered_at,
        ];
    }
}
