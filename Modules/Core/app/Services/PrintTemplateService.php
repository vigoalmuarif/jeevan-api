<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Enums\PrintDocumentType;
use Modules\Core\Enums\PrintLayoutVariant;
use Modules\Core\Enums\PrintPaperSize;
use Modules\Core\Enums\PrintScopeType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Models\PrintTemplate;
use Modules\Core\Models\PrintTemplateAssignment;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;

class PrintTemplateService
{
    public function __construct(
        private readonly PrintTemplateConfigSanitizer $sanitizer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function catalog(): array
    {
        return [
            'document_types' => PrintDocumentType::catalog(),
            'paper_sizes' => PrintPaperSize::options(),
            'layout_variants' => PrintLayoutVariant::options(),
            'scope_types' => array_map(
                static fn (PrintScopeType $scope): array => [
                    'value' => $scope->value,
                    'label' => $scope->label(),
                ],
                PrintScopeType::cases(),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters = []): LengthAwarePaginator
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));

        $query = PrintTemplate::query()
            ->where('merchant_id', $merchantId)
            ->withCount('assignments');

        if (! empty($filters['document_type'])) {
            $query->where('document_type', (string) $filters['document_type']);
        }

        if (! empty($filters['category'])) {
            $category = (string) $filters['category'];
            $matchingTypes = array_values(array_map(
                static fn (PrintDocumentType $type): string => $type->value,
                array_filter(
                    PrintDocumentType::cases(),
                    static fn (PrintDocumentType $type): bool => $type->category() === $category,
                ),
            ));

            if ($matchingTypes === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('document_type', $matchingTypes);
            }
        }

        if (! empty($filters['paper_size'])) {
            $query->where('paper_size', (string) $filters['paper_size']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($sub) use ($search): void {
                $sub->where('name', 'like', "%{$search}%")
                    ->orWhere('document_type', 'like', "%{$search}%");
            });
        }

        return $query
            ->orderBy('document_type')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->paginate($perPage);
    }

