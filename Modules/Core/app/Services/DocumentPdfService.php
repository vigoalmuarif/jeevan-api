<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Helpers\MerchantContext;
use Modules\Operational\Models\Branch;
use Modules\Operational\Models\Warehouse;
use Modules\User\Models\User;

class DocumentPdfService
{
    public function __construct(
        private readonly PrintTemplateResolver $templateResolver,
    ) {}

    /**
     * Render a formal A4/A5 PDF using the merchant/branch/warehouse PrintTemplateResolver.
     *
     * @param  array<string, mixed>  $data
     * @param  array{creator?: ?User, approver?: ?User}  $signers
     */
    public function render(
        string $documentType,
        string $view,
        array $data,
        ?int $branchId = null,
        ?int $warehouseId = null,
        ?array $companyOverride = null,
        array $signers = [],
    ): DomPdf {
        $merchant = MerchantContext::getOrFail();
        $resolved = $this->templateResolver->resolve(
            $documentType,
            $branchId,
            $warehouseId,
            (int) $merchant->id,
        );

        [$paper, $orientation] = $this->mapPaperSize((string) ($resolved['paper_size'] ?? 'a4_portrait'));

        $metadata = is_array($merchant->metadata) ? $merchant->metadata : [];
        $timezone = data_get($metadata, 'timezone') ?: ($merchant->timezone ?: config('app.timezone', 'Asia/Jakarta'));

        $company = array_merge([
            'name' => $merchant->name,
            'address' => $merchant->address ?? null,
            'phone' => $merchant->phone ?? null,
            'email' => $merchant->email ?? null,
            'tax_number' => data_get($metadata, 'purchase.print.tax_number'),
            'footer_note' => 'Dokumen ini dicetak secara otomatis oleh sistem Jeevan.',
        ], $companyOverride ?? []);

        $logoDataUri = $this->resolveStorageImageDataUri(
            (int) $merchant->id,
            (bool) data_get($resolved, 'config.branding.show_logo', false),
            data_get($resolved, 'config.branding.logo_url'),
        );

        $locationPic = $this->resolveLocationDefaultSigner((int) $merchant->id, $branchId, $warehouseId);
        $creatorUser = $signers['creator'] ?? null;
        $approverUser = $signers['approver'] ?? null;

        $rawSignatures = data_get($resolved, 'config.signatures', []);
        $signatures = [];
        if (is_array($rawSignatures)) {
            foreach ($rawSignatures as $slot) {
                if (is_string($slot)) {
                    $signatures[] = [
                        'label' => $slot,
                        'name' => null,
                        'title' => null,
                        'image_data_uri' => null,
                    ];

                    continue;
                }

                if (! is_array($slot) || empty($slot['label'])) {
                    continue;
                }

                $source = (string) ($slot['source'] ?? 'manual');
                $resolvedName = null;
                $resolvedTitle = null;
                $resolvedImagePathOrUrl = null;

                if ($source === 'document_creator' && $creatorUser instanceof User) {
                    $resolvedName = (string) $creatorUser->name;
                    $resolvedTitle = $creatorUser->signature_title ? (string) $creatorUser->signature_title : null;
                    $resolvedImagePathOrUrl = $creatorUser->signature_path ? '/storage/'.ltrim((string) $creatorUser->signature_path, '/') : null;
                } elseif ($source === 'document_approver') {
                    if ($approverUser instanceof User) {
                        $resolvedName = (string) $approverUser->name;
                        $resolvedTitle = $approverUser->signature_title ? (string) $approverUser->signature_title : null;
                        $resolvedImagePathOrUrl = $approverUser->signature_path ? '/storage/'.ltrim((string) $approverUser->signature_path, '/') : null;
                    } elseif ($locationPic !== null) {
                        $resolvedName = $locationPic['name'];
                        $resolvedTitle = $locationPic['title'];
                        $resolvedImagePathOrUrl = $locationPic['image_url'];
                    }
                } elseif ($source === 'location_pic' && $locationPic !== null) {
                    $resolvedName = $locationPic['name'];
                    $resolvedTitle = $locationPic['title'];
                    $resolvedImagePathOrUrl = $locationPic['image_url'];
                } elseif ($source === 'manual') {
                    $resolvedName = ! empty($slot['name']) ? (string) $slot['name'] : null;
                    $resolvedTitle = ! empty($slot['title']) ? (string) $slot['title'] : null;
                    $resolvedImagePathOrUrl = $slot['image_url'] ?? null;
                }

                $signatures[] = [
                    'label' => (string) $slot['label'],
                    'name' => $resolvedName,
                    'title' => $resolvedTitle,
                    'image_data_uri' => $this->resolveStorageImageDataUri(
                        (int) $merchant->id,
                        true,
                        $resolvedImagePathOrUrl,
                    ),
                ];
            }
        }

        return Pdf::loadView($view, array_merge($data, [
            'company' => $company,
            'logoDataUri' => $logoDataUri,
            'resolvedSignatures' => $signatures,
            'printedAt' => now($timezone)->format('d/m/Y H:i'),
            'resolvedTemplate' => $resolved,
            'printConfig' => $resolved['config'] ?? [],
            'paperSize' => $resolved['paper_size'] ?? 'a4_portrait',
            'layoutVariant' => $resolved['layout_variant'] ?? 'classic',
        ]))->setPaper($paper, $orientation);
    }

