<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Enums\TableReservationStatus;
use Modules\Sales\Models\DiningTable;
use Modules\Sales\Models\TableReservation;

class TableReservationService
{
    private const DEFAULT_DURATION_MINUTES = 90;

    /**
     * Daftar reservasi meja (paginated, filter cabang, tanggal/rentang, status, meja, pencarian).
     *
     * @param  array<string, mixed>  $params
     */
    public function list(array $params = []): LengthAwarePaginator
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = TableReservation::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name',
                'diningTable:id,code,name,capacity,status,dining_area_id',
                'diningTable.area:id,name',
                'customer:id,name,phone',
                'creator:id,name',
            ]);

        $this->applyFilters($query, $params, $timezone);

        $sortParam = (string) ($params['sort'] ?? 'reserved_at');
        $direction = str_starts_with($sortParam, '-') ? 'desc' : 'asc';
        $column = ltrim($sortParam, '-');
        $allowedSorts = ['reserved_at', 'guest_count', 'created_at', 'status', 'guest_name'];

        if (in_array($column, $allowedSorts, true)) {
            $query->orderBy($column, $direction)->orderBy('id');
        } else {
            $query->orderBy('reserved_at')->orderBy('id');
        }

        $perPage = min(max((int) ($params['per_page'] ?? 50), 1), 100);

        return $query->paginate($perPage);
    }

    /**
     * Ringkasan KPI reservasi sesuai filter aktif (tanpa filter status agar kartu status tetap akurat).
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     total: int,
     *     pending_count: int,
     *     confirmed_count: int,
     *     seated_count: int,
     *     completed_count: int,
     *     cancelled_count: int,
     *     no_show_count: int,
     *     total_active_guests: int
     * }
     */
    public function summary(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = TableReservation::query()->where('merchant_id', $merchantId);
        $this->applyFilters($query, $params, $timezone, includeStatus: false);

        $row = $query->selectRaw(
            'COUNT(*) as total,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as seated_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as no_show_count,
            COALESCE(SUM(CASE WHEN status IN (?, ?, ?) THEN guest_count ELSE 0 END), 0) as total_active_guests',
            [
                TableReservationStatus::Pending->value,
                TableReservationStatus::Confirmed->value,
                TableReservationStatus::Seated->value,
                TableReservationStatus::Completed->value,
                TableReservationStatus::Cancelled->value,
                TableReservationStatus::NoShow->value,
                TableReservationStatus::Pending->value,
                TableReservationStatus::Confirmed->value,
                TableReservationStatus::Seated->value,
            ]
        )->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'pending_count' => (int) ($row->pending_count ?? 0),
            'confirmed_count' => (int) ($row->confirmed_count ?? 0),
            'seated_count' => (int) ($row->seated_count ?? 0),
            'completed_count' => (int) ($row->completed_count ?? 0),
            'cancelled_count' => (int) ($row->cancelled_count ?? 0),
            'no_show_count' => (int) ($row->no_show_count ?? 0),
            'total_active_guests' => (int) ($row->total_active_guests ?? 0),
        ];
    }

    /**
     * Buat reservasi baru dengan deteksi bentrok jadwal atomik pada meja terpilih.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TableReservation
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branchId = (int) $data['branch_id'];
        $this->assertBranchBelongsToMerchant($merchantId, $branchId);

        $timezone = $this->resolveMerchantTimezone($merchantId);
        $reservedAtUtc = $this->parseDateTime((string) $data['reserved_at'], $timezone);
        $durationMinutes = max(15, min(720, (int) ($data['duration_minutes'] ?? self::DEFAULT_DURATION_MINUTES)));
        $endsAtUtc = $reservedAtUtc->copy()->addMinutes($durationMinutes);

        $status = TableReservationStatus::tryFrom((string) ($data['status'] ?? TableReservationStatus::Confirmed->value))
            ?? TableReservationStatus::Confirmed;
        if (! in_array($status, [TableReservationStatus::Pending, TableReservationStatus::Confirmed], true)) {
            $status = TableReservationStatus::Confirmed;
        }

        $depositAmount = round(max(0, (float) ($data['deposit_amount'] ?? 0)), 2);
        $depositStatus = $depositAmount > 0
            ? (string) ($data['deposit_status'] ?? 'unpaid')
            : 'none';

        $tableId = ! empty($data['dining_table_id']) ? (int) $data['dining_table_id'] : null;
        $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
        if ($customerId !== null) {
            $this->assertCustomerBelongsToMerchant($merchantId, $customerId);
        }

        return DB::transaction(function () use (
            $merchantId,
            $branchId,
            $tableId,
            $customerId,
            $data,
            $reservedAtUtc,
            $durationMinutes,
            $endsAtUtc,
            $status,
            $depositAmount,
            $depositStatus,
            $timezone,
        ) {
            if ($tableId !== null) {
                $table = $this->lockTableForBranch($merchantId, $branchId, $tableId);
                $this->assertNoScheduleOverlap(
                    merchantId: $merchantId,
                    table: $table,
                    reservedAtUtc: $reservedAtUtc,
                    endsAtUtc: $endsAtUtc,
                    timezone: $timezone,
                );
            }

            $code = $this->generateReservationCode($merchantId, $reservedAtUtc, $timezone);
            $userId = Auth::guard('merchant')->id();

            $reservation = TableReservation::query()->create([
                'merchant_id' => $merchantId,
                'branch_id' => $branchId,
                'dining_table_id' => $tableId,
                'customer_id' => $customerId,
                'reservation_code' => $code,
                'guest_name' => trim((string) $data['guest_name']),
                'guest_phone' => isset($data['guest_phone']) && trim((string) $data['guest_phone']) !== '' ? trim((string) $data['guest_phone']) : null,
                'guest_email' => isset($data['guest_email']) && trim((string) $data['guest_email']) !== '' ? trim((string) $data['guest_email']) : null,
                'guest_count' => max(1, (int) ($data['guest_count'] ?? 2)),
                'reserved_at' => $reservedAtUtc,
                'duration_minutes' => $durationMinutes,
                'ends_at' => $endsAtUtc,
                'status' => $status->value,
                'deposit_amount' => $depositAmount,
                'deposit_status' => $depositStatus,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            return $reservation->load([
                'branch:id,name',
                'diningTable:id,code,name,capacity,status,dining_area_id',
                'diningTable.area:id,name',
                'customer:id,name,phone',
                'creator:id,name',
            ]);
        });
    }

    /**
     * Perbarui data/jadwal/meja reservasi aktif.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): TableReservation
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        return DB::transaction(function () use ($merchantId, $id, $data, $timezone) {
            $reservation = TableReservation::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (in_array($reservation->status, [
                TableReservationStatus::Completed,
                TableReservationStatus::Cancelled,
                TableReservationStatus::NoShow,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Reservasi yang sudah selesai atau dibatalkan tidak dapat diubah.',
                ]);
            }

            $reservedAtUtc = array_key_exists('reserved_at', $data) && $data['reserved_at']
                ? $this->parseDateTime((string) $data['reserved_at'], $timezone)
                : $reservation->reserved_at->copy()->utc();

            $durationMinutes = array_key_exists('duration_minutes', $data)
                ? max(15, min(720, (int) $data['duration_minutes']))
                : (int) $reservation->duration_minutes;

            $endsAtUtc = $reservedAtUtc->copy()->addMinutes($durationMinutes);

            $tableId = array_key_exists('dining_table_id', $data)
                ? (! empty($data['dining_table_id']) ? (int) $data['dining_table_id'] : null)
                : ($reservation->dining_table_id ? (int) $reservation->dining_table_id : null);

            if ($tableId !== null) {
                $table = $this->lockTableForBranch($merchantId, (int) $reservation->branch_id, $tableId);
                $this->assertNoScheduleOverlap(
                    merchantId: $merchantId,
                    table: $table,
                    reservedAtUtc: $reservedAtUtc,
                    endsAtUtc: $endsAtUtc,
                    timezone: $timezone,
                    ignoreReservationId: (int) $reservation->id,
                );
            }

            $depositAmount = array_key_exists('deposit_amount', $data)
                ? round(max(0, (float) $data['deposit_amount']), 2)
                : (float) $reservation->deposit_amount;

            $depositStatus = array_key_exists('deposit_status', $data)
                ? (string) $data['deposit_status']
                : ($depositAmount > 0 ? ($reservation->deposit_status === 'none' ? 'unpaid' : (string) $reservation->deposit_status) : 'none');

            if ($depositAmount <= 0) {
                $depositStatus = 'none';
            }

            $reservation->update([
                'dining_table_id' => $tableId,
                'guest_name' => array_key_exists('guest_name', $data) ? trim((string) $data['guest_name']) : $reservation->guest_name,
                'guest_phone' => array_key_exists('guest_phone', $data)
                    ? (trim((string) $data['guest_phone']) !== '' ? trim((string) $data['guest_phone']) : null)
                    : $reservation->guest_phone,
                'guest_email' => array_key_exists('guest_email', $data)
                    ? (trim((string) $data['guest_email']) !== '' ? trim((string) $data['guest_email']) : null)
                    : $reservation->guest_email,
                'guest_count' => array_key_exists('guest_count', $data) ? max(1, (int) $data['guest_count']) : $reservation->guest_count,
                'reserved_at' => $reservedAtUtc,
                'duration_minutes' => $durationMinutes,
                'ends_at' => $endsAtUtc,
                'deposit_amount' => $depositAmount,
                'deposit_status' => $depositStatus,
                'notes' => array_key_exists('notes', $data)
                    ? (trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null)
                    : $reservation->notes,
                'updated_by' => Auth::guard('merchant')->id(),
            ]);

            return $reservation->fresh()->load([
                'branch:id,name',
                'diningTable:id,code,name,capacity,status,dining_area_id',
                'diningTable.area:id,name',
                'customer:id,name,phone',
                'creator:id,name',
            ]);
        });
    }

    /**
     * Ubah status reservasi (confirmed, completed, cancelled, no_show).
     */
    public function updateStatus(int $id, string $newStatus, ?string $reason = null): TableReservation
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $target = TableReservationStatus::tryFrom($newStatus);
        if (! $target || $target === TableReservationStatus::Seated) {
            throw ValidationException::withMessages([
                'status' => 'Status reservasi tidak valid. Gunakan endpoint check-in untuk mendudukkan tamu.',
            ]);
        }

        return DB::transaction(function () use ($merchantId, $id, $target, $reason) {
            $reservation = TableReservation::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            $current = $reservation->status;
            $allowedTransitions = match ($current) {
                TableReservationStatus::Pending => [TableReservationStatus::Confirmed, TableReservationStatus::Cancelled, TableReservationStatus::NoShow],
                TableReservationStatus::Confirmed => [TableReservationStatus::Cancelled, TableReservationStatus::NoShow],
                TableReservationStatus::Seated => [TableReservationStatus::Completed],
                default => [],
            };

            if (! in_array($target, $allowedTransitions, true)) {
                throw ValidationException::withMessages([
                    'status' => "Transisi status dari '{$current->label()}' ke '{$target->label()}' tidak diizinkan.",
                ]);
            }

            $updates = [
                'status' => $target->value,
                'updated_by' => Auth::guard('merchant')->id(),
            ];

            if (in_array($target, [TableReservationStatus::Cancelled, TableReservationStatus::NoShow], true)) {
                $updates['cancelled_at'] = now();
                if ($reason !== null && trim($reason) !== '') {
                    $updates['cancellation_reason'] = trim($reason);
                }

                // Jika meja saat ini berstatus 'reserved', bebaskan kembali ke 'available'
                if ($reservation->dining_table_id) {
                    $table = DiningTable::query()
                        ->where('merchant_id', $merchantId)
                        ->where('id', $reservation->dining_table_id)
                        ->lockForUpdate()
                        ->first();

                    if ($table && $table->status === 'reserved' && ! $table->active_transaction_id) {
                        $table->update(['status' => 'available']);
                    }
                }
            }

            $reservation->update($updates);

            return $reservation->fresh()->load([
                'branch:id,name',
                'diningTable:id,code,name,capacity,status,dining_area_id',
                'diningTable.area:id,name',
                'customer:id,name,phone',
                'creator:id,name',
            ]);
        });
    }

    /**
     * Check-in tamu reservasi ke meja: meja menjadi 'occupied' dengan guest_count dari reservasi.
     */
    public function checkIn(int $id, ?int $diningTableId = null): TableReservation
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $id, $diningTableId) {
            $reservation = TableReservation::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! in_array($reservation->status, [TableReservationStatus::Pending, TableReservationStatus::Confirmed], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya reservasi berstatus Menunggu atau Terkonfirmasi yang dapat di-check-in.',
                ]);
            }

            $resolvedTableId = $diningTableId ?? ($reservation->dining_table_id ? (int) $reservation->dining_table_id : null);
            if (! $resolvedTableId) {
                throw ValidationException::withMessages([
                    'dining_table_id' => 'Pilih meja tujuan terlebih dahulu untuk melakukan check-in tamu.',
                ]);
            }

            $table = $this->lockTableForBranch($merchantId, (int) $reservation->branch_id, $resolvedTableId);
            if (! in_array($table->status, ['available', 'reserved'], true)) {
                throw ValidationException::withMessages([
                    'dining_table_id' => "Meja {$table->code} saat ini berstatus '{$table->status}' dan belum tersedia untuk check-in.",
                ]);
            }

            $table->update([
                'status' => 'occupied',
                'guest_count' => (int) $reservation->guest_count,
            ]);

            $reservation->update([
                'dining_table_id' => (int) $table->id,
                'status' => TableReservationStatus::Seated->value,
                'seated_at' => now(),
                'updated_by' => Auth::guard('merchant')->id(),
            ]);

            return $reservation->fresh()->load([
                'branch:id,name',
                'diningTable:id,code,name,capacity,status,dining_area_id',
                'diningTable.area:id,name',
                'customer:id,name,phone',
                'creator:id,name',
            ]);
        });
    }

    /**
     * Batch-load reservasi mendatang terdekat hari ini untuk daftar meja (1 query, ZERO N+1).
     *
     * @param  array<int, int>  $tableIds
     * @return array<int, array{id: int, reservation_code: string, guest_name: string, guest_count: int, reserved_at: string, status: string}>
     */
    public function batchUpcomingForTables(int $merchantId, int $branchId, array $tableIds): array
    {
        if (empty($tableIds) || ! Schema::hasTable('table_reservations')) {
            return [];
        }

        $timezone = $this->resolveMerchantTimezone($merchantId);
        $windowStartUtc = now()->subMinutes(30)->utc();
        $windowEndUtc = Carbon::now($timezone)->endOfDay()->utc();

        $rows = TableReservation::query()
            ->where('merchant_id', $merchantId)
            ->where('branch_id', $branchId)
            ->whereIn('dining_table_id', $tableIds)
            ->whereIn('status', [TableReservationStatus::Pending->value, TableReservationStatus::Confirmed->value])
            ->whereBetween('reserved_at', [$windowStartUtc, $windowEndUtc])
            ->orderBy('reserved_at')
            ->get(['id', 'dining_table_id', 'reservation_code', 'guest_name', 'guest_count', 'reserved_at', 'status']);

        $result = [];
        foreach ($rows as $row) {
            $tid = (int) $row->dining_table_id;
            if (isset($result[$tid])) {
                continue;
            }
            $result[$tid] = [
                'id' => (int) $row->id,
                'reservation_code' => (string) $row->reservation_code,
                'guest_name' => (string) $row->guest_name,
                'guest_count' => (int) $row->guest_count,
                'reserved_at' => $row->reserved_at->toIso8601String(),
                'status' => $row->status->value,
            ];
        }

        return $result;
    }

    /**
     * @param  Builder<TableReservation>  $query
     * @param  array<string, mixed>  $params
     */
    private function applyFilters(Builder $query, array $params, string $timezone, bool $includeStatus = true): void
    {
        $filter = is_array($params['filter'] ?? null) ? $params['filter'] : [];

        $branchId = $filter['branch_id'] ?? $params['branch_id'] ?? null;
        $status = trim((string) ($filter['status'] ?? $params['status'] ?? ''));
        $diningTableId = $filter['dining_table_id'] ?? $params['dining_table_id'] ?? null;
        $date = trim((string) ($filter['date'] ?? $params['date'] ?? ''));
        $dateFrom = trim((string) ($filter['date_from'] ?? $params['date_from'] ?? ''));
        $dateTo = trim((string) ($filter['date_to'] ?? $params['date_to'] ?? ''));
        $search = trim((string) ($filter['search'] ?? $params['search'] ?? ''));

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', (int) $branchId);
        }

        if ($includeStatus && $status !== '') {
            $query->where('status', $status);
        }

        if ($diningTableId !== null && $diningTableId !== '') {
            $query->where('dining_table_id', (int) $diningTableId);
        }

        if ($date !== '') {
            $startUtc = Carbon::parse($date, $timezone)->startOfDay()->utc();
            $endUtc = Carbon::parse($date, $timezone)->endOfDay()->utc();
            $query->whereBetween('reserved_at', [$startUtc, $endUtc]);
        } else {
            if ($dateFrom !== '') {
                $query->where('reserved_at', '>=', Carbon::parse($dateFrom, $timezone)->startOfDay()->utc());
            }
            if ($dateTo !== '') {
                $query->where('reserved_at', '<=', Carbon::parse($dateTo, $timezone)->endOfDay()->utc());
            }
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $sub) use ($like) {
                $sub->whereRaw('LOWER(guest_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(reservation_code) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(guest_phone, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(notes, \'\')) LIKE ?', [$like]);
            });
        }
    }

    private function lockTableForBranch(int $merchantId, int $branchId, int $tableId): DiningTable
    {
        $table = DiningTable::query()
            ->where('merchant_id', $merchantId)
            ->where('branch_id', $branchId)
            ->where('id', $tableId)
            ->lockForUpdate()
            ->first();

        if (! $table) {
            throw ValidationException::withMessages([
                'dining_table_id' => 'Meja tidak ditemukan pada cabang ini.',
            ]);
        }

        if (! $table->is_active) {
            throw ValidationException::withMessages([
                'dining_table_id' => "Meja {$table->code} sedang tidak aktif.",
            ]);
        }

        return $table;
    }

    private function assertNoScheduleOverlap(
        int $merchantId,
        DiningTable $table,
        Carbon $reservedAtUtc,
        Carbon $endsAtUtc,
        string $timezone,
        ?int $ignoreReservationId = null,
    ): void {
        $query = TableReservation::query()
            ->where('merchant_id', $merchantId)
            ->where('dining_table_id', $table->id)
            ->whereIn('status', TableReservationStatus::blockingValues())
            ->where('reserved_at', '<', $endsAtUtc)
            ->where('ends_at', '>', $reservedAtUtc);

        if ($ignoreReservationId !== null) {
            $query->where('id', '!=', $ignoreReservationId);
        }

        $conflict = $query->first(['id', 'reservation_code', 'guest_name', 'reserved_at', 'ends_at']);
        if ($conflict) {
            $startLocal = $conflict->reserved_at->copy()->setTimezone($timezone)->format('H:i');
            $endLocal = $conflict->ends_at->copy()->setTimezone($timezone)->format('H:i');

            throw ValidationException::withMessages([
                'dining_table_id' => "Meja {$table->code} sudah dipesan pada {$startLocal}–{$endLocal} ({$conflict->reservation_code} a.n. {$conflict->guest_name}).",
            ]);
        }
    }

    private function generateReservationCode(int $merchantId, Carbon $reservedAtUtc, string $timezone): string
    {
        $datePart = $reservedAtUtc->copy()->setTimezone($timezone)->format('Ymd');
        $prefix = "RSV-{$datePart}-";

        $lastCode = TableReservation::withTrashed()
            ->where('merchant_id', $merchantId)
            ->where('reservation_code', 'like', $prefix.'%')
            ->orderByDesc('reservation_code')
            ->value('reservation_code');

        $seq = 1;
        if (is_string($lastCode) && str_starts_with($lastCode, $prefix)) {
            $seq = ((int) substr($lastCode, strlen($prefix))) + 1;
        }

        return $prefix.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    private function parseDateTime(string $raw, string $timezone): Carbon
    {
        $trimmed = trim($raw);
        $hasExplicitOffset = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $trimmed);

        return $hasExplicitOffset
            ? Carbon::parse($trimmed)->utc()
            : Carbon::parse($trimmed, $timezone)->utc();
    }

    private function resolveMerchantTimezone(int $merchantId): string
    {
        $merchant = MerchantContext::get();
        if ($merchant && (int) $merchant->id === $merchantId && ! empty($merchant->timezone)) {
            return (string) $merchant->timezone;
        }

        if (Schema::hasTable('merchants') && Schema::hasColumn('merchants', 'timezone')) {
            $tz = DB::table('merchants')->where('id', $merchantId)->value('timezone');
            if (is_string($tz) && trim($tz) !== '') {
                return trim($tz);
            }
        }

        return 'Asia/Jakarta';
    }

    private function assertBranchBelongsToMerchant(int $merchantId, int $branchId): void
    {
        $exists = DB::table('branches')
            ->where('id', $branchId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['branch_id' => 'Cabang tidak ditemukan.']);
        }
    }

    private function assertCustomerBelongsToMerchant(int $merchantId, int $customerId): void
    {
        if (! Schema::hasTable('customers')) {
            return;
        }

        $exists = DB::table('customers')
            ->where('id', $customerId)
            ->where('merchant_id', $merchantId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(['customer_id' => 'Pelanggan tidak ditemukan.']);
        }
    }
}
