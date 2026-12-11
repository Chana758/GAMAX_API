<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CouponResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'code'               => $this->code,
            'description'        => $this->description,
            'type'               => $this->type,
            'value'              => (float) $this->value,
            'max_discount'       => $this->max_discount !== null ? (float) $this->max_discount : null,
            'min_subtotal'       => $this->min_subtotal !== null ? (float) $this->min_subtotal : null,
            'free_shipping'      => $this->free_shipping,
            'starts_at'          => $this->starts_at?->toIso8601String(),
            'ends_at'            => $this->ends_at?->toIso8601String(),
            'usage_limit'        => $this->usage_limit,
            'per_customer_limit' => $this->per_customer_limit,
            'is_active'          => $this->is_active,
            'uses'               => $this->usesCount(),      // orders with this code, cancelled ones left out
            'label'              => $this->label(),          // "10% off (up to $20.00) + free delivery"
            'status'             => $this->status(),         // active | scheduled | expired | used_up | off
            'show_on_home'       => $this->show_on_home,
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
            
        ];
    }
}
