<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Enums\PrintLayoutVariant;
use Modules\Core\Enums\PrintScopeType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\PrintTemplate;
use Modules\Core\Models\PrintTemplateAssignment;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;

class PrintTemplateResolver
{
    public function __construct(
        private readonly PrintTemplateConfigSanitizer $sanitizer,
    ) {}

    /**
     * Resolve effective print template & merged config for a document type and optional location.
     *
     * Priority:
     * 1. Explicit warehouse assignment (if warehouseId belongs to merchant)
     * 2. Explicit branch assignment (if branchId belongs to merchant)
     * 3. Merchant default active template
     * 4. System built-in preset
     *
     * @return array<string, mixed>
     */
    public function resolve(
        string $documentType,
        ?int $branchId = null,
        ?int $warehouseId = null,
        ?int $merchantId = null,
    ): array {
        $docEnum = PrintDocumentType::tryFrom($documentType);
        if ($docEnum === null) {
            throw ValidationException::withMessages([
                'document_type' => ['Jenis dokumen cetakan tidak valid.'],
            ]);
        }

        $resolvedMerchantId = $merchantId ?? (int) MerchantContext::getOrFail()->id;

        $validWarehouseId = $this->validateWarehouseOwnership($resolvedMerchantId, $warehouseId);
        $validBranchId = $this->validateBranchOwnership($resolvedMerchantId, $branchId);

        $assignment = $this->findAssignment($resolvedMerchantId, $docEnum->value, $validWarehouseId, $validBranchId);

        if ($assignment !== null && $assignment->template !== null && $assignment->template->is_active) {
            $template = $assignment->template;
            $source = $assignment->scope_type === PrintScopeType::Warehouse->value
                ? 'warehouse_assignment'
                : 'branch_assignment';

            return [
                'document_type' => $docEnum->value,
                'document_type_label' => $docEnum->label(),
                'source' => $source,
                'template_id' => (int) $template->id,
                'template_name' => (string) $template->name,
                'assignment_id' => (int) $assignment->id,
                'scope_type' => (string) $assignment->scope_type,
                'scope_id' => (int) $assignment->scope_id,
                'paper_size' => (string) $template->paper_size,
                'layout_variant' => (string) $template->layout_variant,
                'config' => $this->sanitizer->mergeWithDefaults(
                    $docEnum,
                    $template->config,
                    $assignment->overrides,
                ),
            ];
        }

        $merchantDefault = PrintTemplate::query()
            ->where('merchant_id', $resolvedMerchantId)
            ->where('document_type', $docEnum->value)
            ->where('is_default', true)
            ->where('is_active', true)
            ->first();

        if ($merchantDefault !== null) {
            return [
                'document_type' => $docEnum->value,
                'document_type_label' => $docEnum->label(),
                'source' => 'merchant_default',
                'template_id' => (int) $merchantDefault->id,
                'template_name' => (string) $merchantDefault->name,
                'assignment_id' => null,
                'scope_type' => null,
                'scope_id' => null,
                'paper_size' => (string) $merchantDefault->paper_size,
                'layout_variant' => (string) $merchantDefault->layout_variant,
                'config' => $this->sanitizer->mergeWithDefaults(
                    $docEnum,
                    $merchantDefault->config,
                ),
            ];
        }

        return [
            'document_type' => $docEnum->value,
            'document_type_label' => $docEnum->label(),
            'source' => 'system_default',
            'template_id' => null,
            'template_name' => $docEnum->label().' (Default Sistem)',
            'assignment_id' => null,
            'scope_type' => null,
            'scope_id' => null,
            'paper_size' => $docEnum->defaultPaperSize()->value,
            'layout_variant' => PrintLayoutVariant::Classic->value,
            'config' => $docEnum->defaultConfig(),
        ];
    }

    /**
     * Resolve multiple document types in a single call (e.g., POS boot).
     *
     * @param  list<string>  $documentTypes
     * @return array<string, array<string, mixed>>
     */
    public function resolveBatch(
        array $documentTypes,
        ?int $branchId = null,
        ?int $warehouseId = null,
        ?int $merchantId = null,
    ): array {
        $resolved = [];
        foreach (array_unique($documentTypes) as $type) {
            $resolved[$type] = $this->resolve($type, $branchId, $warehouseId, $merchantId);
        }

        return $resolved;
    }

    private function findAssignment(
        int $merchantId,
        string $documentType,
        ?int $warehouseId,
        ?int $branchId,
    ): ?PrintTemplateAssignment {
        if ($warehouseId !== null) {
            $warehouseAssignment = PrintTemplateAssignment::query()
                ->with('template')
                ->where('merchant_id', $merchantId)
                ->where('document_type', $documentType)
                ->where('scope_type', PrintScopeType::Warehouse->value)
                ->where('scope_id', $warehouseId)
                ->first();

            if ($warehouseAssignment !== null && $warehouseAssignment->template !== null && $warehouseAssignment->template->is_active) {
                return $warehouseAssignment;
            }
        }

        if ($branchId !== null) {
            $branchAssignment = PrintTemplateAssignment::query()
                ->with('template')
                ->where('merchant_id', $merchantId)
                ->where('document_type', $documentType)
                ->where('scope_type', PrintScopeType::Branch->value)
                ->where('scope_id', $branchId)
                ->first();

            if ($branchAssignment !== null && $branchAssignment->template !== null && $branchAssignment->template->is_active) {
                return $branchAssignment;
            }
        }

        return null;
    }

    private function validateWarehouseOwnership(int $merchantId, ?int $warehouseId): ?int
    {
        if ($warehouseId === null || $warehouseId <= 0) {
            return null;
        }

        $exists = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->whereKey($warehouseId)
            ->exists();

        return $exists ? $warehouseId : null;
    }

    private function validateBranchOwnership(int $merchantId, ?int $branchId): ?int
    {
        if ($branchId === null || $branchId <= 0) {
            return null;
        }

        $exists = Branch::query()
            ->where('merchant_id', $merchantId)
            ->whereKey($branchId)
            ->exists();

        return $exists ? $branchId : null;
    }
}
