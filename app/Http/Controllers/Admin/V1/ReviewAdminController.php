<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Admin > Reviews: read every review, hide or show it, delete spam (admin only)
class ReviewAdminController extends Controller
{
    /** GET /admin/reviews?status=visible|hidden&rating=1..5&search= */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $page = Review::query()
            ->with(['user:id,name,email', 'product:id,name,slug,image'])
            ->when($request->query('status') === 'visible', fn ($q) => $q->where('is_visible', true))
            ->when($request->query('status') === 'hidden', fn ($q) => $q->where('is_visible', false))
            ->when($request->integer('rating'), fn ($q, $r) => $q->where('rating', $r))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(comment) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(title, \'\')) LIKE ?', [$like])
                    ->orWhereHas('product', fn ($p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(email) LIKE ?', [$like])));
            })
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 50));

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (Review $r) => self::present($r))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'hidden'       => Review::where('is_visible', false)->count(),
            ],
        ]);
    }

    /** PATCH /admin/reviews/{review}  { is_visible } */
    public function update(Request $request, Review $review): JsonResponse
    {
        $review->update($request->validate(['is_visible' => ['required', 'boolean']]));

        return response()->json([
            'success' => true,
            'message' => $review->is_visible ? 'The review is shown on the product page.' : 'The review is hidden.',
            'data'    => self::present($review->load(['user:id,name,email', 'product:id,name,slug,image'])),
        ]);
    }

    /** DELETE /admin/reviews/{review} */
    public function destroy(Review $review): JsonResponse
    {
        $review->delete();

        return response()->json(['success' => true, 'message' => 'Review deleted.']);
    }

    private static function present(Review $r): array
    {
        return [
            'id'         => $r->id,
            'rating'     => $r->rating,
            'title'      => $r->title,
            'comment'    => $r->comment,
            'is_visible' => $r->is_visible,
            'created_at' => $r->created_at,
            'customer'   => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name, 'email' => $r->user->email] : null,
            'product'    => $r->product ? [
                'id'    => $r->product->id,
                'name'  => $r->product->name,
                'slug'  => $r->product->slug,
                'image' => $r->product->image,
            ] : null,
        ];
    }
}
