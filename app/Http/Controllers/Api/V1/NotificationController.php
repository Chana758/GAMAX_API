<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/** The customer's notifications: the bell and Settings → Notifications on the website. */
class NotificationController extends Controller
{
    /** GET /notifications?page=1 — newest first, 20 a page. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->latest()->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => collect($page->items())->map(fn (DatabaseNotification $n) => $this->present($n))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'unread'       => $user->unreadNotifications()->count(),
            ],
        ]);
    }

    /** GET /notifications/unread-count — for the number on the bell (asked every minute). */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['unread' => $request->user()->unreadNotifications()->count()]]);
    }

    /** POST /notifications/{id}/read */
    public function markRead(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return response()->json(['success' => true, 'data' => $this->present($notification)]);
    }

    /** POST /notifications/read-all */
    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['success' => true, 'data' => ['unread' => 0]]);
    }

    private function present(DatabaseNotification $n): array
    {
        return [
            'id'           => $n->id,
            'event'        => $n->data['event'] ?? null,
            'title'        => $n->data['title'] ?? '',
            'message'      => $n->data['message'] ?? '',
            'url'          => $n->data['url'] ?? null,
            'order_number' => $n->data['order_number'] ?? null,
            'read_at'      => $n->read_at?->toIso8601String(),
            'created_at'   => $n->created_at?->toIso8601String(),
        ];
    }
}
