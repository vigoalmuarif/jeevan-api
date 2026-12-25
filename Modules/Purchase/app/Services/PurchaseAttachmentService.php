<?php

namespace Modules\Purchase\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mengelola lampiran bukti transaksi pembelian (PR, Surat Jalan, Faktur Supplier, Bukti Transfer).
 * File disimpan di disk privat (`local`) dan seluruh akses diproteksi oleh MerchantContext.
 */
class PurchaseAttachmentService
{
    /** @var array<string, string> */
    public const DOCUMENT_TABLES = [
        'purchase_request' => 'purchase_requests',
        'purchase_order' => 'purchase_orders',
        'goods_receipt' => 'goods_receipts',
        'purchase_invoice' => 'purchase_invoices',
        'purchase_payment' => 'purchase_payments',
        'purchase_return' => 'purchase_returns',
    ];

    /** @var array<string, array{view: list<string>, upload: list<string>, delete: list<string>}> */
    public const DOCUMENT_PERMISSIONS = [
        'purchase_request' => [
            'view' => ['purchase.request.view'],
            'upload' => ['purchase.request.create', 'purchase.request.update'],
            'delete' => ['purchase.request.update', 'purchase.request.delete'],
        ],
        'purchase_order' => [
            'view' => ['purchase.order.view'],
            'upload' => ['purchase.order.create', 'purchase.order.update'],
            'delete' => ['purchase.order.update', 'purchase.order.delete'],
        ],
        'goods_receipt' => [
            'view' => ['purchase.receipt.view'],
            'upload' => ['purchase.receipt.create', 'purchase.receipt.update'],
            'delete' => ['purchase.receipt.update', 'purchase.receipt.delete'],
        ],
        'purchase_invoice' => [
            'view' => ['purchase.invoice.view'],
            'upload' => ['purchase.invoice.create', 'purchase.invoice.update'],
            'delete' => ['purchase.invoice.update', 'purchase.invoice.delete'],
        ],
        'purchase_payment' => [
            'view' => ['purchase.payment.view'],
            'upload' => ['purchase.payment.create'],
            'delete' => ['purchase.payment.void'],
        ],
        'purchase_return' => [
            'view' => ['purchase.return.view'],
            'upload' => ['purchase.return.create', 'purchase.return.update'],
            'delete' => ['purchase.return.update', 'purchase.return.delete'],
        ],
    ];

    private const DISK = 'local';

