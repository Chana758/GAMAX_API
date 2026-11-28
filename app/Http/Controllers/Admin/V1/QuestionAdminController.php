<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\ProductQuestion;
use App\Notifications\QuestionAnswered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Admin > Questions: answer what customers ask on product pages
class QuestionAdminController extends Controller
{
    /** GET /admin/questions?status=waiting|answered|all&search= */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'waiting');
        $search = trim((string) $request->query('search', ''));

        $page = ProductQuestion::query()
            ->with(['user:id,name,email', 'product:id,name,slug,image', 'answerer:id,name'])
            ->when($status === 'waiting', fn ($q) => $q->whereNull('answered_at'))
            ->when($status === 'answered', fn ($q) => $q->whereNotNull('answered_at'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(question) LIKE ?', [$like])
                    ->orWhereHas('product', fn ($p) => $p->whereRaw('LOWER(name) LIKE ?', [$like])));
            })
            ->orderByRaw('answered_at IS NOT NULL')   // waiting first
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 50));

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (ProductQuestion $q) => self::present($q))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'waiting'      => ProductQuestion::whereNull('answered_at')->count(),
            ],
        ]);
    }

    /** PATCH /admin/questions/{question}  { answer?, is_visible? }  The first answer tells the customer. */
    public function update(Request $request, ProductQuestion $question): JsonResponse
    {
        $data = $request->validate([
            'answer'     => ['sometimes', 'required', 'string', 'min:2', 'max:2000'],
            'is_visible' => ['sometimes', 'boolean'],
        ]);

        $firstAnswer = isset($data['answer']) && $question->answered_at === null;

        if (isset($data['answer'])) {
            $question->answer = trim($data['answer']);
            $question->answered_by = $request->user()->id;
            $question->answered_at ??= now();
        }
        if (array_key_exists('is_visible', $data)) {
            $question->is_visible = $data['is_visible'];
        }
        $question->save();
        $question->load(['user:id,name,email', 'product:id,name,slug,image', 'answerer:id,name']);

        if ($firstAnswer && $question->user) {
            $question->user->notify(new QuestionAnswered($question));
        }

        return response()->json([
            'success' => true,
            'message' => $firstAnswer ? 'Answer saved. The customer was told.' : 'Saved.',
            'data'    => self::present($question),
        ]);
    }

    /** DELETE /admin/questions/{question} */
    public function destroy(ProductQuestion $question): JsonResponse
    {
        $question->delete();

        return response()->json(['success' => true, 'message' => 'Question deleted.']);
    }

    private static function present(ProductQuestion $q): array
    {
        return [
            'id'          => $q->id,
            'question'    => $q->question,
            'answer'      => $q->answer,
            'is_visible'  => $q->is_visible,
            'asked_at'    => $q->created_at,
            'answered_at' => $q->answered_at,
            'answered_by' => $q->answerer?->name,
            'customer'    => $q->user ? ['id' => $q->user->id, 'name' => $q->user->name, 'email' => $q->user->email] : null,
            'product'     => $q->product ? ['id' => $q->product->id, 'name' => $q->product->name, 'slug' => $q->product->slug, 'image' => $q->product->image] : null,
        ];
    }
}
