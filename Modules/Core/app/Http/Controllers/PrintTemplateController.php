<?php

declare(strict_types=1);

namespace Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Core\Abstracts\BaseController;
use Modules\Core\Enums\PrintScopeType;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Http\Requests\ResolvePrintTemplateRequest;
use Modules\Core\Http\Requests\StorePrintTemplateRequest;
use Modules\Core\Http\Requests\UpdatePrintTemplateRequest;
use Modules\Core\Http\Requests\UpsertPrintTemplateAssignmentRequest;
use Modules\Core\Services\PrintTemplateResolver;
use Modules\Core\Services\PrintTemplateService;
use Modules\Core\Transformers\PrintTemplateAssignmentResource;
use Modules\Core\Transformers\PrintTemplateResource;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;

class PrintTemplateController extends BaseController
{
    public function __construct(
        private readonly PrintTemplateService $printTemplateService,
        private readonly PrintTemplateResolver $resolver,
    ) {}

    public function catalog(): JsonResponse
    {
        return $this->success($this->printTemplateService->catalog());
    }

    public function resolve(ResolvePrintTemplateRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $branchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;

        if (! empty($validated['document_types']) && is_array($validated['document_types'])) {
            $batch = $this->resolver->resolveBatch(
                $validated['document_types'],
                $branchId,
                $warehouseId,
            );

            return $this->success($batch);
        }

        $resolved = $this->resolver->resolve(
            (string) $validated['document_type'],
            $branchId,
            $warehouseId,
        );

        return $this->success($resolved);
    }

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->printTemplateService->list($request->all());

        return response()->json([
            'success' => true,
            'data' => PrintTemplateResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $printTemplate): JsonResponse
    {
        $model = $this->printTemplateService->findOrFail($printTemplate);

        return $this->success(PrintTemplateResource::make($model)->resolve($request));
    }

    public function store(StorePrintTemplateRequest $request): JsonResponse
    {
        $model = $this->printTemplateService->create($request->validated());

        return $this->created(
            PrintTemplateResource::make($model)->resolve($request),
            'Template cetakan berhasil dibuat.',
        );
    }

    public function update(UpdatePrintTemplateRequest $request, int $printTemplate): JsonResponse
    {
        $model = $this->printTemplateService->update($printTemplate, $request->validated());

        return $this->success(
            PrintTemplateResource::make($model)->resolve($request),
            'Template cetakan berhasil diperbarui.',
        );
    }

    public function duplicate(Request $request, int $printTemplate): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $model = $this->printTemplateService->duplicate(
            $printTemplate,
            isset($validated['name']) ? (string) $validated['name'] : null,
        );

        return $this->created(
            PrintTemplateResource::make($model)->resolve($request),
            'Template cetakan berhasil diduplikasi.',
        );
    }

    public function setDefault(Request $request, int $printTemplate): JsonResponse
    {
        $model = $this->printTemplateService->setDefault($printTemplate);

        return $this->success(
            PrintTemplateResource::make($model)->resolve($request),
            'Template default merchant berhasil diperbarui.',
        );
    }

    public function destroy(int $printTemplate): JsonResponse
    {
        $this->printTemplateService->delete($printTemplate);

        return $this->success(null, 'Template cetakan berhasil dihapus.');
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;
        $templates = $this->printTemplateService->seedDefaultsForMerchant($merchantId);

        return $this->success(
            PrintTemplateResource::collection($templates)->resolve($request),
            'Preset template cetakan default berhasil dimuat.',
        );
    }

    public function listAssignments(Request $request): JsonResponse
    {
        $result = $this->printTemplateService->listAssignments($request->all());

        return $this->success($result);
    }

    public function upsertAssignment(UpsertPrintTemplateAssignmentRequest $request): JsonResponse
    {
        $assignment = $this->printTemplateService->upsertAssignment($request->validated());

        return $this->success(
            PrintTemplateAssignmentResource::make($assignment)->resolve($request),
            'Penugasan template cetakan berhasil disimpan.',
        );
    }

