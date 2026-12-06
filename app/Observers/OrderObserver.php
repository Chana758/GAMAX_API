<?php

namespace App\Observers;

use App\Models\Order;
use App\Notifications\OrderUpdate;
use App\Notifications\StaffAlert;
use App\Services\OrderNotifier;
use Illuminate\Support\Facades\DB;

class OrderObserver
{
    public function __construct(
        private readonly OrderNotifier $notifier,
    ) {
    }

    /**
     * New order created.
     */
    public function created(Order $order): void
    {
        if (! in_array($order->status, [
            Order::PENDING,
            Order::PENDING_CONFIRMATION,
        ], true)) {
            return;
        }

        $orderId = $order->id;

        DB::afterCommit(function () use ($orderId) {
            $fresh = Order::with(['items', 'payments'])
                ->find($orderId);

            if (! $fresh) {
                return;
            }

            $this->notifier->customer(
                $fresh,
                OrderUpdate::PLACED
            );

            $this->notifier->staff(
                StaffAlert::NEW_ORDER,
                order: $fresh
            );
        });
    }

    /**
     * Order or payment status changed.
     */
    public function updated(Order $order): void
    {
        $orderId = $order->id;

        $oldPaymentStatus = $order->getOriginal('payment_status');

        $statusChanged = $order->wasChanged('status');
        $paymentChanged = $order->wasChanged('payment_status');

        if (! $statusChanged && ! $paymentChanged) {
            return;
        }

        $customerEvent = null;
        $staffEvent = null;

        /*
         * Customer order-status notifications.
         */
        if ($statusChanged) {
            $customerEvent = match ($order->status) {
                Order::CONFIRMED => OrderUpdate::CONFIRMED,
                Order::SHIPPED => OrderUpdate::SHIPPED,
                Order::DELIVERED => OrderUpdate::DELIVERED,
                Order::CANCELLED => OrderUpdate::CANCELLED,
                default => null,
            };
        }

        /*
         * Staff payment notification.
         *
         * Send PAID alert only when payment_status
         * changes from unpaid to paid or overpaid.
         */
        if ($paymentChanged) {
            $wasPaid = in_array($oldPaymentStatus, [
                Order::PAYMENT_PAID,
                Order::PAYMENT_OVERPAID,
            ], true);

            $isPaid = in_array($order->payment_status, [
                Order::PAYMENT_PAID,
                Order::PAYMENT_OVERPAID,
            ], true);

            if (! $wasPaid && $isPaid) {
                $staffEvent = StaffAlert::PAID;
            }

            if (
                $order->payment_status === Order::PAYMENT_SUBMITTED
                && $oldPaymentStatus !== Order::PAYMENT_SUBMITTED
            ) {
                $staffEvent = StaffAlert::PAYMENT_CHECK;
            }
        }

        if (! $customerEvent && ! $staffEvent) {
            return;
        }

        DB::afterCommit(function () use (
            $orderId,
            $customerEvent,
            $staffEvent
        ) {
            $fresh = Order::with([
                'items',
                'payments.recorder:id,name',
                'user',
            ])->find($orderId);

            if (! $fresh) {
                return;
            }

            /*
             * Customer notification.
             */
            if ($customerEvent) {
                $this->notifier->customer(
                    $fresh,
                    $customerEvent
                );
            }

            /*
             * Staff notification.
             */
            if ($staffEvent) {
                $this->notifier->staff(
                    $staffEvent,
                    order: $fresh
                );
            }
        });
    }
}