<?php

namespace Modules\User\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Merchant\Transformers\MerchantResource;
use Modules\Operational\Transformers\BranchResource;
use Modules\Permission\Transformers\RoleResource;
use Modules\User\Services\SingleSessionService;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar' => $this->avatar,
            'is_active' => (bool) $this->is_active,
            'is_all_branches' => (bool) $this->is_all_branches,
            'pos_pin_enabled' => (bool) $this->pos_pin_enabled,
            'has_pos_pin' => $this->hasPosPin(),
            'can_use_pos' => $this->canUsePos(),
            'pos_pin_updated_at' => $this->pos_pin_updated_at?->toISOString(),
            'merchant' => $this->whenLoaded('merchant',
                fn () => new MerchantResource($this->merchant)
            ),
            'role' => $this->whenLoaded('roles', function () {
                $role = $this->roles->first();

                return $role ? new RoleResource($role) : null;
            }),
            'branches' => $this->whenLoaded('branches', fn () => $this->branches->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'code' => $b->code ?? null,
            ])->values()),
            'warehouses' => $this->whenLoaded('warehouses', fn () => $this->warehouses->map(fn ($w) => [
                'id' => $w->id,
                'name' => $w->name,
                'code' => $w->code ?? null,
                'type' => $w->type ?? 'storage',
                'is_system_outlet' => (bool) ($w->is_system_outlet ?? false),
            ])->values()),
            'active_branch' => $this->is_all_branches
                ? $this->whenLoaded('merchant.mainBranch',
                    fn () => new BranchResource($this->merchant->main_branch))
                : $this->whenLoaded('currentActiveBranch',
                    fn () => $this->currentActiveBranch ? new BranchResource($this->currentActiveBranch) : null),
            'has_active_session' => SingleSessionService::hasLiveSession($this->active_session_id ?? null),
            'active_session_started_at' => $this->active_session_started_at?->toISOString(),
            'active_session_ip' => $this->active_session_ip ?? null,
            'last_login_at' => $this->last_login_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
