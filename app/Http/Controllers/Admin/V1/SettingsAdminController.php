<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\ShopRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/admin/settings/payments: the riel rate and the currency asked first.
 * View: setting.view (admin + staff). Change: setting.update (admin).
 */
class SettingsAdminController extends Controller
{
    public function payments(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('setting.view'), Response::HTTP_FORBIDDEN, 'This action is unauthorized.');

        return response()->json(['success' => true, 'data' => $this->paymentSettings()]);
    }

    /** PUT { khr_per_usd: 4100, default_currency: "USD" | "KHR" } */
    public function updatePayments(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('setting.update'), Response::HTTP_FORBIDDEN, 'This action is unauthorized.');

        $request->merge(array_filter([
            'default_currency' => $request->has('default_currency') ? strtoupper((string) $request->input('default_currency')) : null,
        ], fn ($v) => $v !== null));

        $data = $request->validate([
            // Around 4,000–4,200 riel per dollar; the range only stops typing mistakes (41 or 41000)
            'khr_per_usd'      => ['sometimes', 'numeric', 'between:1000,10000'],
            'default_currency' => ['sometimes', 'string', Rule::in(ShopRules::payCurrencies())],
        ], [
            'khr_per_usd.between' => 'Enter riel for one dollar, e.g. 4100.',
            'default_currency.in' => 'The shop\'s account does not take this currency.',
        ]);

        if (array_key_exists('khr_per_usd', $data)) {
            Setting::put(Setting::KHR_PER_USD, round((float) $data['khr_per_usd'], 2), $request->user());
        }
        if (array_key_exists('default_currency', $data)) {
            Setting::put(Setting::DEFAULT_PAY_CURRENCY, $data['default_currency'], $request->user());
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment settings saved.',
            'data'    => $this->paymentSettings(),
        ]);
    }

    private function paymentSettings(): array
    {
        $rateRow = Setting::with('editor:id,name')->find(Setting::KHR_PER_USD);
        $currencyRow = Setting::with('editor:id,name')->find(Setting::DEFAULT_PAY_CURRENCY);
        $last = collect([$rateRow, $currencyRow])->filter()->sortByDesc('updated_at')->first();

        return [
            'khr_per_usd'      => ShopRules::khrPerUsd(),
            'default_currency' => ShopRules::khqrCurrency(),
            'currencies'       => ShopRules::payCurrencies(), // what the customer can pick
            'bakong'           => ShopRules::bakongEnabled(),
            'updated_at'       => $last?->updated_at?->toIso8601String(),
            'updated_by'       => $last?->editor?->name,
        ];
    }
}
