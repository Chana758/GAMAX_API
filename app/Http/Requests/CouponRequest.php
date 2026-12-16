<?php

namespace App\Http\Requests;

use App\Models\Coupon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /admin/coupons and PUT/PATCH /admin/coupons/{coupon}.
 * On update every field is optional; only what is sent changes.
 */
class CouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the controller checks the CouponPolicy
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => Coupon::normalize($this->input('code'))]);
        }
        if ($this->has('type') && is_string($this->input('type'))) {
            $this->merge(['type' => strtolower($this->input('type'))]);
        }
    }

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';
        /** @var Coupon|null $coupon */
        $coupon = $this->route('coupon');

        return [
            'code'               => [$required, 'string', 'min:3', 'max:32', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'description'        => ['sometimes', 'nullable', 'string', 'max:255'],
            'type'               => [$required, 'string', Rule::in(Coupon::TYPES)],
            'value'              => [$required, 'numeric', 'min:0', 'max:100000'],
            'max_discount'       => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:100000'],
            'min_subtotal'       => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'free_shipping'      => ['sometimes', 'boolean'],
            'starts_at'          => ['sometimes', 'nullable', 'date'],
            'ends_at'            => ['sometimes', 'nullable', 'date'],
            'usage_limit'        => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'is_active'          => ['sometimes', 'boolean'],
            'show_on_home'       => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.regex'  => 'Use only letters, numbers, - and _ (no spaces).',
            'code.unique' => 'This code already exists.',
        ];
    }

    /** Checks that need several fields (also when only some are sent on update). */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Coupon|null $coupon */
                $coupon = $this->route('coupon');
                $get = fn (string $key) => $this->has($key) ? $this->input($key) : $coupon?->{$key};

                $type = $get('type');
                $value = (float) $get('value');
                if ($type === Coupon::PERCENT && $value > 100) {
                    $validator->errors()->add('value', 'A percentage can be at most 100.');
                }
                if ($value <= 0 && ! filter_var($get('free_shipping'), FILTER_VALIDATE_BOOLEAN)) {
                    $validator->errors()->add('value', 'Give some money off, free delivery, or both.');
                }

                $starts = $get('starts_at');
                $ends = $get('ends_at');
                if ($starts && $ends && Carbon::parse($ends)->lte(Carbon::parse($starts))) {
                    $validator->errors()->add('ends_at', 'The end must be after the start.');
                }
            },
        ];
    }

    /**
     * validated() with the dates moved to the app timezone (the column keeps no offset),
     * and the cap removed from fixed-amount codes (it only means something for a percentage).
     */
    public function couponData(): array
    {
        $data = $this->validated();

        foreach (['starts_at', 'ends_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->setTimezone(config('app.timezone'));
            }
        }

        if (($data['type'] ?? $this->route('coupon')?->type) === Coupon::FIXED) {
            $data['max_discount'] = null;
        }

        return $data;
    }
}
