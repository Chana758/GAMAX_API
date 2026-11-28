<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BannerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'title'        => $this->title,
            'subtitle'     => $this->subtitle,
            'badge'        => $this->badge,
            'button_text'  => $this->button_text,
            'link'         => $this->link,
            'image'        => $this->image,
            'mobile_image' => $this->mobile_image,
            'sort_order'   => $this->sort_order,
            'is_active'    => $this->is_active,
            'starts_at'    => $this->starts_at?->toIso8601String(),
            'ends_at'      => $this->ends_at?->toIso8601String(),
            'status'       => $this->status(), // live | scheduled | ended | hidden
            'updated_at'   => $this->updated_at?->toIso8601String(),
        ];
    }
}
