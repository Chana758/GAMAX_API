<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Support\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Admin > Users. Staff can look at customers; only admins see staff/admins, block accounts or change roles.
class UserAdminController extends Controller
{
    private const ROLES = ['customer', 'staff', 'admin'];

    /** GET /admin/users?role=customer|staff|admin&status=active|blocked&search= */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        // Staff (no user.update) only ever see customers
        $role = $request->user()->can('user.update') ? $request->query('role') : 'customer';

        $page = User::query()
            ->with('roles:id,name')
            ->withCount('orders')
            ->withSum(['orders as spent' => fn ($q) => $q->whereIn('status', Order::SOLD)], 'total')
            ->when(in_array($role, self::ROLES, true), fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', $role)))
            ->when($request->query('status') === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->query('status') === 'blocked', fn ($q) => $q->where('is_active', false))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($w) => $w
                    ->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhere('phone', 'like', '%'.$search.'%'));
            })
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 50));

        return response()->json([
            'success' => true,
            'data'    => $page->getCollection()->map(fn (User $u) => self::present($u))->values(),
            'meta'    => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    /** PATCH /admin/users/{user}  { is_active?, role? }  (admins only, never on their own account) */
    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'role'      => ['sometimes', Rule::in(self::ROLES)],
        ]);

        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot block yourself or change your own role.']);
        }

        $oldActive = (bool) $user->is_active;
        $oldRole = $user->roles()->pluck('name')->first() ?? 'customer';

        if (array_key_exists('is_active', $data)) {
            $user->forceFill(['is_active' => $data['is_active']])->save();
            if (! $data['is_active']) {
                $user->tokens()->delete(); // signed out everywhere at once
            }
        }

        if (isset($data['role'])) {
            $user->syncRoles([$data['role']]);
        }

        if (array_key_exists('is_active', $data) && (bool) $data['is_active'] !== $oldActive) {
            ActivityLog::record($data['is_active'] ? 'user.unblocked' : 'user.blocked', $user,
                ($data['is_active'] ? 'Unblocked' : 'Blocked')." {$user->name} ({$user->email})", ['is_active' => [$oldActive, (bool) $data['is_active']]]);
        }
        if (isset($data['role']) && $data['role'] !== $oldRole) {
            ActivityLog::record('user.role_changed', $user, "Changed {$user->name}'s role from {$oldRole} to {$data['role']}", ['role' => [$oldRole, $data['role']]]);
        }

        $user->load('roles:id,name')->loadCount('orders');

        return response()->json([
            'success' => true,
            'message' => 'Saved.',
            'data'    => self::present($user),
        ]);
    }

    private static function present(User $u): array
    {
        return [
            'id'             => $u->id,
            'name'           => $u->name,
            'email'          => $u->email,
            'phone'          => $u->phone,
            'is_active'      => (bool) $u->is_active,
            'email_verified' => $u->email_verified_at !== null,
            'role'           => $u->roles->pluck('name')->first() ?? 'customer',
            'orders_count'   => (int) ($u->orders_count ?? 0),
            'spent'          => round((float) ($u->spent ?? 0), 2),
            'telegram'       => $u->telegram_chat_id !== null,
            'created_at'     => $u->created_at,
        ];
    }
}