    /**
     * Resolve logo data URI and dynamic signature slots for any Blade PDF layout (Core or Purchase).
     *
     * @param  array<string, mixed>  $resolved
     * @param  array{creator?: ?User, approver?: ?User}  $signers
     * @return array{logoDataUri: ?string, resolvedSignatures: list<array{label: string, name: ?string, title: ?string, image_data_uri: ?string}>}
     */
    public function resolveVisualAssets(
        int $merchantId,
        array $resolved,
        ?int $branchId = null,
        ?int $warehouseId = null,
        array $signers = [],
    ): array {
        $logoDataUri = $this->resolveStorageImageDataUri(
            $merchantId,
            (bool) data_get($resolved, 'config.branding.show_logo', false),
            data_get($resolved, 'config.branding.logo_url'),
        );

        $locationPic = $this->resolveLocationDefaultSigner($merchantId, $branchId, $warehouseId);
        $creatorUser = $signers['creator'] ?? null;
        $approverUser = $signers['approver'] ?? null;

        $rawSignatures = data_get($resolved, 'config.signatures', []);
        $signatures = [];
        if (is_array($rawSignatures)) {
            foreach ($rawSignatures as $slot) {
                if (is_string($slot)) {
                    $signatures[] = [
                        'label' => $slot,
                        'name' => null,
                        'title' => null,
                        'image_data_uri' => null,
                    ];

                    continue;
                }

                if (! is_array($slot) || empty($slot['label'])) {
                    continue;
                }

                $source = (string) ($slot['source'] ?? 'manual');
                $resolvedName = null;
                $resolvedTitle = null;
                $resolvedImagePathOrUrl = null;

                if ($source === 'document_creator' && $creatorUser instanceof User) {
                    $resolvedName = (string) $creatorUser->name;
                    $resolvedTitle = $creatorUser->signature_title ? (string) $creatorUser->signature_title : null;
                    $resolvedImagePathOrUrl = $creatorUser->signature_path ? '/storage/'.ltrim((string) $creatorUser->signature_path, '/') : null;
                } elseif ($source === 'document_approver') {
                    if ($approverUser instanceof User) {
                        $resolvedName = (string) $approverUser->name;
                        $resolvedTitle = $approverUser->signature_title ? (string) $approverUser->signature_title : null;
                        $resolvedImagePathOrUrl = $approverUser->signature_path ? '/storage/'.ltrim((string) $approverUser->signature_path, '/') : null;
                    } elseif ($locationPic !== null) {
                        $resolvedName = $locationPic['name'];
                        $resolvedTitle = $locationPic['title'];
                        $resolvedImagePathOrUrl = $locationPic['image_url'];
                    }
                } elseif ($source === 'location_pic' && $locationPic !== null) {
                    $resolvedName = $locationPic['name'];
                    $resolvedTitle = $locationPic['title'];
                    $resolvedImagePathOrUrl = $locationPic['image_url'];
                } elseif ($source === 'manual') {
                    $resolvedName = ! empty($slot['name']) ? (string) $slot['name'] : null;
                    $resolvedTitle = ! empty($slot['title']) ? (string) $slot['title'] : null;
                    $resolvedImagePathOrUrl = $slot['image_url'] ?? null;
                }

                $signatures[] = [
                    'label' => (string) $slot['label'],
                    'name' => $resolvedName,
                    'title' => $resolvedTitle,
                    'image_data_uri' => $this->resolveStorageImageDataUri(
                        $merchantId,
                        true,
                        $resolvedImagePathOrUrl,
                    ),
                ];
            }
        }

        return [
            'logoDataUri' => $logoDataUri,
            'resolvedSignatures' => $signatures,
        ];
    }

