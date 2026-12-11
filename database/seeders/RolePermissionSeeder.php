<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Safe to run again at any time (php artisan db:seed --class=RolePermissionSeeder):
 * it adds missing roles/permissions and keeps staff limited to what ADMIN_ONLY allows.
 */
class RolePermissionSeeder extends Seeder
{
    /** Resources checked by the Policies and the upload route ("product.view", ...). */
    private const RESOURCES = ['category', 'brand', 'product', 'variant', 'banner', 'coupon', 'review', 'question'];

    private const ACTIONS = ['view', 'create', 'update', 'delete'];

    /** Orders are placed by customers and never deleted: staff can only view and update them. */
    private const ORDER_PERMISSIONS = ['order.view', 'order.update'];

    /** Money: staff record what they receive; only admins give money back. */
    private const PAYMENT_PERMISSIONS = ['payment.record', 'payment.refund'];

    /** Shop settings (riel rate, payment currency, bank/KHQR): admins only. */
    private const SETTING_PERMISSIONS = ['setting.view', 'setting.update'];

    /** Contact messages, customer accounts, sales report, back-in-stock waiting list, activity log */
    private const PEOPLE_PERMISSIONS = [
        'message.view', 'message.update', 'user.view', 'user.update', 'report.view',
        'stock_alert.view', 'stock_alert.delete', 'activity.view',
    ];

    /** Admins only: staff never get these (even when this seeder is run again). */
    private const ADMIN_ONLY = [
        'payment.refund',
        'coupon.view', 'coupon.create', 'coupon.update',
        'setting.view', 'setting.update',
        'user.view', 'user.update',
        'report.view',
        'activity.view',
    ];

    public function run(): void
    {
        // Clear Spatie's cached roles/permissions
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $all = [];
        foreach (self::RESOURCES as $resource) {
            foreach (self::ACTIONS as $action) {
                $all[] = Permission::firstOrCreate(
                    ['name' => "{$resource}.{$action}", 'guard_name' => 'web']
                )->name;
            }
        }
        foreach ([
            ...self::ORDER_PERMISSIONS,
            ...self::PAYMENT_PERMISSIONS,
            ...self::SETTING_PERMISSIONS,
            ...self::PEOPLE_PERMISSIONS,
        ] as $name) {
            $all[] = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'])->name;
        }

        $admin = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $staff = Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        // Admin: everything.
        $admin->givePermissionTo($all);

        // Staff: everything except delete and the admin-only list.
        $staffAllowed = array_values(array_filter(
            $all,
            fn ($p) => ! str_ends_with($p, '.delete') && ! in_array($p, self::ADMIN_ONLY, true)
        ));
        $staff->givePermissionTo($staffAllowed);

        // Take back admin-only permissions that were given to staff earlier
        $staff->revokePermissionTo(
            array_values(array_intersect(self::ADMIN_ONLY, $staff->permissions->pluck('name')->all()))
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}