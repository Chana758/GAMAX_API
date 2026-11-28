<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Admin > Messages: what people sent from the Contact page (also emailed to the shop and sent to Telegram)
class ContactMessageAdminController extends Controller
{
    /** GET /admin/contact-messages?status=new|handled|all&search= */
    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'new');
        $search = trim((string) $request->query('search', ''));

        $page = ContactMessage::query()
            ->when($status === 'new', fn ($q) => $q->whereNull('handled_at'))
            ->when($status === 'handled', fn ($q) => $q->whereNotNull('handled_at'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(message) LIKE ?', [$like]));
            })
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 50));

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (ContactMessage $m) => [
                'id'         => $m->id,
                'name'       => $m->name,
                'email'      => $m->email,
                'phone'      => $m->phone,
                'message'    => $m->message,
                'user_id'    => $m->user_id,
                'handled_at' => $m->handled_at,
                'created_at' => $m->created_at,
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'new'          => ContactMessage::whereNull('handled_at')->count(),
            ],
        ]);
    }

    /** PATCH /admin/contact-messages/{message}  { handled: true|false } */
    public function update(Request $request, ContactMessage $message): JsonResponse
    {
        $handled = $request->validate(['handled' => ['required', 'boolean']])['handled'];
        $message->update(['handled_at' => $handled ? now() : null]);

        return response()->json([
            'success' => true,
            'message' => $handled ? 'Marked as done.' : 'Moved back to new.',
            'data'    => ['id' => $message->id, 'handled_at' => $message->handled_at],
        ]);
    }
}
