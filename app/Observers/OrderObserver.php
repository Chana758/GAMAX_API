<?php

namespace App\Observers;

use App\Models\Order;
use App\Notifications\OrderUpdate;
use App\Notifications\StaffAlert;
use App\Services\OrderNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Every order change that the customer or staff should hear about, whoever made it
 * (checkout, Bakong, the scheduler, staff in the admin). Sent once the database
 * transaction is saved, so nobody hears about a change that was rolled back.
 */
class OrderObserver
{
    public function __construct(private readonly OrderNotifier $notifier)
    {
    }

    public function created(Order $order): void
    {
        if (! in_array($order->status, [Order::PENDING, Order::PENDING_CONFIRMATION], true)) {
            return; // e.g. a sale already finished at the counter
        }

        $id = $order->id;
        DB::afterCommit(function () use ($id) {
            $order = Order::find($id);
            if ($order) {
                $this->notifier->customer($order, OrderUpdate::PLACED);
                $this->notifier->staff(StaffAlert::NEW_ORDER, $order);
            }
        });
    }

    public function updated(Order $order): void
    {
        $id = $order->id;
        $from = $order->getOriginal('status');
        $customerEvent = null;
        $staffEvent = null;

        if ($order->wasChanged('status')) {
            $customerEvent = match ($order->status) {
                Order::CONFIRMED => OrderUpdate::CONFIRMED,
                Order::SHIPPED   => OrderUpdate::SHIPPED,
                Order::DELIVERED => OrderUpdate::DELIVERED,
                Order::CANCELLED => OrderUpdate::CANCELLED,
                default          => null, // processing: nothing new for the customer
            };
            // A KHQR order confirmed from "waiting for payment" = the money arrived
            if ($order->status === Order::CONFIRMED && $from === Order::PENDING) {
                $staffEvent = StaffAlert::PAID;
            }
        }

        if ($order->wasChanged('payment_status') && $order->payment_status === Order::PAYMENT_SUBMITTED) {
            $staffEvent = StaffAlert::PAYMENT_CHECK;
        }

        if (! $customerEvent && ! $staffEvent) {
            return;
        }

        DB::afterCommit(function () use ($id, $customerEvent, $staffEvent) {
            $order = Order::find($id);
            if (! $order) {
                return;
            }
            if ($customerEvent) {
                $this->notifier->customer($order, $customerEvent);
            }
            if ($staffEvent) {
                $this->notifier->staff($staffEvent, $order);
            }
        });
    }
}
