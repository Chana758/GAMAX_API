<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'email'      => $this->email,
            'phone'      => $this->phone,
            'avatar'     => $this->avatar,
            'is_active'  => $this->is_active,
            'email_verified' => $this->email_verified_at !== null,
            'roles'      => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')),
            // Admin menu: what this staff member may do (permissions of their role). Empty for customers.
            'permissions' => $this->whenLoaded('roles', fn () => $this->roles->whereIn('name', ['admin', 'staff'])->isNotEmpty()
                ? $this->getAllPermissions()->pluck('name')->sort()->values()
                : []),
            'created_at' => $this->created_at,
        ];
    }
}