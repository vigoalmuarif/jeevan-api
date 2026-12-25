<?php

namespace Modules\Permission\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class RoleResource extends JsonResource
{
    public function toArray($request): array
    {
        $isOwner = $this->name === 'owner';
        $permNames = $this->relationLoaded('permissions')
            ? $this->permissions->pluck('name')->all()
            : [];
        $canUsePos = $isOwner
            || count(array_intersect($permNames, ['sales.create', 'sales.void', 'sales.shift.manage'])) > 0;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'display_name' => $this->display_name,
            'description' => $this->description,
            'is_default' => (bool) $this->is_default,
            'is_owner' => $isOwner,
            'can_use_pos' => $canUsePos,
            'users_count' => isset($this->users_count) ? (int) $this->users_count : null,
            'permissions_count' => isset($this->permissions_count)
                ? (int) $this->permissions_count
                : ($this->relationLoaded('permissions') ? $this->permissions->count() : null),
            'permissions' => PermissionResource::collection(
                $this->whenLoaded('permissions')
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