    public function destroyAssignment(int $assignment): JsonResponse
    {
        $this->printTemplateService->deleteAssignment($assignment);

        return $this->success(null, 'Penugasan template cetakan berhasil dilepas.');
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
        ]);

        $merchantId = (int) MerchantContext::getOrFail()->id;
        $file = $validated['logo'];
        $ext = strtolower((string) $file->getClientOriginalExtension() ?: 'png');
        $filename = Str::uuid()->toString().'.'.$ext;
        $directory = "merchants/{$merchantId}/print-logos";

        $path = $file->storeAs($directory, $filename, 'public');
        $baseHost = rtrim($request->getSchemeAndHttpHost(), '/');
        $url = $baseHost !== ''
            ? $baseHost.'/storage/'.ltrim((string) $path, '/')
            : Storage::disk('public')->url($path);

        return $this->created([
            'path' => $path,
            'url' => $url,
        ], 'Logo cetakan berhasil diunggah.');
    }

    public function listSigners(Request $request): JsonResponse
    {
        $merchantId = (int) MerchantContext::getOrFail()->id;
        $baseHost = rtrim($request->getSchemeAndHttpHost(), '/');

        $formatStorageUrl = static function (?string $path) use ($baseHost): ?string {
            if (! $path) {
                return null;
            }
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/storage/')) {
                return $path;
            }

            return $baseHost !== ''
                ? $baseHost.'/storage/'.ltrim($path, '/')
                : Storage::disk('public')->url($path);
        };

        $branches = Branch::query()
            ->where('merchant_id', $merchantId)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_main', 'metadata'])
            ->map(static function (Branch $branch): array {
                $signer = is_array($branch->metadata) ? ($branch->metadata['default_signer'] ?? null) : null;

                return [
                    'scope_type' => 'branch',
                    'scope_id' => (int) $branch->id,
                    'code' => $branch->code,
                    'name' => $branch->name,
                    'is_main' => (bool) $branch->is_main,
                    'default_signer' => is_array($signer) ? [
                        'name' => $signer['name'] ?? null,
                        'title' => $signer['title'] ?? null,
                        'image_url' => $signer['image_url'] ?? null,
                    ] : null,
                ];
            })->values()->all();

        $warehouses = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active', 'metadata'])
            ->map(static function (Warehouse $warehouse): array {
                $signer = is_array($warehouse->metadata) ? ($warehouse->metadata['default_signer'] ?? null) : null;

                return [
                    'scope_type' => 'warehouse',
                    'scope_id' => (int) $warehouse->id,
                    'code' => $warehouse->code,
                    'name' => $warehouse->name,
                    'is_active' => (bool) $warehouse->is_active,
                    'default_signer' => is_array($signer) ? [
                        'name' => $signer['name'] ?? null,
                        'title' => $signer['title'] ?? null,
                        'image_url' => $signer['image_url'] ?? null,
                    ] : null,
                ];
            })->values()->all();

        $staff = User::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'signature_path', 'signature_title'])
            ->map(static function (User $user) use ($formatStorageUrl): array {
                return [
                    'id' => (int) $user->id,
                    'name' => (string) $user->name,
                    'email' => (string) $user->email,
                    'signature_title' => $user->signature_title,
                    'signature_url' => $formatStorageUrl($user->signature_path),
                ];
            })->values()->all();

        return $this->success([
            'branches' => $branches,
            'warehouses' => $warehouses,
            'staff' => $staff,
        ]);
    }

    public function updateLocationSigner(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope_type' => ['required', 'string', Rule::in(PrintScopeType::values())],
            'scope_id' => ['required', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:80'],
            'title' => ['nullable', 'string', 'max:80'],
            'image_url' => ['nullable', 'string', 'max:500'],
        ]);

        $merchantId = (int) MerchantContext::getOrFail()->id;
        $scopeType = (string) $validated['scope_type'];
        $scopeId = (int) $validated['scope_id'];

        $entity = $scopeType === PrintScopeType::Branch->value
            ? Branch::query()->where('merchant_id', $merchantId)->findOrFail($scopeId)
            : Warehouse::query()->where('merchant_id', $merchantId)->findOrFail($scopeId);

        $metadata = is_array($entity->metadata) ? $entity->metadata : [];
        $name = isset($validated['name']) ? trim(strip_tags((string) $validated['name'])) : '';
        $title = isset($validated['title']) ? trim(strip_tags((string) $validated['title'])) : '';
        $imageUrl = isset($validated['image_url']) ? trim((string) $validated['image_url']) : '';

        if ($name === '' && $title === '' && $imageUrl === '') {
            unset($metadata['default_signer']);
        } else {
            $safeUrl = ($imageUrl !== '' && (str_starts_with($imageUrl, '/') || str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')))
                ? $imageUrl
                : null;
            if ($safeUrl !== null) {
                $parsedPath = (string) (parse_url($safeUrl, PHP_URL_PATH) ?: $safeUrl);
                if (preg_match('#/storage/merchants/(\d+)/#', $parsedPath, $matches) === 1 && (int) $matches[1] !== $merchantId) {
                    $safeUrl = null;
                }
            }
            $metadata['default_signer'] = [
                'name' => $name !== '' ? $name : null,
                'title' => $title !== '' ? $title : null,
                'image_url' => $safeUrl,
            ];
        }

        $entity->metadata = $metadata;
        $entity->save();

        return $this->success([
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'default_signer' => $metadata['default_signer'] ?? null,
        ], 'Penanggung jawab (PIC) tanda tangan lokasi berhasil disimpan.');
    }

    public function updateStaffSignature(Request $request, int $user): JsonResponse
    {
        $validated = $request->validate([
            'signature_title' => ['nullable', 'string', 'max:80'],
            'signature' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
            'remove_signature' => ['sometimes', 'boolean'],
        ]);

        $merchantId = (int) MerchantContext::getOrFail()->id;
        /** @var User $staff */
        $staff = User::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($user);

        if (array_key_exists('signature_title', $validated)) {
            $title = trim(strip_tags((string) ($validated['signature_title'] ?? '')));
            $staff->signature_title = $title !== '' ? $title : null;
        }

        if ($request->boolean('remove_signature')) {
            $staff->signature_path = null;
        } elseif ($request->hasFile('signature')) {
            $file = $request->file('signature');
            $ext = strtolower((string) $file->getClientOriginalExtension() ?: 'png');
            $filename = 'user-'.$staff->id.'-'.Str::uuid()->toString().'.'.$ext;
            $directory = "merchants/{$merchantId}/signatures";
            $staff->signature_path = $file->storeAs($directory, $filename, 'public');
        }

        $staff->save();

        $baseHost = rtrim($request->getSchemeAndHttpHost(), '/');
        $signatureUrl = $staff->signature_path
            ? ($baseHost !== '' ? $baseHost.'/storage/'.ltrim((string) $staff->signature_path, '/') : Storage::disk('public')->url($staff->signature_path))
            : null;

        return $this->success([
            'id' => (int) $staff->id,
            'name' => (string) $staff->name,
            'signature_title' => $staff->signature_title,
            'signature_url' => $signatureUrl,
        ], 'Tanda tangan staf berhasil diperbarui.');
    }
}
