<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\KhqrCode;
use App\Models\Order;
use App\Services\KhqrPaymentService;
use App\Support\ShopRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bakong KHQR for one order: the storefront asks for a QR, shows it, and asks
 * every few seconds whether it was paid. The money check itself is server side.
 */
class KhqrController extends Controller
{
    public function __construct(private readonly KhqrPaymentService $khqr)
    {
    }

    /** POST /orders/{number}/khqr  { currency: "USD" | "KHR" } */
    public function store(Request $request, Order $order): JsonResponse
    {
        $this->ensureOwner($request, $order);
        $this->ensureEnabled();

        $request->merge(['currency' => strtoupper((string) $request->input('currency'))]);
        $data = $request->validate([
            'currency' => ['required', 'string', Rule::in(ShopRules::payCurrencies())],
        ]);

        $code = $this->khqr->qrFor($order, $data['currency']);

        return response()->json(['success' => true, 'data' => $this->present($code)]);
    }

    /**
     * POST /orders/{number}/khqr/check
     * status: paid (order confirmed) | unpaid | problem (money arrived, staff check it) | unknown (try again)
     */
    public function check(Request $request, Order $order): JsonResponse
    {
        $this->ensureOwner($request, $order);
        $this->ensureEnabled();

        // Bakong itself is asked at most every few seconds for the whole shop (100 requests a day)
        $status = $this->khqr->checkForCustomer($order);

        return response()->json([
            'success' => true,
            'data'    => [
                'status' => $status,
                'order'  => new OrderResource($order->fresh()->load('items.product:id,slug')),
            ],
        ]);
    }

    private function present(KhqrCode $code): array
    {
        return [
            'qr'            => $code->qr,
            'currency'      => $code->currency,
            'amount'        => $code->currency === 'KHR' ? (int) $code->amount : (float) $code->amount,
            'exchange_rate' => $code->exchange_rate !== null ? (float) $code->exchange_rate : null,
            'merchant_name' => config('bakong.merchant_name', 'GAMMAX'),
            'bill_number'   => $code->order->number,
            'expires_at'    => $code->expires_at->toIso8601String(),
            'paid'          => $code->paid_at !== null,
        ];
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->khqr->enabled(), Response::HTTP_NOT_FOUND, 'KHQR payment is not available right now.');
    }

    private function ensureOwner(Request $request, Order $order): void
    {
        abort_if($order->user_id !== $request->user()->id, Response::HTTP_NOT_FOUND, 'Order not found.');
    }
}
