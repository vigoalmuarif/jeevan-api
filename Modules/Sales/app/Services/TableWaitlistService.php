<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Sales\Enums\TableWaitlistStatus;
use Modules\Sales\Models\DiningTable;
use Modules\Sales\Models\TableWaitlist;

class TableWaitlistService
{
    /**
     * Daftar antrian waiting list cabang (urut FIFO untuk aktif, lalu riwayat hari ini).
     *
     * @param  array<string, mixed>  $params
     * @return Collection<int, TableWaitlist>
     */
    public function list(array $params = []): Collection
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = TableWaitlist::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'branch:id,name',
                'diningTable:id,code,name,capacity',
                'customer:id,name,phone',
                'creator:id,name',
            ]);

        $this->applyFilters($query, $params, $timezone);

        return $query
            ->orderByRaw("CASE WHEN status IN ('notified', 'waiting') THEN 0 ELSE 1 END")
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(200)
            ->get();
    }

    /**
     * Ringkasan KPI waiting list aktif.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     total: int,
     *     waiting_count: int,
     *     notified_count: int,
     *     seated_count: int,
     *     cancelled_count: int,
     *     no_show_count: int,
     *     active_waiting_guests: int
     * }
     */
    public function summary(array $params = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $timezone = $this->resolveMerchantTimezone($merchantId);

        $query = TableWaitlist::query()->where('merchant_id', $merchantId);
        $this->applyFilters($query, $params, $timezone, includeStatus: false);

        $row = $query->selectRaw(
            'COUNT(*) as total,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as waiting_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as notified_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as seated_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as no_show_count,
            COALESCE(SUM(CASE WHEN status IN (?, ?) THEN guest_count ELSE 0 END), 0) as active_waiting_guests',
            [
                TableWaitlistStatus::Waiting->value,
                TableWaitlistStatus::Notified->value,
                TableWaitlistStatus::Seated->value,
                TableWaitlistStatus::Cancelled->value,
                TableWaitlistStatus::NoShow->value,
                TableWaitlistStatus::Waiting->value,
                TableWaitlistStatus::Notified->value,
            ]
        )->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'waiting_count' => (int) ($row->waiting_count ?? 0),
            'notified_count' => (int) ($row->notified_count ?? 0),
            'seated_count' => (int) ($row->seated_count ?? 0),
            'cancelled_count' => (int) ($row->cancelled_count ?? 0),
            'no_show_count' => (int) ($row->no_show_count ?? 0),
            'active_waiting_guests' => (int) ($row->active_waiting_guests ?? 0),
        ];
    }

    /**
     * Tambah tamu walk-in ke daftar tunggu (nomor antrian WL-001 reset harian per cabang).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TableWaitlist
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $branchId = (int) $data['branch_id'];
        $this->assertBranchBelongsToMerchant($merchantId, $branchId);

        $timezone = $this->resolveMerchantTimezone($merchantId);

        return DB::transaction(function () use ($merchantId, $branchId, $data, $timezone) {
            $queueNumber = $this->generateDailyQueueNumber($merchantId, $branchId, $timezone);

            $entry = TableWaitlist::query()->create([
                'merchant_id' => $merchantId,
                'branch_id' => $branchId,
                'customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
                'queue_number' => $queueNumber,
                'guest_name' => trim((string) $data['guest_name']),
                'guest_phone' => isset($data['guest_phone']) && trim((string) $data['guest_phone']) !== '' ? trim((string) $data['guest_phone']) : null,
                'guest_count' => max(1, (int) ($data['guest_count'] ?? 2)),
                'estimated_wait_minutes' => isset($data['estimated_wait_minutes']) && $data['estimated_wait_minutes'] !== ''
                    ? max(1, min(360, (int) $data['estimated_wait_minutes']))
                    : null,
                'status' => TableWaitlistStatus::Waiting->value,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'created_by' => Auth::guard('merchant')->id(),
            ]);

            return $entry->load(['branch:id,name', 'diningTable:id,code,name,capacity', 'customer:id,name,phone', 'creator:id,name']);
        });
    }

    /**
     * Perbarui data antrian tunggu yang masih aktif.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): TableWaitlist
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $entry = TableWaitlist::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        if (! in_array($entry->status, [TableWaitlistStatus::Waiting, TableWaitlistStatus::Notified], true)) {
            throw ValidationException::withMessages([
                'status' => 'Antrian yang sudah selesai atau dibatalkan tidak dapat diubah.',
            ]);
        }

        $entry->update([
            'guest_name' => array_key_exists('guest_name', $data) ? trim((string) $data['guest_name']) : $entry->guest_name,
            'guest_phone' => array_key_exists('guest_phone', $data)
                ? (trim((string) $data['guest_phone']) !== '' ? trim((string) $data['guest_phone']) : null)
                : $entry->guest_phone,
            'guest_count' => array_key_exists('guest_count', $data) ? max(1, (int) $data['guest_count']) : $entry->guest_count,
            'estimated_wait_minutes' => array_key_exists('estimated_wait_minutes', $data)
                ? ($data['estimated_wait_minutes'] !== null && $data['estimated_wait_minutes'] !== ''
                    ? max(1, min(360, (int) $data['estimated_wait_minutes']))
                    : null)
                : $entry->estimated_wait_minutes,
            'notes' => array_key_exists('notes', $data)
                ? (trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null)
                : $entry->notes,
        ]);

        return $entry->fresh()->load(['branch:id,name', 'diningTable:id,code,name,capacity', 'customer:id,name,phone', 'creator:id,name']);
    }

    /**
     * Ubah status antrian (notified, cancelled, no_show).
     */
    public function updateStatus(int $id, string $newStatus): TableWaitlist
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $target = TableWaitlistStatus::tryFrom($newStatus);
        if (! $target || $target === TableWaitlistStatus::Seated || $target === TableWaitlistStatus::Waiting) {
            throw ValidationException::withMessages([
                'status' => 'Status waiting list tidak valid.',
            ]);
        }

        $entry = TableWaitlist::query()
            ->where('merchant_id', $merchantId)
            ->findOrFail($id);

        if (! in_array($entry->status, [TableWaitlistStatus::Waiting, TableWaitlistStatus::Notified], true)) {
            throw ValidationException::withMessages([
                'status' => "Status antrian '{$entry->status->label()}' tidak dapat diubah lagi.",
            ]);
        }

        $updates = ['status' => $target->value];
        if ($target === TableWaitlistStatus::Notified) {
            $updates['notified_at'] = now();
        } else {
            $updates['cancelled_at'] = now();
        }

        $entry->update($updates);

        return $entry->fresh()->load(['branch:id,name', 'diningTable:id,code,name,capacity', 'customer:id,name,phone', 'creator:id,name']);
    }

    /**
     * Dudukkan tamu waiting list ke meja kosong -> meja menjadi 'occupied' dengan guest_count dari waitlist.
     */
    public function seat(int $id, int $diningTableId): TableWaitlist
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return DB::transaction(function () use ($merchantId, $id, $diningTableId) {
            $entry = TableWaitlist::query()
                ->where('merchant_id', $merchantId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! in_array($entry->status, [TableWaitlistStatus::Waiting, TableWaitlistStatus::Notified], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya tamu berstatus Menunggu atau Dipanggil yang dapat didudukkan ke meja.',
                ]);
            }

            $table = DiningTable::query()
                ->where('merchant_id', $merchantId)
                ->where('branch_id', $entry->branch_id)
                ->where('id', $diningTableId)
                ->lockForUpdate()
                ->first();

            if (! $table) {
                throw ValidationException::withMessages([
                    'dining_table_id' => 'Meja tidak ditemukan pada cabang ini.',
                ]);
            }

            if (! $table->is_active || ! in_array($table->status, ['available', 'reserved'], true)) {
                throw ValidationException::withMessages([
                    'dining_table_id' => "Meja {$table->code} saat ini tidak tersedia untuk menerima tamu.",
                ]);
            }

            $table->update([
                'status' => 'occupied',
                'guest_count' => (int) $entry->guest_count,
            ]);

            $entry->update([
                'dining_table_id' => (int) $table->id,
                'status' => TableWaitlistStatus::Seated->value,
                'seated_at' => now(),
            ]);

            return $entry->fresh()->load(['branch:id,name', 'diningTable:id,code,name,capacity', 'customer:id,name,phone', 'creator:id,name']);
        });
    }

    /**
     * @param  Builder<TableWaitlist>  $query
     * @param  array<string, mixed>  $params
     */
    private function applyFilters(Builder $query, array $params, string $timezone, bool $includeStatus = true): void
    {
        $branchId = $params['branch_id'] ?? null;
        $status = trim((string) ($params['status'] ?? ''));
        $date = trim((string) ($params['date'] ?? ''));
        $search = trim((string) ($params['search'] ?? ''));

        if ($branchId !== null && $branchId !== '') {
            $query->where('branch_id', (int) $branchId);
        }

        if ($includeStatus && $status !== '') {
            if ($status === 'active') {
                $query->whereIn('status', [TableWaitlistStatus::Waiting->value, TableWaitlistStatus::Notified->value]);
            } else {
                $query->where('status', $status);
            }
        }

        $targetDate = $date !== '' ? $date : Carbon::now($timezone)->toDateString();
        $startUtc = Carbon::parse($targetDate, $timezone)->startOfDay()->utc();
        $endUtc = Carbon::parse($targetDate, $timezone)->endOfDay()->utc();
        $query->whereBetween('created_at', [$startUtc, $endUtc]);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $sub) use ($like) {
                $sub->whereRaw('LOWER(guest_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(queue_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(guest_phone, \'\')) LIKE ?', [$like]);
            });
        }
    }

    private function generateDailyQueueNumber(int $merchantId, int $branchId, string $timezone): string
    {
        $startUtc = Carbon::now($timezone)->startOfDay()->utc();
        $endUtc = Carbon::now($timezone)->endOfDay()->utc();

        $countToday = TableWaitlist::withTrashed()
            ->where('merchant_id', $merchantId)
            ->where('branch_id', $branchId)
            ->whereBetween('created_at', [$startUtc, $endUtc])
            ->count();

        return 'WL-'.str_pad((string) ($countToday + 1), 3, '0', STR_PAD_LEFT);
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
}
