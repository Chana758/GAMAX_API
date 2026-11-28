<?php

namespace App\Http\Requests;

use App\Models\Banner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * POST /admin/banners (create) and PUT/PATCH /admin/banners/{banner} (update).
 * On update every field is optional; only what is sent changes.
 */
class BannerRequest extends FormRequest
{
    /**
     * Uploaded through POST /admin/uploads/image (folder: banners), or one of the
     * demo pictures in the storefront's public/images/banners folder.
     */
    public const IMAGE_RULE = 'regex:#^/(storage|images)/banners/[\w-]+\.(jpe?g|png|webp)$#i';

    /** A page of this shop: starts with one "/" ("//evil.com" would open another site). */
    public const LINK_RULE = 'regex:#^/(?!/)[^\s]*$#';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'title'        => [$required, 'string', 'max:120'],
            'subtitle'     => ['sometimes', 'nullable', 'string', 'max:255'],
            'badge'        => ['sometimes', 'nullable', 'string', 'max:40'],
            'button_text'  => ['sometimes', 'nullable', 'string', 'max:30'],
            'link'         => ['sometimes', 'nullable', 'string', 'max:255', self::LINK_RULE],
            'image'        => [$required, 'string', 'max:255', self::IMAGE_RULE],
            'mobile_image' => ['sometimes', 'nullable', 'string', 'max:255', self::IMAGE_RULE],
            'sort_order'   => ['sometimes', 'integer', 'min:0'],
            'is_active'    => ['sometimes', 'boolean'],
            'starts_at'    => ['sometimes', 'nullable', 'date'],
            'ends_at'      => ['sometimes', 'nullable', 'date'],
        ];
    }

    /** The end must come after the start, also when only one of them is sent on update. */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Banner|null $banner */
                $banner = $this->route('banner');
                $starts = $this->has('starts_at') ? $this->input('starts_at') : $banner?->starts_at;
                $ends   = $this->has('ends_at') ? $this->input('ends_at') : $banner?->ends_at;

                if ($starts && $ends && Carbon::parse($ends)->lte(Carbon::parse($starts))) {
                    $validator->errors()->add('ends_at', 'The end must be after the start.');
                }
            },
        ];
    }

    /**
     * validated() with the dates moved to the app timezone. The database column keeps no
     * offset, so "2026-12-01T09:00:00+07:00" must be saved as 02:00 UTC, not as 09:00.
     */
    public function bannerData(): array
    {
        $data = $this->validated();

        foreach (['starts_at', 'ends_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->setTimezone(config('app.timezone'));
            }
        }

        return $data;
    }

    public function messages(): array
    {
        return [
            'image.regex'        => 'Upload the image first (POST /admin/uploads/image, folder: banners).',
            'mobile_image.regex' => 'Upload the mobile image first (POST /admin/uploads/image, folder: banners).',
            'link.regex'         => 'The link must be a page of this shop, starting with "/" (for example /category/laptops).',
        ];
    }
}
