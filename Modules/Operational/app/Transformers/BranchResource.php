<?php

namespace Modules\Operational\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class BranchResource extends JsonResource
{
    public function toArray($request): array
    {
        $physicalWarehousesCount = $this->physical_warehouses_count
            ?? ($this->relationLoaded('warehouses')
                ? $this->warehouses->filter(fn ($w) => ! (bool) ($w->is_system_outlet ?? false))->count()
                : null);

        $posStockSource = 'outlet';
        if ($this->relationLoaded('mainWarehouse') && $this->mainWarehouse) {
            $posStockSource = (bool) ($this->mainWarehouse->is_system_outlet ?? true)
                ? 'outlet'
                : 'warehouse';
        } elseif ($this->relationLoaded('warehouses') && $this->primary_warehouse_id) {
            $primaryWh = $this->warehouses->firstWhere('id', $this->primary_warehouse_id);
            if ($primaryWh && ! (bool) ($primaryWh->is_system_outlet ?? true)) {
                $posStockSource = 'warehouse';
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'slug' => $this->slug,
            'email' => $this->email,
            'phone' => $this->phone,
            'receipt_header' => $this->receipt_header,
            'receipt_footer' => $this->receipt_footer,
            'is_main' => $this->is_main,
            'is_active' => $this->is_active,
            'region_id' => $this->region_id,
            'primary_warehouse_id' => $this->primary_warehouse_id,
            'pos_stock_source' => $posStockSource,
            'region' => $this->whenLoaded('region', function () {
                return $this->region ? [
                    'id' => $this->region->id,
                    'name' => $this->region->name,
                    'code' => $this->region->code,
                    'type' => $this->region->type,
                ] : null;
            }),
            'address' => [
                'street' => $this->address,
                'postal_code' => $this->postal_code,
                'village' => $this->whenLoaded('village'),
                'district' => $this->whenLoaded('district'),
                'regency' => $this->whenLoaded('regency'),
                'province' => $this->whenLoaded('province'),
            ],
            'warehouses_count' => $this->whenCounted('warehouses'),
            'physical_warehouses_count' => $this->when(
                $physicalWarehousesCount !== null,
                fn () => (int) $physicalWarehousesCount
            ),
            'main_warehouse' => $this->whenLoaded('mainWarehouse', fn () => $this->mainWarehouse ? [
                'id' => $this->mainWarehouse->id,
                'name' => $this->mainWarehouse->name,
                'code' => $this->mainWarehouse->code,
                'type' => $this->mainWarehouse->type ?? 'storage',
                'is_system_outlet' => (bool) ($this->mainWarehouse->is_system_outlet ?? false),
            ] : null),
            'warehouses' => $this->whenLoaded(
                'warehouses',
                fn () => WarehouseResource::collection($this->warehouses)
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