    public function list(string $documentType, int $documentId): Collection
    {
        $merchantId = $this->requireMerchant();
        $this->assertDocumentPermission($documentType, 'view');
        $this->assertDocumentBelongsToMerchant($documentType, $documentId, $merchantId);

        return DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('document_type', $documentType)
            ->where('document_id', $documentId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get([
                'id',
                'document_type',
                'document_id',
                'label',
                'original_name',
                'mime_type',
                'size_bytes',
                'uploaded_by',
                'created_at',
            ]);
    }

    public function upload(string $documentType, int $documentId, UploadedFile $file, ?string $label = null): object
    {
        $merchantId = $this->requireMerchant();
        $this->assertDocumentPermission($documentType, 'upload');
        $this->assertDocumentBelongsToMerchant($documentType, $documentId, $merchantId);
        $this->assertDocumentMutableForAttachment($documentType, $documentId, $merchantId, 'upload');

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $directory = "purchase-attachments/merchant-{$merchantId}/{$documentType}/{$documentId}";
        $storedName = Str::uuid()->toString().'.'.$extension;
        $path = $file->storeAs($directory, $storedName, self::DISK);

        if (! $path) {
            throw new PurchaseRuleException('Gagal menyimpan file lampiran.');
        }

        $id = DB::table('purchase_attachments')->insertGetId([
            'merchant_id' => $merchantId,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'label' => $label ? trim($label) : null,
            'original_name' => $file->getClientOriginalName(),
            'disk' => self::DISK,
            'path' => $path,
            'mime_type' => $file->getClientMimeType() ?: 'application/octet-stream',
            'size_bytes' => (int) $file->getSize(),
            'uploaded_by' => auth('merchant')->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('purchase_attachments')
            ->where('id', $id)
            ->first([
                'id',
                'document_type',
                'document_id',
                'label',
                'original_name',
                'mime_type',
                'size_bytes',
                'uploaded_by',
                'created_at',
            ]);
    }

    public function download(int $attachmentId): StreamedResponse
    {
        $merchantId = $this->requireMerchant();

        $attachment = DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->first();

        abort_unless($attachment, 404, 'Lampiran tidak ditemukan.');
        $this->assertDocumentPermission((string) $attachment->document_type, 'view');
        $this->assertDocumentBranchAccessible((string) $attachment->document_type, (int) $attachment->document_id, $merchantId);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404, 'File lampiran tidak ditemukan di penyimpanan.');

        return Storage::disk($attachment->disk)->download(
            $attachment->path,
            $attachment->original_name,
            ['Content-Type' => $attachment->mime_type]
        );
    }

    public function delete(int $attachmentId): void
    {
        $merchantId = $this->requireMerchant();

        $attachment = DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->first();

        abort_unless($attachment, 404, 'Lampiran tidak ditemukan.');
        $this->assertDocumentPermission((string) $attachment->document_type, 'delete');
        $this->assertDocumentBranchAccessible((string) $attachment->document_type, (int) $attachment->document_id, $merchantId);
        $this->assertDocumentMutableForAttachment((string) $attachment->document_type, (int) $attachment->document_id, $merchantId, 'delete');

        if (Storage::disk($attachment->disk)->exists($attachment->path)) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

        DB::table('purchase_attachments')
            ->where('merchant_id', $merchantId)
            ->where('id', $attachmentId)
            ->delete();
    }

    private function assertDocumentPermission(string $documentType, string $action): void
    {
        $permissions = self::DOCUMENT_PERMISSIONS[$documentType][$action] ?? null;
        if (! $permissions) {
            throw new PurchaseRuleException('Jenis dokumen lampiran tidak valid.');
        }

        $user = auth('merchant')->user();
        if (! $user) {
            return;
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions') || ! Schema::hasTable('model_has_roles') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        if ((bool) ($user->is_owner ?? false) || (method_exists($user, 'hasRole') && $user->hasRole('owner'))) {
            return;
        }

        foreach ($permissions as $permission) {
            if (method_exists($user, 'can') && $user->can($permission)) {
                return;
            }
        }

        abort(403, 'Anda tidak memiliki izin untuk mengakses lampiran dokumen ini.');
    }

    private function assertDocumentBelongsToMerchant(string $documentType, int $documentId, int $merchantId): void
    {
        $table = self::DOCUMENT_TABLES[$documentType] ?? null;
        if (! $table) {
            throw new PurchaseRuleException('Jenis dokumen lampiran tidak valid.');
        }

        $query = DB::table($table)
            ->where('merchant_id', $merchantId)
            ->where('id', $documentId);

        if ($table !== 'purchase_payments') {
            $query->whereNull('deleted_at');
        }

        abort_unless($query->exists(), 404, 'Dokumen pembelian tidak ditemukan.');

        $this->assertDocumentBranchAccessible($documentType, $documentId, $merchantId);
    }

    private function assertDocumentMutableForAttachment(string $documentType, int $documentId, int $merchantId, string $action): void
    {
        $table = self::DOCUMENT_TABLES[$documentType] ?? null;
        if (! $table || ! Schema::hasColumn($table, 'status')) {
            return;
        }

        $status = DB::table($table)
            ->where('merchant_id', $merchantId)
            ->where('id', $documentId)
            ->value('status');

        if ($status === null) {
            return;
        }

        $status = (string) $status;

        if ($action === 'upload') {
            $blockedOnUpload = match ($documentType) {
                'purchase_order', 'purchase_request' => ['closed', 'cancelled', 'rejected'],
                'goods_receipt', 'purchase_invoice', 'purchase_return', 'purchase_payment' => ['voided'],
                default => [],
            };

            if (in_array($status, $blockedOnUpload, true)) {
                throw new PurchaseRuleException('Lampiran tidak dapat diunggah pada dokumen yang sudah ditutup, ditolak, atau dibatalkan.');
            }

            return;
        }

        $allowedOnDelete = match ($documentType) {
            'purchase_order' => ['draft', 'pending_approval', 'revision_requested'],
            'purchase_request' => ['draft', 'submitted', 'revision_requested'],
            'goods_receipt', 'purchase_invoice', 'purchase_return' => ['draft'],
            'purchase_payment' => ['posted'],
            default => [],
        };

        if (! in_array($status, $allowedOnDelete, true)) {
            throw new PurchaseRuleException('Lampiran pada dokumen yang sudah disetujui, diposting, atau final tidak dapat dihapus.');
        }
    }

    private function assertDocumentBranchAccessible(string $documentType, int $documentId, int $merchantId): void
    {
        $table = self::DOCUMENT_TABLES[$documentType] ?? null;
        if (! $table || ! Schema::hasColumn($table, 'branch_id')) {
            return;
        }

        $user = auth('merchant')->user();
        if (! $user) {
            return;
        }

        $isOwner = (bool) ($user->is_owner ?? false)
            || (bool) ($user->is_all_branches ?? false)
            || (Schema::hasTable('roles') && Schema::hasTable('model_has_roles') && method_exists($user, 'hasRole') && $user->hasRole('owner'));
        if ($isOwner || ! Schema::hasTable('user_branches')) {
            return;
        }

        $branchIds = DB::table('user_branches')
            ->where('merchant_id', $merchantId)
            ->where('user_id', $user->id)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        abort_if($branchIds === [], 403, 'Anda tidak memiliki akses ke cabang pada dokumen pembelian ini.');

        $hasWarehouseCol = Schema::hasColumn($table, 'warehouse_id');
        $cols = $hasWarehouseCol ? ['branch_id', 'warehouse_id'] : ['branch_id'];

        $query = DB::table($table)
            ->where('merchant_id', $merchantId)
            ->where('id', $documentId);
        if ($table !== 'purchase_payments') {
            $query->whereNull('deleted_at');
        }
        $doc = $query->first($cols);

        abort_unless($doc !== null, 404, 'Dokumen pembelian tidak ditemukan.');

        if ($doc->branch_id !== null) {
            abort_unless(
                in_array((int) $doc->branch_id, $branchIds, true),
                403,
                'Anda tidak memiliki akses ke dokumen pembelian cabang lain.'
            );

            return;
        }

        if ($hasWarehouseCol && $doc->warehouse_id !== null && Schema::hasTable('branch_warehouses')) {
            $allowedViaWarehouse = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', (int) $doc->warehouse_id)
                ->where('is_active', true)
                ->whereIn('branch_id', $branchIds)
                ->exists();

            abort_unless($allowedViaWarehouse, 403, 'Anda tidak memiliki akses ke dokumen pembelian gudang lain.');
        }
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