    public function findOrFail(int $id): PrintTemplate
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        return PrintTemplate::query()
            ->where('merchant_id', $merchantId)
            ->withCount('assignments')
            ->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): PrintTemplate
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;
        $docType = PrintDocumentType::from((string) $data['document_type']);
        $paperSize = (string) $data['paper_size'];
        $this->assertPaperSizeAllowed($docType, $paperSize);

        $sanitizedConfig = $this->sanitizer->sanitizePartial($data['config'] ?? []);

        return DB::transaction(function () use ($merchantId, $docType, $data, $paperSize, $sanitizedConfig): PrintTemplate {
            $hasExisting = PrintTemplate::query()
                ->where('merchant_id', $merchantId)
                ->where('document_type', $docType->value)
                ->lockForUpdate()
                ->exists();

            $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
            $isDefault = array_key_exists('is_default', $data)
                ? (bool) $data['is_default']
                : (! $hasExisting && $isActive);

            if ($isDefault && ! $isActive) {
                throw ValidationException::withMessages([
                    'is_default' => ['Template nonaktif tidak dapat dijadikan default merchant.'],
                ]);
            }

            if ($isDefault) {
                PrintTemplate::query()
                    ->where('merchant_id', $merchantId)
                    ->where('document_type', $docType->value)
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }

            $template = new PrintTemplate;
            $template->merchant_id = $merchantId;
            $template->document_type = $docType->value;
            $template->name = trim((string) $data['name']);
            $template->paper_size = $paperSize;
            $template->layout_variant = (string) ($data['layout_variant'] ?? PrintLayoutVariant::Classic->value);
            $template->config = $sanitizedConfig;
            $template->is_default = $isDefault;
            $template->is_active = $isActive;
            $template->save();

            return $template->loadCount('assignments');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): PrintTemplate
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        return DB::transaction(function () use ($merchantId, $id, $data): PrintTemplate {
            /** @var PrintTemplate $template */
            $template = PrintTemplate::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $docType = PrintDocumentType::from((string) $template->document_type);

            if (array_key_exists('paper_size', $data)) {
                $paperSize = (string) $data['paper_size'];
                $this->assertPaperSizeAllowed($docType, $paperSize);
                $template->paper_size = $paperSize;
            }

            if (array_key_exists('name', $data)) {
                $template->name = trim((string) $data['name']);
            }

            if (array_key_exists('layout_variant', $data)) {
                $template->layout_variant = (string) $data['layout_variant'];
            }

            if (array_key_exists('config', $data)) {
                $template->config = $this->sanitizer->sanitizePartial(
                    is_array($data['config']) ? $data['config'] : [],
                );
            }

            if (array_key_exists('is_active', $data)) {
                $template->is_active = (bool) $data['is_active'];
            }

            if (array_key_exists('is_default', $data)) {
                $wantDefault = (bool) $data['is_default'];
                if ($wantDefault && ! $template->is_active) {
                    throw ValidationException::withMessages([
                        'is_default' => ['Template nonaktif tidak dapat dijadikan default merchant.'],
                    ]);
                }

                if ($wantDefault) {
                    PrintTemplate::query()
                        ->where('merchant_id', $merchantId)
                        ->where('document_type', $template->document_type)
                        ->where('id', '!=', $template->id)
                        ->where('is_default', true)
                        ->update(['is_default' => false]);
                }

                $template->is_default = $wantDefault;
            } elseif (! $template->is_active && $template->is_default) {
                $template->is_default = false;
            }

            $template->save();

            return $template->loadCount('assignments');
        });
    }

    public function duplicate(int $id, ?string $name = null): PrintTemplate
    {
        $source = $this->findOrFail($id);
        $copyName = $name !== null && trim($name) !== ''
            ? trim($name)
            : mb_substr($source->name.' (Salinan)', 0, 120);

        return $this->create([
            'document_type' => $source->document_type,
            'name' => $copyName,
            'paper_size' => $source->paper_size,
            'layout_variant' => $source->layout_variant,
            'config' => $source->config ?? [],
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    public function setDefault(int $id): PrintTemplate
    {
        return $this->update($id, ['is_default' => true]);
    }

    public function delete(int $id): void
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        DB::transaction(function () use ($merchantId, $id): void {
            /** @var PrintTemplate $template */
            $template = PrintTemplate::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $assignedCount = PrintTemplateAssignment::query()
                ->where('merchant_id', $merchantId)
                ->where('print_template_id', $template->id)
                ->count();

            if ($assignedCount > 0) {
                throw ValidationException::withMessages([
                    'print_template_id' => [
                        "Template masih ditugaskan pada {$assignedCount} cabang/gudang. Lepaskan penugasan terlebih dahulu sebelum menghapus.",
                    ],
                ]);
            }

            $template->is_default = false;
            $template->save();
            $template->delete();
        });
    }

    /**
     * Idempotently seed core default print templates for a merchant.
     *
     * @return Collection<int, PrintTemplate>
     */
    public function seedDefaultsForMerchant(int $merchantId): Collection
    {
        $coreTypes = [
            PrintDocumentType::PosReceipt,
            PrintDocumentType::PosPrebill,
            PrintDocumentType::PosKot,
            PrintDocumentType::PosInvoice,
            PrintDocumentType::SalesReturn,
            PrintDocumentType::ShiftReport,
            PrintDocumentType::PurchaseOrder,
            PrintDocumentType::GoodsReceipt,
            PrintDocumentType::StockTransfer,
            PrintDocumentType::StockOpname,
            PrintDocumentType::CashVoucher,
            PrintDocumentType::BarcodeLabel,
        ];

        return DB::transaction(function () use ($merchantId, $coreTypes): Collection {
            $existingTypes = PrintTemplate::query()
                ->where('merchant_id', $merchantId)
                ->pluck('document_type')
                ->all();

            foreach ($coreTypes as $docType) {
                if (in_array($docType->value, $existingTypes, true)) {
                    continue;
                }

                $template = new PrintTemplate;
                $template->merchant_id = $merchantId;
                $template->document_type = $docType->value;
                $template->name = $docType->label().' — Standar';
                $template->paper_size = $docType->defaultPaperSize()->value;
                $template->layout_variant = PrintLayoutVariant::Classic->value;
                $template->config = $docType->defaultConfig();
                $template->is_default = true;
                $template->is_active = true;
                $template->save();
            }

            return PrintTemplate::query()
                ->where('merchant_id', $merchantId)
                ->withCount('assignments')
                ->orderBy('document_type')
                ->orderByDesc('is_default')
                ->get();
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: list<array<string, mixed>>, branches: list<array<string, mixed>>, warehouses: list<array<string, mixed>>}
     */
    public function listAssignments(array $filters = []): array
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        $query = PrintTemplateAssignment::query()
            ->with('template')
            ->where('merchant_id', $merchantId);

        if (! empty($filters['document_type'])) {
            $query->where('document_type', (string) $filters['document_type']);
        }

        if (! empty($filters['scope_type'])) {
            $query->where('scope_type', (string) $filters['scope_type']);
        }

        if (! empty($filters['scope_id'])) {
            $query->where('scope_id', (int) $filters['scope_id']);
        }

        $assignments = $query
            ->orderBy('scope_type')
            ->orderBy('scope_id')
            ->orderBy('document_type')
            ->get();

        $branches = Branch::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_main']);

        $warehouses = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active']);

        $branchMap = $branches->keyBy('id');
        $warehouseMap = $warehouses->keyBy('id');

        $items = $assignments->map(function (PrintTemplateAssignment $assignment) use ($branchMap, $warehouseMap): array {
            $scopeEntity = $assignment->scope_type === PrintScopeType::Branch->value
                ? $branchMap->get($assignment->scope_id)
                : $warehouseMap->get($assignment->scope_id);

            $docEnum = PrintDocumentType::tryFrom((string) $assignment->document_type);

            return [
                'id' => (int) $assignment->id,
                'document_type' => (string) $assignment->document_type,
                'document_type_label' => $docEnum?->label() ?? (string) $assignment->document_type,
                'scope_type' => (string) $assignment->scope_type,
                'scope_id' => (int) $assignment->scope_id,
                'scope_name' => $scopeEntity?->name,
                'scope_code' => $scopeEntity?->code,
                'print_template_id' => (int) $assignment->print_template_id,
                'template_name' => $assignment->template?->name,
                'paper_size' => $assignment->template?->paper_size,
                'layout_variant' => $assignment->template?->layout_variant,
                'overrides' => $assignment->overrides ?? [],
                'updated_at' => $assignment->updated_at?->toIso8601String(),
            ];
        })->values()->all();

        return [
            'items' => $items,
            'branches' => $branches->map(static fn (Branch $b): array => [
                'id' => (int) $b->id,
                'code' => $b->code,
                'name' => $b->name,
                'is_main' => (bool) $b->is_main,
            ])->values()->all(),
            'warehouses' => $warehouses->map(static fn (Warehouse $w): array => [
                'id' => (int) $w->id,
                'code' => $w->code,
                'name' => $w->name,
                'is_active' => (bool) $w->is_active,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function upsertAssignment(array $data): PrintTemplateAssignment
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;
        $scopeType = PrintScopeType::from((string) $data['scope_type']);
        $scopeId = (int) $data['scope_id'];
        $documentType = PrintDocumentType::from((string) $data['document_type']);
        $templateId = (int) $data['print_template_id'];

        $this->assertScopeOwnedByMerchant($merchantId, $scopeType, $scopeId);

        /** @var PrintTemplate|null $template */
        $template = PrintTemplate::query()
            ->where('merchant_id', $merchantId)
            ->whereKey($templateId)
            ->first();

        if ($template === null) {
            throw ValidationException::withMessages([
                'print_template_id' => ['Template cetakan tidak ditemukan untuk merchant aktif.'],
            ]);
        }

        if ($template->document_type !== $documentType->value) {
            throw ValidationException::withMessages([
                'print_template_id' => ['Jenis dokumen pada template tidak sesuai dengan dokumen yang ditugaskan.'],
            ]);
        }

        if (! $template->is_active) {
            throw ValidationException::withMessages([
                'print_template_id' => ['Template nonaktif tidak dapat ditugaskan ke cabang atau gudang.'],
            ]);
        }

        $sanitizedOverrides = $this->sanitizer->sanitizePartial($data['overrides'] ?? []);

        return DB::transaction(function () use ($merchantId, $documentType, $scopeType, $scopeId, $template, $sanitizedOverrides): PrintTemplateAssignment {
            $assignment = PrintTemplateAssignment::query()
                ->where('merchant_id', $merchantId)
                ->where('document_type', $documentType->value)
                ->where('scope_type', $scopeType->value)
                ->where('scope_id', $scopeId)
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                $assignment = new PrintTemplateAssignment;
                $assignment->merchant_id = $merchantId;
                $assignment->document_type = $documentType->value;
                $assignment->scope_type = $scopeType->value;
                $assignment->scope_id = $scopeId;
            }

            $assignment->print_template_id = (int) $template->id;
            $assignment->overrides = $sanitizedOverrides;
            $assignment->save();

            return $assignment->load('template');
        });
    }

    public function deleteAssignment(int $id): void
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;

        $assignment = PrintTemplateAssignment::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        $assignment->delete();
    }

    private function assertPaperSizeAllowed(PrintDocumentType $docType, string $paperSize): void
    {
        $allowed = array_map(
            static fn (PrintPaperSize $size): string => $size->value,
            $docType->allowedPaperSizes(),
        );

        if (! in_array($paperSize, $allowed, true)) {
            throw ValidationException::withMessages([
                'paper_size' => [
                    "Ukuran kertas '{$paperSize}' tidak didukung untuk dokumen {$docType->label()}.",
                ],
            ]);
        }
    }

    private function assertScopeOwnedByMerchant(int $merchantId, PrintScopeType $scopeType, int $scopeId): void
    {
        $exists = match ($scopeType) {
            PrintScopeType::Branch => Branch::query()
                ->where('merchant_id', $merchantId)
                ->whereKey($scopeId)
                ->exists(),
            PrintScopeType::Warehouse => Warehouse::query()
                ->where('merchant_id', $merchantId)
                ->whereKey($scopeId)
                ->exists(),
        };

        if (! $exists) {
            $label = $scopeType === PrintScopeType::Branch ? 'Cabang' : 'Gudang';
            throw ValidationException::withMessages([
                'scope_id' => ["{$label} tidak ditemukan untuk merchant aktif."],
            ]);
        }
    }
}
