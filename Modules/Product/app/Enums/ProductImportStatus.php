<?php

declare(strict_types=1);

namespace Modules\Product\Enums;

enum ProductImportStatus: string
{
    case Uploaded = 'uploaded';
    case Validating = 'validating';
    case Validated = 'validated';
    case ValidationFailed = 'validation_failed';
    case Queued = 'queued';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Uploaded => 'Terunggah',
            self::Validating => 'Memvalidasi',
            self::Validated => 'Siap Diimpor',
            self::ValidationFailed => 'Validasi Gagal',
            self::Queued => 'Dalam Antrean',
            self::Processing => 'Memproses Import',
            self::Completed => 'Selesai',
            self::Failed => 'Gagal Diproses',
            self::Cancelled => 'Dibatalkan',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Completed,
            self::Failed,
            self::Cancelled,
        ], true);
    }

    public function isInProgress(): bool
    {
        return in_array($this, [
            self::Uploaded,
            self::Validating,
            self::Queued,
            self::Processing,
        ], true);
    }

    public function canExecute(): bool
    {
        return $this === self::Validated;
    }

    public function canCancel(): bool
    {
        return in_array($this, [
            self::Uploaded,
            self::Validated,
            self::ValidationFailed,
            self::Queued,
        ], true);
    }
}