    public function toResponse(DomPdf $pdf, string $filename, bool $download = false): Response
    {
        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    public function safeFilename(string $prefix, string $documentNumber): string
    {
        $safe = preg_replace('/[^A-Za-z0-9\-_]/', '-', $documentNumber) ?: $prefix;

        return "{$safe}.pdf";
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function mapPaperSize(string $paperSize): array
    {
        return match ($paperSize) {
            'a4_landscape' => ['a4', 'landscape'],
            'a5_portrait' => ['a5', 'portrait'],
            'a5_landscape' => ['a5', 'landscape'],
            default => ['a4', 'portrait'],
        };
    }

    /**
     * Resolve location PIC default signer from Warehouse (priority) or Branch metadata.
     *
     * @return array{name: ?string, title: ?string, image_url: ?string}|null
     */
    private function resolveLocationDefaultSigner(int $merchantId, ?int $branchId, ?int $warehouseId): ?array
    {
        if ($warehouseId !== null && $warehouseId > 0) {
            $wh = Warehouse::query()
                ->where('merchant_id', $merchantId)
                ->find($warehouseId, ['id', 'metadata']);
            $signer = is_array($wh?->metadata) ? ($wh->metadata['default_signer'] ?? null) : null;
            if (is_array($signer) && (! empty($signer['name']) || ! empty($signer['image_url']))) {
                return [
                    'name' => ! empty($signer['name']) ? (string) $signer['name'] : null,
                    'title' => ! empty($signer['title']) ? (string) $signer['title'] : null,
                    'image_url' => ! empty($signer['image_url']) ? (string) $signer['image_url'] : null,
                ];
            }
        }

        if ($branchId !== null && $branchId > 0) {
            $br = Branch::query()
                ->where('merchant_id', $merchantId)
                ->find($branchId, ['id', 'metadata']);
            $signer = is_array($br?->metadata) ? ($br->metadata['default_signer'] ?? null) : null;
            if (is_array($signer) && (! empty($signer['name']) || ! empty($signer['image_url']))) {
                return [
                    'name' => ! empty($signer['name']) ? (string) $signer['name'] : null,
                    'title' => ! empty($signer['title']) ? (string) $signer['title'] : null,
                    'image_url' => ! empty($signer['image_url']) ? (string) $signer['image_url'] : null,
                ];
            }
        }

        return null;
    }

    /**
     * Safely resolve a merchant-owned public storage image (logo or signature) into an inline base64 data URI for DomPDF.
     */
    private function resolveStorageImageDataUri(int $merchantId, bool $enabled, mixed $imageUrl): ?string
    {
        if (! $enabled || ! is_string($imageUrl) || trim($imageUrl) === '') {
            return null;
        }

        $parsedPath = (string) (parse_url($imageUrl, PHP_URL_PATH) ?: $imageUrl);
        $prefix = '/storage/';
        if (! str_starts_with($parsedPath, $prefix)) {
            return null;
        }

        $relativePath = ltrim(substr($parsedPath, strlen($prefix)), '/');
        $expectedPrefix = "merchants/{$merchantId}/";
        if (! str_starts_with($relativePath, $expectedPrefix) || str_contains($relativePath, '..')) {
            return null;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($relativePath)) {
            return null;
        }

        $bytes = $disk->get($relativePath);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
