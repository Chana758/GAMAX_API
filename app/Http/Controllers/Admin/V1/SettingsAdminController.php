<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\ActivityLog;
use App\Support\ShopRules;
use App\Support\ShopSettings;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1/admin/settings/payments: the riel rate and the currency asked first.
 * /api/v1/admin/settings/shop: delivery, orders, shop info, low-stock alert, promises (ShopSettings).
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

        $before = ['khr_per_usd' => ShopRules::khrPerUsd(), 'default_currency' => ShopRules::khqrCurrency()];

        if (array_key_exists('khr_per_usd', $data)) {
            Setting::put(Setting::KHR_PER_USD, round((float) $data['khr_per_usd'], 2), $request->user());
        }
        if (array_key_exists('default_currency', $data)) {
            Setting::put(Setting::DEFAULT_PAY_CURRENCY, $data['default_currency'], $request->user());
        }

        ActivityLog::settings('payment', $before, ['khr_per_usd' => ShopRules::khrPerUsd(), 'default_currency' => ShopRules::khqrCurrency()]);

        return response()->json([
            'success' => true,
            'message' => 'Payment settings saved.',
            'data'    => $this->paymentSettings(),
        ]);
    }

    /** GET /admin/settings/shop */
    public function shop(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('setting.view'), Response::HTTP_FORBIDDEN, 'This action is unauthorized.');

        return response()->json(['success' => true, 'data' => $this->shopSettings()]);
    }

    /** PUT /admin/settings/shop  any of the ShopSettings::EDITABLE parts (one section at a time is fine) */
    public function updateShop(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('setting.update'), Response::HTTP_FORBIDDEN, 'This action is unauthorized.');

        $provinces = ShopSettings::provinceNames();
        $zones = ShopSettings::ZONES;

        $data = $request->validate([
            'free_shipping_over'        => ['sometimes', 'numeric', 'between:0,100000'],
            'free_shipping_for_prepaid' => ['sometimes', 'boolean'],

            'zones'                 => ['sometimes', 'array:'.implode(',', $zones)],
            'zones.*.shipping_fee'  => ['required_with:zones', 'numeric', 'between:0,1000'],
            'zones.*.cod_fee'       => ['required_with:zones', 'numeric', 'between:0,1000'],
            'zones.*.delivery_days' => ['required_with:zones', 'string', 'regex:/^\\d{1,2}(\\s*-\\s*\\d{1,2})?$/'],

            'provinces'                => ['sometimes', 'array'],
            'provinces.*'              => ['string', Rule::in($zones)],
            'cod_excluded_provinces'   => ['sometimes', 'array'],
            'cod_excluded_provinces.*' => ['string', 'distinct', Rule::in($provinces)],

            'payment_methods'         => ['sometimes', 'array', 'min:1'],
            'payment_methods.*'       => ['string', 'distinct', Rule::in(ShopSettings::METHODS)],
            'cod_max_total'           => ['sometimes', 'nullable', 'numeric', 'between:1,100000'],
            'max_quantity_per_item'   => ['sometimes', 'integer', 'between:1,100'],
            'max_addresses'           => ['sometimes', 'integer', 'between:1,50'],
            'khqr'                    => ['sometimes', 'array:pay_within_hours'],
            'khqr.pay_within_hours'   => ['required_with:khqr', 'integer', 'between:1,168'],

            'contact'          => ['sometimes', 'array:email,phone,address,hours,facebook,telegram'],
            'contact.email'    => ['required_with:contact', 'email', 'max:255'],
            'contact.phone'    => ['nullable', 'string', 'max:30'],
            'contact.address'  => ['nullable', 'string', 'max:255'],
            'contact.hours'    => ['nullable', 'string', 'max:100'],
            'contact.facebook' => ['nullable', 'url:https,http', 'max:255'],
            'contact.telegram' => ['nullable', 'url:https,http', 'max:255'],

            'low_stock_at' => ['sometimes', 'integer', 'between:0,1000'],

            'policy'                        => ['sometimes', 'array:warranty,warranty_short,return_days,pc_setup,inspect,refund_if_shop_cancels'],
            'policy.warranty'               => ['required_with:policy', 'string', 'max:600'],
            'policy.warranty_short'         => ['required_with:policy', 'string', 'max:200'],
            'policy.return_days'            => ['required_with:policy', 'integer', 'between:0,90'],
            'policy.pc_setup'               => ['required_with:policy', 'string', 'max:400'],
            'policy.inspect'                => ['required_with:policy', 'string', 'max:400'],
            'policy.refund_if_shop_cancels' => ['required_with:policy', 'string', 'max:400'],
        ], [
            'zones.*.delivery_days.regex' => 'Delivery days: a number or a range, e.g. 1-3.',
            'payment_methods.min'         => 'Keep at least one way to pay.',
            'contact.email.required_with' => 'The shop needs an email for Contact page messages.',
        ]);

        if (isset($data['zones'])) {
            if (count($data['zones']) !== count($zones)) {
                throw ValidationException::withMessages(['zones' => 'Fill in every delivery zone.']);
            }
            $data['zones'] = collect($zones)->mapWithKeys(fn ($z) => [$z => [
                'shipping_fee'  => round((float) $data['zones'][$z]['shipping_fee'], 2),
                'cod_fee'       => round((float) $data['zones'][$z]['cod_fee'], 2),
                'delivery_days' => preg_replace('/\\s+/', '', $data['zones'][$z]['delivery_days']),
            ]])->all();
        }

        if (isset($data['provinces'])) {
            // Every province keeps a zone, in the usual order
            if (array_diff($provinces, array_keys($data['provinces'])) || array_diff(array_keys($data['provinces']), $provinces)) {
                throw ValidationException::withMessages(['provinces' => 'Give every province a delivery zone.']);
            }
            $data['provinces'] = collect($provinces)->mapWithKeys(fn ($p) => [$p => $data['provinces'][$p]])->all();
        }

        if (isset($data['cod_excluded_provinces'])) {
            $data['cod_excluded_provinces'] = array_values(array_intersect($provinces, $data['cod_excluded_provinces']));
        }
        if (isset($data['payment_methods'])) {
            $data['payment_methods'] = array_values(array_intersect(ShopSettings::METHODS, $data['payment_methods'])); // KHQR first
        }
        if (array_key_exists('free_shipping_over', $data)) {
            $data['free_shipping_over'] = round((float) $data['free_shipping_over'], 2);
        }
        if (array_key_exists('cod_max_total', $data)) {
            $data['cod_max_total'] = $data['cod_max_total'] === null ? null : round((float) $data['cod_max_total'], 2);
        }
        if (isset($data['contact'])) {
            $data['contact'] = collect(['email', 'phone', 'address', 'hours', 'facebook', 'telegram'])
                ->mapWithKeys(fn ($k) => [$k => filled($data['contact'][$k] ?? null) ? trim($data['contact'][$k]) : null])
                ->all();
        }
        if (isset($data['policy'])) {
            $data['policy'] = array_map(fn ($v) => is_string($v) ? trim($v) : (int) $v, $data['policy']);
        }

        ShopSettings::save($data, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Settings saved. The shop uses them now.',
            'data'    => $this->shopSettings(),
        ]);
    }

    private function shopSettings(): array
    {
        $row = Setting::with('editor:id,name')->find(ShopSettings::KEY);

        return ShopSettings::current() + [
            'updated_at' => $row?->updated_at?->toIso8601String(),
            'updated_by' => $row?->editor?->name,
        ];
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
